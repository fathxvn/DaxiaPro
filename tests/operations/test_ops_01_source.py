import contextlib
import ftplib
import importlib.util
import io
import posixpath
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
