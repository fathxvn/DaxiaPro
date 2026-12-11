import contextlib
import ftplib
import importlib.util
import io
import posixpath
import ssl
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch


SCRIPT = Path(__file__).resolve().parents[2] / "docs/operations/ops-01-source.py"
SPEC = importlib.util.spec_from_file_location("ops_01_source", SCRIPT)
source = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(source)

FRONT = b"""<?php
require __DIR__ . '/core/vendor/autoload.php';
$app = require_once __DIR__ . '/core/bootstrap/app.php';
"""
STAMP = "20261207101315"
PUBLIC_FRONT = FRONT.replace(b"/core/", b"/../")
ROOT_REWRITE = b"""<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{HTTPS} off
    RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
    RewriteCond %{REQUEST_URI} !^/public/
    RewriteRule ^(.*)$ /public/$1 [L]
</IfModule>
"""
PUBLIC_REWRITE = b"""RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [L]
"""


class FixtureFTP:
    def __init__(self):
        self.directory = "/"
        self.dirs = {"/core", "/core/bootstrap", "/core/vendor", "/core/config"}
        self.files = {"/index.php": FRONT, "/core/vendor/autoload.php": b"<?php // autoload",
                      "/core/bootstrap/app.php": b"<?php // bootstrap",
                      "/core/config/app.php": b"<?php $password = 'fixture-secret';"}
        self.links = set()
        self.mls_follows_links = False
        self.extra_list_lines = ()
        self.refuse = {"MLSD": "502", "MLST": "500"}
        self.commands = []
        self.connected = False

    def connect(self, username, password):
        self.directory = "/"
        self.connected = True
        return self

    def close(self):
        self.connected = False

    def run(self, line):
        self.commands.append(line)
        self.command, _, _ = line.partition(" ")
        if self.command in self.refuse:
            raise ftplib.error_perm(self.refuse[self.command] + " private server message")

    def pwd(self):
        self.run("PWD")
        return self.directory

    def cwd(self, path):
        self.run(f"CWD {path}")
        self.directory = path

    def fields(self, path):
        if path in self.links and not self.mls_follows_links:
            return "Type=OS.unix=slink;"
        if path in self.dirs:
            return "Type=dir;"
        return f"Size={len(self.files[path])};Type=file;Modify={STAMP};"

    def retrlines(self, command, callback):
        self.run("TYPE A")
        self.run("PASV")
        self.run(command)
        verb, _, directory = command.partition(" ")
        show_hidden = directory == "-a"
        directory = self.directory if show_hidden or not directory else directory
        for path in sorted(self.dirs | self.files.keys()):
            parent, name = posixpath.split(path)
            if directory != parent:
                continue
            if verb == "LIST" and name.startswith(".") and not show_hidden:
                continue
            if verb == "MLSD":
                callback(f"{self.fields(path)} {name}")
            else:
                mode = "d" if path in self.dirs else "-"
                if path in self.links:
                    mode, name = "l", name + " -> /elsewhere"
                callback(f"{mode}rwxr-xr-x 1 1000 1000 11 Dec  7 10:13 {name}")
        for line in self.extra_list_lines:
            callback(line)
        return "226 Done"

    def sendcmd(self, command):
        self.run(command)
        verb, path = command.split(" ", 1)
        if path not in self.dirs and path not in self.files:
            raise ftplib.error_perm("550 No such file")
        if verb == "MLST":
            return f"250-Result\n {self.fields(path)} {path}\n250 End"
        if verb == "MDTM":
            return f"213 {STAMP}"
        if verb == "SIZE" and self.commands[-2] == "TYPE I":
            return f"213 {len(self.files[path])}"
        raise AssertionError(command)

    voidcmd = run

    def retrbinary(self, command, callback):
        self.run(command)
        callback(self.files[command.split(" ", 1)[1]])


class SourceFTPS(unittest.TestCase):
    def setUp(self):
        self.ftp = FixtureFTP()
        self.inspector = source.SourceMetadata(self.ftp, diagnostics=False)

    def use_public_layout(self):
        self.ftp.dirs = {"/public", "/public/assets", "/public/assets/json", "/vendor", "/bootstrap"}
        self.ftp.files = {
            "/.htaccess": ROOT_REWRITE,
            "/public/.htaccess": PUBLIC_REWRITE,
            "/public/index.php": PUBLIC_FRONT,
            "/public/assets/json/modules.json": b"{}",
            "/vendor/autoload.php": b"<?php // autoload",
            "/bootstrap/app.php": b"<?php // bootstrap",
            "/.env": b"APP_KEY=fixture",
        }
        self.ftp.refuse["MLST"] = "550"

    def targeted_args(self, staging, paths, reference_paths=()):
        reference = staging / "reference"
        anchors = (".htaccess", "public/.htaccess", "public/index.php")
        inventory = []
        hashes = {}
        for path in (*anchors, "public/assets/json/modules.json", *reference_paths):
            data = self.ftp.files[f"/{path}"]
            local = reference / "source" / path
            local.parent.mkdir(parents=True, exist_ok=True)
            local.write_bytes(data)
            inventory.append((path, f"{source.DOCUMENT_ROOT}/{path}", STAMP, len(data), "acquired", ""))
            hashes[path] = source.digest(data)
        reference.chmod(0o700)
        source.save_capture(reference, inventory, hashes, "fixture", source.DOCUMENT_ROOT,
                            f"{source.DOCUMENT_ROOT}/public", "fixture")
        plan = staging / "REVIEW-PLAN.tsv"
        with plan.open("w", newline="") as file:
            source.write_table(file, source.PLAN_COLUMNS, ((p, "pending", "") for p in (*anchors, *paths)))
        return SimpleNamespace(plan=plan, staging=staging, diagnostics=False, release="fixture",
                               reuse_capture=reference)

    def r1_args(self, staging):
        self.use_public_layout()
        self.ftp.refuse.pop("MLST")
        paths = sorted(source.R1_REPLACEMENTS)
        for path in paths:
            self.ftp.files[f"/{path}"] = b"<?php // serving fixture"
            parent = posixpath.dirname(f"/{path}")
            while parent != "/":
                self.ftp.dirs.add(parent)
                parent = posixpath.dirname(parent)
        self.ftp.dirs.add("/app/Http/Middleware")
        reference = self.targeted_args(staging, (), paths).reuse_capture
        manifest = staging / "changed-files.tsv"
        with manifest.open("w", newline="") as file:
            candidate = source.digest(b"candidate")
            rows = [(path, "replace", source.digest(self.ftp.files[f"/{path}"]), candidate) for path in paths]
            rows.append((source.R1_ADDITION, "add", "preflight must verify absent", candidate))
            source.write_table(file, source.R1_MANIFEST_COLUMNS, rows)
        return SimpleNamespace(capture=reference, manifest=manifest, diagnostics=False)

    def run_r1_check(self, args):
        with (patch.object(source, "interactive_username", return_value="fixture"),
              patch.object(source, "interactive_password", return_value="fixture-password"),
              patch.object(source, "session", side_effect=self.ftp.connect),
              patch("builtins.input", side_effect=AssertionError("Unexpected review prompt"))):
            source.r1_live_preimages(args)

    def test_both_mls_commands_refused_use_typed_list_binary_size_and_mdtm(self):
        self.inspector.diagnostics = True
        diagnostics = io.StringIO()
        with contextlib.redirect_stderr(diagnostics):
            front, metadata = source.screened_source(self.inspector, "/index.php", 1024)
        self.assertEqual(front, FRONT)
        self.assertEqual(metadata, {"type": "file", "size": str(len(FRONT)), "modify": STAMP})
        for note in ("FTPS MLSD for /: 502", "FTPS LIST for /: 226", "FTPS MLST for /index.php: 500"):
            self.assertIn(note, diagnostics.getvalue())
        self.assertNotIn("private server message", diagnostics.getvalue())

    def test_mls_commands_supported_and_independent_refusals(self):
        for refuse in ({}, {"MLST": "550"}, {"MLSD": "550"}):
            with self.subTest(refuse=refuse):
                self.ftp.refuse = refuse
                self.ftp.commands.clear()
                inspector = source.SourceMetadata(self.ftp, diagnostics=False)
                self.assertEqual(inspector.facts("/index.php", "file")["modify"], STAMP)
                self.assertIn("LIST", self.ftp.commands)
                self.assertEqual("SIZE /index.php" in self.ftp.commands, "MLST" in refuse)

    def test_report_the_actual_failed_command_and_path(self):
        self.ftp.refuse["PASV"] = "500"
        with self.assertRaisesRegex(source.PathUnavailable, "FTPS PASV for /: 500"):
            self.inspector.facts("/index.php", "file")
        self.assertNotIn("LIST", self.ftp.commands)

    def test_reject_link_for_file_or_any_ancestor(self):
        for link, path in (("/index.php", "/index.php"), ("/core/vendor", "/core/vendor/autoload.php")):
            with self.subTest(link=link):
                for refuse, mls_follows in (({}, False), ({}, True), ({"MLSD": "502", "MLST": "500"}, False)):
                    self.ftp.links = {link}
                    self.ftp.refuse = refuse
                    self.ftp.mls_follows_links = mls_follows
                    self.ftp.commands.clear()
                    self.ftp.directory = "/"
                    inspector = source.SourceMetadata(self.ftp, diagnostics=False)
                    with self.assertRaisesRegex(source.PathUnavailable, f"link.*{link}"):
                        source.screened_source(inspector, path, 1024)
                    self.assertFalse(any(line.startswith("RETR ") for line in self.ftp.commands))

    def test_reject_names_only_and_duplicate_listings(self):
        for line in ("index.php", "-rwxr-xr-x 1 1000 1000 11 Dec  7 10:13 index.php"):
            with self.subTest(line=line):
                self.ftp.extra_list_lines = (line,)
                with self.assertRaisesRegex(source.PathUnavailable, "FTPS LIST"):
                    source.screened_source(self.inspector, "/index.php", 1024)
        self.assertNotIn("RETR /index.php", self.ftp.commands)

    def test_hidden_file_still_requires_a_typed_entry(self):
        self.ftp.files["/.htaccess"] = b"RewriteEngine On\n"
        self.assertEqual(source.screened_source(self.inspector, "/.htaccess", 1024)[0],
                         self.ftp.files["/.htaccess"])
        self.assertIn("LIST -a", self.ftp.commands)
        self.ftp.links.add("/.htaccess")
        self.inspector.listings.clear()
        self.ftp.commands.clear()
        with self.assertRaisesRegex(source.PathUnavailable, "link.*htaccess"):
            source.screened_source(self.inspector, "/.htaccess", 1024)
        self.assertNotIn("RETR /.htaccess", self.ftp.commands)

    def test_later_refusals_fail_closed(self):
        for verb, path in (("LIST", "/"), ("SIZE", "/index.php"), ("MDTM", "/index.php")):
            with self.subTest(verb=verb):
                self.ftp.refuse = {"MLSD": "502", "MLST": "500", verb: "550"}
                with self.assertRaisesRegex(source.PathUnavailable, f"FTPS {verb} for {path}: 550"):
                    source.screened_source(self.inspector, "/index.php", 1024)
        self.assertNotIn("RETR /index.php", self.ftp.commands)

    def test_literal_front_controller_targets_stay_in_account(self):
        root = source.DOCUMENT_ROOT.encode()
        self.assertEqual(source.front_controller_base(FRONT), source.DOCUMENT_ROOT + "/core")
        absolute = FRONT.replace(b"__DIR__ . '/core", b"'" + root + b"/core")
        self.assertEqual(source.front_controller_base(absolute), source.DOCUMENT_ROOT + "/core")
        for controller in (FRONT.replace(b"'/core", b"'/../public_html/core"),
                           FRONT.replace(b"/core/vendor", b"/core/notvendor"),
                           FRONT.replace(b"/core/bootstrap", b"/other/bootstrap"),
                           absolute.replace(root, b"/outside"),
                           FRONT.replace(b"require __DIR__", b"// require __DIR__")):
            with self.subTest(controller=controller), self.assertRaises(ValueError):
                source.front_controller_base(controller)

        self.assertEqual(source.front_controller_base(PUBLIC_FRONT, f"{source.DOCUMENT_ROOT}/public"),
                         source.DOCUMENT_ROOT)
        for target in (b"/../../", b"/../public/../", b"/core/../"):
            with self.subTest(target=target), self.assertRaises(ValueError):
                source.front_controller_base(PUBLIC_FRONT.replace(b"/../", target),
                                             f"{source.DOCUMENT_ROOT}/public")

    def test_public_layout_checks_both_rewrites_before_retrieving_controller(self):
        self.use_public_layout()
        for path in ("/.htaccess", "/public/.htaccess"):
            with self.subTest(path=path):
                original = self.ftp.files[path]
                self.ftp.files[path] = original.replace(b"RewriteRule ^", b"# RewriteRule ^")
                self.ftp.directory = "/"
                self.ftp.commands.clear()
                inspector = source.SourceMetadata(self.ftp, diagnostics=False)
                with self.assertRaisesRegex(ValueError, f"rewrite in {path}"):
                    source.serving_mapping(inspector, set())
                self.assertNotIn("RETR /public/index.php", self.ftp.commands)
                self.ftp.files[path] = original

    def test_existing_root_index_link_does_not_trigger_public_layout(self):
        self.use_public_layout()
        self.ftp.files["/index.php"] = FRONT
        self.ftp.links = {"/index.php"}
        with self.assertRaisesRegex(ValueError, "link.* /index.php"):
            source.serving_mapping(self.inspector, set())
        self.assertFalse(any(command.startswith("RETR ") for command in self.ftp.commands))

    def test_public_layout_rejects_links_and_requires_both_bootstrap_targets(self):
        self.use_public_layout()
        for path in ("/.htaccess", "/public", "/public/.htaccess", "/public/index.php", "/vendor"):
            with self.subTest(path=path):
                self.ftp.links = {path}
                self.ftp.directory = "/"
                self.ftp.commands.clear()
                inspector = source.SourceMetadata(self.ftp, diagnostics=False)
                with self.assertRaisesRegex(ValueError, f"link.*{path}"):
                    source.serving_mapping(inspector, set())
                self.assertNotIn(f"RETR {path}", self.ftp.commands)
        self.ftp.links.clear()
        self.ftp.directory = "/"
        del self.ftp.files["/bootstrap/app.php"]
        with self.assertRaisesRegex(ValueError, "MLST for /bootstrap/app.php"):
            source.serving_mapping(self.inspector, set())

    def test_public_layout_capture_uses_actual_locations_in_both_modes(self):
        paths = {
            ".htaccess": "/.htaccess",
            "public/.htaccess": "/public/.htaccess",
            "public/index.php": "/public/index.php",
            "public/assets/json/modules.json": "/public/assets/json/modules.json",
            "bootstrap/app.php": "/bootstrap/app.php",
        }
        for mode in ("workflow", "collect"):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as temp:
                self.ftp = FixtureFTP()
                self.use_public_layout()
                staging = Path(temp)
                plan = staging / "REVIEW-PLAN.tsv"
                with plan.open("w", encoding="utf-8") as file:
                    source.write_table(file, source.PLAN_COLUMNS, ((path, "reviewed", "") for path in paths))
                args = SimpleNamespace(plan=plan, staging=staging, diagnostics=False, release="fixture",
                                       laravel_base=source.DOCUMENT_ROOT)
                with (patch.object(source, "interactive_username", return_value="fixture"),
                      patch.object(source, "session", return_value=contextlib.nullcontext(self.ftp)),
                      patch.object(source, "template_paths", return_value=set(paths)),
                      patch("builtins.input", side_effect=["CONFIRM", "", "COLLECT"]),
                      contextlib.redirect_stdout(io.StringIO())):
                    getattr(source, mode)(args)
                capture, = staging.glob("serving-*")
                rows = source.read_table(capture / "EXPORT-NOTES.tsv", source.INVENTORY_COLUMNS)
                self.assertEqual({row["path"]: row["server_path"] for row in rows if row["status"] == "acquired"},
                                 {path: source.DOCUMENT_ROOT + actual for path, actual in paths.items()})
                self.assertIn(f"public_root={source.DOCUMENT_ROOT}/public", (capture / "CAPTURE.txt").read_text())
                for path, actual in paths.items():
                    self.assertEqual((capture / "source" / path).read_bytes(), self.ftp.files[actual])
                self.assertEqual({command for command in self.ftp.commands if command.startswith("RETR ")},
                                 {f"RETR {path}" for path in paths.values()})
                self.assertNotIn("MLST /index.php", self.ftp.commands)

    def test_auth_review_plan_excludes_financial_and_demo_paths(self):
        paths = source.auth_template_paths("active_theme")
        self.assertTrue(set(source.AUTH_HANDLERS) <= paths)
        self.assertTrue(all(source.source_path(path) for path in paths))
        self.assertIn("resources/views/templates/active_theme/blades/user/auth/register.blade.php", paths)
        self.assertIn("vendor/composer/installed.json", paths)
        self.assertFalse(any("deposit" in path.lower() or "dxp" in path.lower() for path in paths))
        with self.assertRaises(ValueError):
            source.auth_template_paths("../bento")

    def test_capture_verification_rejects_a_changed_inventory_size_or_source(self):
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()):
            capture = Path(temp)
            index = capture / "source/public/index.php"
            index.parent.mkdir(parents=True)
            index.write_bytes(FRONT)
            hashes = {"public/index.php": source.digest(FRONT)}
            source.save_capture(capture,
                                [("public/index.php", "/index.php", STAMP, len(FRONT), "acquired", "")],
                                hashes, "fixture", source.DOCUMENT_ROOT, source.DOCUMENT_ROOT, "fixture")
            self.assertEqual(source.verify_capture(capture)[1], hashes)

            index.write_bytes(b"!" + FRONT[1:])
            with self.assertRaisesRegex(ValueError, "do not match SOURCE.SHA256SUMS"):
                source.verify_capture(capture)
            index.write_bytes(FRONT + b"\n")
            with self.assertRaisesRegex(ValueError, "Invalid capture size"):
                source.verify_capture(capture)

    def test_targeted_workflow_reuses_only_planned_files_and_reviews_each_download(self):
        self.use_public_layout()
        self.ftp.dirs.add("/config")
        self.ftp.files.update({
            "/composer.json": b'{\n  "email": "author@example.test"\n}\n',
            "/composer.lock": b'{}\n',
            "/config/site.php": b'<?php\n$password = "https://user:fixture-secret@example.test/";\n',
        })
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()) as output:
            staging = Path(temp)
            paths = ("composer.json", "composer.lock", "config/site.php")
            args = self.targeted_args(staging, paths)
            with (patch.object(source, "interactive_username", return_value="fixture"),
                  patch.object(source, "interactive_password", return_value="fixture-password"),
                  patch.object(source, "session", side_effect=self.ftp.connect),
                  patch("builtins.input", side_effect=["CONFIRM", "APPROVE composer.json", "COLLECT"]) as prompts):
                source.targeted_workflow(args)

            capture, = staging.glob("serving-*")
            rows, hashes = source.verify_capture(capture)
            self.assertEqual(len(rows), 6)
            self.assertEqual(set(hashes), {".htaccess", "public/.htaccess", "public/index.php", "composer.json"})
            self.assertEqual([c for c in self.ftp.commands if c.startswith("RETR ")],
                             [f"RETR /{path}" for path in paths])
            self.assertFalse(any("/public/assets" in c for c in self.ftp.commands))
            self.assertEqual(prompts.call_count, 3)
            self.assertIn("APPROVE composer.lock", prompts.call_args.args[0])
            review = output.getvalue()
            self.assertIn("quoted literal for an email, phone or account-number field", review)
            self.assertIn("URL with embedded credentials", review)
            self.assertIn("first matching lines 2", review)
            self.assertNotIn("author@example.test", review)
            self.assertNotIn("fixture-secret", review)

    def test_targeted_workflow_rejects_changed_reference_metadata_before_retrieval(self):
        self.use_public_layout()
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()):
            args = self.targeted_args(Path(temp), ("composer.json",))
            self.ftp.files["/public/index.php"] += b"\n"
            with (patch.object(source, "interactive_username", return_value="fixture"),
                  patch.object(source, "interactive_password", return_value="fixture-password"),
                  patch.object(source, "session", side_effect=self.ftp.connect),
                  patch("builtins.input", return_value="CONFIRM"),
                  self.assertRaisesRegex(ValueError, "metadata changed since the reference capture")):
                source.targeted_workflow(args)
            self.assertFalse(any(c.startswith("RETR ") for c in self.ftp.commands))
            self.assertEqual(list(Path(temp).glob("serving-*")), [])

    def test_targeted_approval_is_rejected_if_remote_metadata_changes_during_review(self):
        self.use_public_layout()
        self.ftp.files["/composer.json"] = b'{}'
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()):
            args = self.targeted_args(Path(temp), ("composer.json",))

            def approve(prompt):
                self.assertFalse(self.ftp.connected)
                if "APPROVE composer.json" in prompt:
                    self.ftp.files["/composer.json"] += b"\n"
                    return "APPROVE composer.json"
                return "CONFIRM"

            with (patch.object(source, "interactive_username", return_value="fixture"),
                  patch.object(source, "interactive_password", return_value="fixture-password"),
                  patch.object(source, "session", side_effect=self.ftp.connect),
                  patch("builtins.input", side_effect=approve),
                  self.assertRaisesRegex(ValueError, "metadata changed during review")):
                source.targeted_workflow(args)
            self.assertEqual(list(Path(temp).glob("serving-*")), [])

    def test_targeted_421_reconnect_resumes_after_the_last_successful_download(self):
        self.use_public_layout()
        self.ftp.dirs.add("/app")
        self.ftp.files.update({"/composer.json": b"{}", "/app/User.php": b"<?php // fixture"})
        sendcmd = self.ftp.sendcmd
        failed = False

        def refuse_once(command):
            nonlocal failed
            if command == "MLST /app" and not failed:
                failed = True
                raise ftplib.error_temp("421 fixture private server text")
            return sendcmd(command)

        def approve(prompt):
            self.assertFalse(self.ftp.connected)
            if prompt.startswith("Type APPROVE "):
                return prompt.removeprefix("Type ").split(" after inspection", 1)[0]
            return "CONFIRM"

        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()) as output:
            args = self.targeted_args(Path(temp), ("composer.json", "app/User.php"))
            with (patch.object(source, "interactive_username", return_value="fixture"),
                  patch.object(source, "interactive_password", return_value="fixture-password") as password,
                  patch.object(source, "session", side_effect=self.ftp.connect) as connect,
                  patch.object(self.ftp, "sendcmd", side_effect=refuse_once),
                  patch("builtins.input", side_effect=approve)):
                source.targeted_workflow(args)
            self.assertTrue(failed)
            self.assertEqual(connect.call_count, 3)
            password.assert_called_once_with()
            self.assertEqual([c for c in self.ftp.commands if c.startswith("RETR ")],
                             ["RETR /composer.json", "RETR /app/User.php"])
            self.assertIn("Reconnecting with verified TLS", output.getvalue())
            self.assertNotIn("fixture private server text", output.getvalue())

    def test_targeted_reconnect_does_not_retry_tls_verification_failures(self):
        with patch.object(source, "session", side_effect=ssl.SSLCertVerificationError("fixture")) as connect:
            with self.assertRaises(ssl.SSLCertVerificationError):
                source.run_targeted_ftps(connect, False, source.DOCUMENT_ROOT, self.fail)
            connect.assert_called_once_with()

    def test_r1_preimages_streams_only_six_replacements_and_proves_addition_absent(self):
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()) as output:
            staging = Path(temp)
            args = self.r1_args(staging)
            contents = set(staging.rglob("*"))
            self.run_r1_check(args)

            reads = [c.removeprefix("RETR /") for c in self.ftp.commands if c.startswith("RETR ")]
            self.assertEqual(reads, sorted(source.R1_REPLACEMENTS))
            self.assertNotIn(f"RETR /{source.R1_ADDITION}", self.ftp.commands)
            self.assertIn(f"MLST /{source.R1_ADDITION}", self.ftp.commands)
            self.assertIn("LIST -a", self.ftp.commands)
            self.assertEqual(output.getvalue().count("OK SHA-256"), 6)
            self.assertIn(f"OK absent  {source.R1_ADDITION}", output.getvalue())
            self.assertEqual(set(staging.rglob("*")), contents)

    def test_r1_preimages_detects_same_size_content_drift_and_existing_addition(self):
        for problem in ("changed bytes", "addition exists", "addition symlink"):
            with self.subTest(problem=problem), tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()):
                args = self.r1_args(Path(temp))
                if problem == "changed bytes":
                    path = sorted(source.R1_REPLACEMENTS)[0]
                    self.ftp.files[f"/{path}"] = self.ftp.files[f"/{path}"].replace(b"serving", b"changed")
                    message = "Live SHA-256 mismatch"
                else:
                    self.ftp.files[f"/{source.R1_ADDITION}"] = b"<?php // unexpected"
                    if problem == "addition symlink":
                        self.ftp.links.add(f"/{source.R1_ADDITION}")
                    message = "Unexpected existing path"
                with self.assertRaisesRegex(ValueError, message):
                    self.run_r1_check(args)

    def test_r1_preimages_distinguishes_permission_failure_from_absence(self):
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()) as output:
            args = self.r1_args(Path(temp))
            sendcmd = self.ftp.sendcmd

            def deny_added_path(command):
                if command == f"MLST /{source.R1_ADDITION}":
                    raise ftplib.error_perm("550 file not found or permission denied")
                return sendcmd(command)

            with (patch.object(self.ftp, "sendcmd", side_effect=deny_added_path),
                  self.assertRaisesRegex(ValueError, "Absence unconfirmed")):
                self.run_r1_check(args)
            self.assertEqual(output.getvalue().count("OK SHA-256"), 6)
            self.assertNotIn("OK absent", output.getvalue())

    def test_r1_preimages_rejects_changed_manifest_before_authentication(self):
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()):
            args = self.r1_args(Path(temp))
            checksum = source.digest(b"<?php // serving fixture")
            args.manifest.write_text(args.manifest.read_text().replace(checksum, "0" * 64, 1))
            with (patch.object(source, "interactive_username") as prompt,
                  self.assertRaisesRegex(ValueError, "manifest does not match the verified serving capture")):
                source.r1_live_preimages(args)
            prompt.assert_not_called()

    def test_targeted_approvals_survive_failed_final_validation_and_require_matching_bytes(self):
        self.use_public_layout()
        self.ftp.files.update({"/composer.json": b'{"v":1}', "/composer.lock": b"{}"})
        with tempfile.TemporaryDirectory() as temp, contextlib.redirect_stdout(io.StringIO()) as output:
            staging = Path(temp)
            args = self.targeted_args(staging, ("composer.json", "composer.lock"))
            sendcmd = self.ftp.sendcmd
            records = staging / ".targeted-approvals"

            def fail_final_validation(command):
                if command == "MLST /composer.lock" and len(list(records.glob("*.tsv"))) == 2:
                    raise ftplib.error_temp("421 fixture private server text")
                return sendcmd(command)

            def approve_first_run(prompt):
                self.assertFalse(self.ftp.connected)
                if "APPROVE composer.lock" in prompt:
                    self.assertEqual(len(list(records.glob("*.tsv"))), 1)
                    return "APPROVE composer.lock"
                if "APPROVE composer.json" in prompt:
                    return "APPROVE composer.json"
                return "CONFIRM"

            with (patch.object(source, "interactive_username", return_value="fixture"),
                  patch.object(source, "interactive_password", return_value="fixture-password"),
                  patch.object(source, "session", side_effect=self.ftp.connect) as connect):
                with (patch.object(self.ftp, "sendcmd", side_effect=fail_final_validation),
                      patch("builtins.input", side_effect=approve_first_run),
                      self.assertRaisesRegex(source.FTPConnectionClosed, "three attempts")):
                    source.targeted_workflow(args)
                self.assertEqual(connect.call_count, 4)
                self.assertEqual(list(staging.glob("serving-*")), [])
                self.assertEqual(len(list(records.glob("*.tsv"))), 2)
                for record in records.glob("*.tsv"):
                    self.assertEqual(record.stat().st_mode & 0o777, 0o600)
                    self.assertNotIn("fixture-password", record.read_text())
                self.assertEqual(records.stat().st_mode & 0o777, 0o700)

                # Composer metadata keeps the same size and mtime in the fixture.
                self.ftp.files["/composer.json"] = b'{"v":2}'
                self.ftp.commands.clear()
                with patch("builtins.input", side_effect=["CONFIRM", "APPROVE composer.json"]) as prompts:
                    source.targeted_workflow(args)
                self.assertEqual(prompts.call_count, 2)
                self.assertIn("APPROVE composer.json", prompts.call_args.args[0])

            self.assertEqual([c for c in self.ftp.commands if c.startswith("RETR ")],
                             ["RETR /composer.json", "RETR /composer.lock"])
            self.assertIn("Reused private approval after SHA-256 verification for composer.lock", output.getvalue())
            capture, = staging.glob("serving-*")
            rows, hashes = source.verify_capture(capture)
            self.assertEqual(hashes["composer.json"], source.digest(b'{"v":2}'))
            self.assertEqual(hashes["composer.lock"], source.digest(b"{}"))
            self.assertEqual(next(row["note"] for row in rows if row["path"] == "composer.lock"),
                             "Reused individual approval after checksum revalidation")

    def test_workflow_approval_saves_only_screened_source(self):
        for approval in ("", "COLLECT"):
            with self.subTest(approval=approval), tempfile.TemporaryDirectory() as temp:
                self.ftp.directory = "/"
                self.ftp.commands.clear()
                staging = Path(temp)
                plan = staging / "REVIEW-PLAN.tsv"
                plan.write_text("path\tstatus\tnote\npublic/index.php\tpending\t\n", encoding="utf-8")
                args = SimpleNamespace(plan=plan, staging=staging, diagnostics=False, release="fixture")
                with (patch.object(source, "interactive_username", return_value="fixture"),
                      patch.object(source, "session", return_value=contextlib.nullcontext(self.ftp)),
                      patch.object(source, "template_paths", return_value={"public/index.php", "config/app.php"}),
                      patch("builtins.input", side_effect=["CONFIRM", "", approval]),
                      contextlib.redirect_stdout(io.StringIO())):
                    source.workflow(args)

                proposal = source.plan_rows(staging / "REVIEW-PLAN.proposed.tsv")
                self.assertIn(("config/app.php", "withheld"), [(r["path"], r["status"]) for r in proposal])
                captures = list(staging.glob("serving-*"))
                if approval:
                    self.assertEqual(len(captures), 1)
                    self.assertEqual((captures[0] / "source/public/index.php").read_bytes(), FRONT)
                    self.assertFalse((captures[0] / "source/config/app.php").exists())
                else:
                    self.assertEqual(captures, [])
                self.assertNotIn("RETR /core/vendor/autoload.php", self.ftp.commands)
                self.assertNotIn("RETR /core/bootstrap/app.php", self.ftp.commands)
                self.assertFalse(any(line.startswith("NLST") for line in self.ftp.commands))


if __name__ == "__main__":
    unittest.main()
