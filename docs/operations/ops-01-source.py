#!/usr/bin/env python3
"""Collect reviewed OPS-01 source or compare a completed local capture."""

import argparse
import csv
import ftplib
import getpass
import hashlib
import os
import posixpath
import re
import shlex
import ssl
import subprocess
import sys
import tempfile
import warnings
from datetime import datetime, timezone
from pathlib import Path
from zipfile import ZipFile


HOST = "burangrang.iixcp.rumahweb.net"
ADDRESS = "203.175.8.12"
DOCUMENT_ROOT = "/home/daxm6284/public_html"
PUBLIC_FILES = {"public/index.php", "public/.htaccess", "public/assets/json/modules.json"}
PLAN_COLUMNS = ("path", "status", "note")
INVENTORY_COLUMNS = ("path", "server_path", "ftp_mtime_utc", "bytes", "status", "note")
PLAN_STATUSES = {"pending", "reviewed", "absent", "inaccessible", "withheld"}
MAX_PREFLIGHT_FILE = 8 * 1024 * 1024
MAX_PREFLIGHT_TOTAL = 64 * 1024 * 1024
THEME_NAME = r"[A-Za-z0-9_-]+"
AUTH_HANDLERS = (
    "app/Http/Controllers/User/Auth/LoginController.php",
    "app/Http/Controllers/User/Auth/RegisterController.php",
)
SENSITIVE_SOURCE = re.compile(r"""
    -----BEGIN[ ](?:[A-Z]+[ ])*PRIVATE[ ]KEY-----
    | https?://[^\s/'"@]+:[^\s/'"@]+@
    | \b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|AKIA[A-Z0-9]{16}|sk_live_[A-Za-z0-9]{12,})\b
    | \b(?:Bearer|Basic)[ \t]+[A-Za-z0-9+/_.=-]{16,}
    | ['"]?(?:[\w.-]*[_-])?(?:password|passwd|secret|token|(?:api|app|private|access|license)[_-]?key|
        license(?:[_-]?(?:code|binding))?|purchase[_-]?code|email|phone|account[_-]?number)
        ['"]?\s*(?:=>|=(?!=)|:)\s*['"][^'"\r\n]+['"]
    | \b(?:INSERT\s+INTO|COPY\s+[^\n]+\s+FROM\s+stdin)\b
    | \b(?:phpmyadmin SQL Dump|MySQL dump|PostgreSQL database dump)\b
    | \b(?:mysql|pgsql|postgres(?:ql)?|redis|mongodb(?:\+srv)?)://[^\s'"<>]+
    | https?://[^\s/'"]+(?:\.internal|\.local)(?:[/:\s'"<>]|$)
    | [\?&](?:access_token|api_key|secret|password|signature)=[^&\s'"<>]+
""", re.IGNORECASE | re.VERBOSE)
ROOT_FILES = {".htaccess", "composer.json", "composer.lock"}
SOURCE_DIRS = {"app", "bootstrap", "config", "database", "modules", "packages",
               "public", "resources", "routes", "vendor"}
EXCLUDED = {"jaricentre.com", "storage", "cache", "caches", "logs", "sessions", "uploads",
            "upload", "proofs", "backups", "backup", "node_modules", "seeders", "factories",
            "dumps", "credentials", "secrets", "keys", "licenses", "install", "records"}
MLS_FALLBACK_CODES = {"500", "501", "502", "504", "550"}
FTP_MTIME = r"[0-9]{14}(?:\.[0-9]+)?"
UNIX_LIST_ENTRY = re.compile(
    r"([bcdlps-])[rwxstST-]{9}[+@.]? +[0-9]+ +[^\s]+ +[^\s]+ +[0-9]+(?:, +[0-9]+)? +"
    r"[A-Za-z]{3} +[0-9]{1,2} +(?:[0-9]{2}:[0-9]{2}|[0-9]{4}) (.+)"
)


def utc_now():
    return datetime.now(timezone.utc).isoformat()


def digest(data):
    return hashlib.sha256(data).hexdigest()


def safe_path(path):
    return all(re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_.-]*|\.htaccess", part)
               and part.lower() not in EXCLUDED for part in path.split("/"))


def source_path(path):
    if not safe_path(path):
        return False
    if path in ROOT_FILES | PUBLIC_FILES | {"vendor/composer/installed.json"}:
        return True
    root = path.split("/", 1)[0].lower()
    name = path.rsplit("/", 1)[-1].lower()
    if re.search(r"(?:backup|credential|secret|license|installed|private[-_]?key|\.zip\.)", name):
        return False
    if root == "database":
        return path.startswith("database/migrations/") and name.endswith(".php")
    return (root in SOURCE_DIRS - {"vendor"} and "/" in path
            and name.endswith((".php", ".js", ".json")))


def read_table(path, columns):
    with path.open(encoding="utf-8", newline="") as file:
        reader = csv.DictReader(file, delimiter="\t")
        if tuple(reader.fieldnames or ()) != columns:
            raise ValueError(f"Incorrect TSV header in {path.name}")
        rows = list(reader)
    paths = set()
    for row in rows:
        name = row.get("path", "")
        if None in row or None in row.values() or not source_path(name) or name in paths:
            raise ValueError(f"Invalid or duplicate source row in {path.name}")
        paths.add(name)
    return rows


def write_table(file, columns, rows):
    writer = csv.writer(file, delimiter="\t", lineterminator="\n")
    writer.writerow(columns)
    writer.writerows(rows)


def template_paths(theme):
    if not re.fullmatch(THEME_NAME, theme):
        raise ValueError("Enter the reviewed theme directory name")
    manifest = Path(__file__).resolve().parent.parent / "audit/deposit-f3-a.md"
    paired = manifest.read_text().split("## Selective runtime manifest", 1)[1].split("```", 2)[1]
    paths = set(paired.removeprefix("text\n").split()) | ROOT_FILES | PUBLIC_FILES | set("""
bootstrap/app.php bootstrap/providers.php routes/web.php routes/console.php routes/utils.php
app/Providers/AppServiceProvider.php app/Providers/HelperServiceProvider.php
config/app.php config/auth.php config/session.php config/cache.php config/filesystems.php
app/Http/Controllers/User/Auth/LoginController.php app/Http/Controllers/User/Auth/RegisterController.php
app/Http/Controllers/Admin/Auth/LoginController.php app/Http/Controllers/Admin/Settings/LoginMethodController.php
app/Http/Controllers/Admin/Settings/ActivationController.php app/Services/ActivationSettings.php
app/Models/User.php app/Models/Admin.php app/Http/Middleware/OtpVerified.php
app/Http/Middleware/AdminOtpVerified.php app/Http/Middleware/CheckUserStatus.php
app/Models/PaymentMethod.php app/Models/Transaction.php app/Models/TradingAccount.php app/Models/Withdrawal.php
app/Services/NowpaymentService.php app/Services/TradingUtility.php
app/Http/Controllers/User/Trading/TradingAccountController.php vendor/composer/installed.json
routes/dxp.php config/dxp.php app/Http/Controllers/PointsDemoController.php
app/Http/Middleware/AuthorizePointsDemo.php app/Http/Middleware/EnsurePointsDemoAvailable.php
app/Services/PointsDemoLedger.php app/Support/PointsDemo.php
""".split())
    bento = "resources/views/templates/bento/blades/"
    active = f"resources/views/templates/{theme}/blades/"
    paths.update(path.replace(bento, active, 1) for path in tuple(paths) if path.startswith(bento))
    paths.update(active + view + ".blade.php" for view in """
user/auth/login user/auth/register user/auth/otp user/auth/passwords/email user/auth/passwords/otp
user/auth/passwords/reset admin/auth/login admin/auth/otp admin/auth/passwords/email
admin/auth/passwords/otp admin/auth/passwords/reset layouts/auth admin/layouts/auth
admin/settings/activation user/deposits/index user/deposits/new user/deposits/scope
user/deposits/payments/nowpayments
""".split())
    paths.update(f"resources/views/dxp/{view}.blade.php"
                 for view in "history layout member operator p2p unauthorized".split())
    return paths


def print_template(theme):
    write_table(sys.stdout, PLAN_COLUMNS,
                ((path, "pending", "") for path in sorted(template_paths(theme))))


def front_controller_base(data):
    """Recognize direct Laravel require paths without running any PHP."""
    source = data.decode("utf-8")
    tokens = re.compile(r"('(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\")|/\*.*?\*/|//[^\n]*|\#[^\n]*",
                        re.DOTALL)
    source = tokens.sub(lambda match: (match[1] if match[1] and "\n" not in match[1]
                                      else re.sub(r"[^\n]", " ", match[0])), source)
    base_paths = []
    for entry in ("vendor/autoload.php", "bootstrap/app.php"):
        suffix = "/" + entry
        expression = (r"^[ \t]*(?:(?:\$[A-Za-z_]\w*\s*=\s*|return\s+))?"
                      r"require(?:_once)?\s+(?:(__DIR__)\s*\.\s*)?"
                      rf"(['\"])(/[^'\"\r\n]*{re.escape(entry)})\2\s*;")
        requirements = re.findall(expression, source, re.MULTILINE)
        if len(requirements) != 1:
            raise ValueError(f"Could not verify a single literal serving {entry} require")
        relative, _, target = requirements[0]
        if ".." in target.split("/"):
            raise ValueError(f"The serving {entry} require uses parent traversal")
        if not target.endswith(suffix) or not safe_path(target[1:]):
            raise ValueError(f"The serving {entry} require does not specify a safe literal path")
        resolved = DOCUMENT_ROOT + target if relative else target
        base_paths.append(resolved.removesuffix(suffix))
    base, bootstrap_base = base_paths
    if base != bootstrap_base:
        raise ValueError("The Composer and Laravel bootstrap paths point to different roots")
    if base != DOCUMENT_ROOT:
        suffix = base.removeprefix(DOCUMENT_ROOT + "/")
        if suffix == base or not safe_path(suffix):
            raise ValueError("The front controller resolves outside the approved FTPS tree")
    return base


class SourceFTP(ftplib.FTP_TLS):
    def putcmd(self, line):
        # ftplib may issue TYPE or PASV before the requested data command.
        command = line.split(" ", 1)[0]
        self.command = line if line in {"TYPE A", "TYPE I", "LIST -a"} else command
        super().putcmd(line)


def session(username):
    warnings.simplefilter("error", getpass.GetPassWarning)
    password = getpass.getpass("Production FTPS password: ")
    if not password:
        raise ValueError("An interactive FTPS password is required")
    ftp = SourceFTP(context=ssl.create_default_context(), timeout=30)
    try:
        ftp.connect(ADDRESS, 21)
        ftp.host = HOST  # Use the canonical name for certificate checks and SNI on both channels.
        ftp.login(username, password)
        ftp.prot_p()
        return ftp
    except BaseException:
        ftp.close()
        raise


def plan_rows(path):
    rows = read_table(path, PLAN_COLUMNS)
    if any(row["status"] not in PLAN_STATUSES for row in rows):
        raise ValueError("Unknown review status in the plan")
    if any(row["status"] in {"absent", "inaccessible", "withheld"} and not row["note"].strip()
           for row in rows):
        raise ValueError("Record a non-sensitive reason for each omission")
    return rows


def interactive_username(staging):
    if staging.is_symlink() or not staging.is_dir() or staging.stat().st_mode & 0o077:
        raise ValueError("Choose an existing private staging directory (mode 0700)")
    if not os.isatty(0):
        raise ValueError("Run collection from a local interactive terminal")
    username = input("Production FTPS username: ").strip()
    if not username or "\r" in username or "\n" in username:
        raise ValueError("A production FTPS username is required")
    return username


def server_location(base, path):
    if path.startswith("public/"):
        return f"{DOCUMENT_ROOT}/{path.removeprefix('public/')}"
    return f"{base}/{path}"


def save_capture(capture, inventory, hashes, started, base, release):
    with (capture / "EXPORT-NOTES.tsv").open("x", encoding="utf-8") as file:
        write_table(file, INVENTORY_COLUMNS, inventory)
    entries = "".join(f"{hashes[path]}  source/{path}\n" for path in sorted(hashes))
    (capture / "SOURCE.SHA256SUMS").write_text(entries, encoding="ascii")
    (capture / "CAPTURE.txt").write_text(
        f"started_utc={started}\nfinished_utc={utc_now()}\ndocument_root={DOCUMENT_ROOT}\n"
        f"laravel_base={base}\nrelease={release}\n", encoding="utf-8")
    print(f"Captured {len(hashes)} reviewed files. SOURCE.SHA256SUMS and EXPORT-NOTES.tsv are ready.")


def collect(args):
    rows = plan_rows(args.plan)
    if not any(row["path"] == "public/index.php" and row["status"] == "reviewed" for row in rows):
        raise ValueError("Review the serving front controller before collecting any source")

    with session(interactive_username(args.staging)) as ftp:
        if ftp.pwd() != "/":
            raise ValueError("The account does not expose the confirmed document root as FTPS /")
        inspector = SourceMetadata(ftp, args.diagnostics)
        started = utc_now()
        capture = Path(tempfile.mkdtemp(prefix="serving-", dir=args.staging))
        print(f"Private capture directory: {capture}", flush=True)
        seen = {}
        directories = {}
        hashes = {}

        def download(path, server_path):
            parent = ""
            for part in server_path.split("/")[1:-1]:
                parent += f"/{part}"
                if parent not in directories:
                    directories[parent] = inspector.facts(parent, "dir")
            metadata = inspector.facts(server_path, "file")
            expected_size = int(metadata["size"])
            local = capture / "source" / path
            local.parent.mkdir(parents=True, exist_ok=True)
            checksum = hashlib.sha256()
            with local.open("xb") as file:
                def append(block):
                    if file.tell() + len(block) > expected_size:
                        raise ValueError(f"Source size changed during transfer: {path}")
                    checksum.update(block)
                    file.write(block)

                inspector.request(server_path, ftp.retrbinary, f"RETR {server_path}", append)
                if file.tell() != expected_size:
                    raise ValueError(f"Source size changed during transfer: {path}")
            hashes[path] = checksum.hexdigest()
            seen[server_path] = metadata
            return local

        front = download("public/index.php", "/index.php")
        base = front_controller_base(front.read_bytes())
        if base != args.laravel_base.rstrip("/"):
            raise ValueError("The downloaded front controller disagrees with the reviewed Laravel base")
        print(f"Front controller resolves Laravel to {base}", flush=True)

        inventory = []
        for row in rows:
            path = row["path"]
            absolute = server_location(base, path)
            server_path = absolute.removeprefix(DOCUMENT_ROOT)
            modified = size = ""
            status = row["status"]
            if status == "reviewed":
                if path != "public/index.php":
                    if server_path in seen:
                        raise ValueError(f"Multiple reviewed paths map to {server_path}")
                    download(path, server_path)
                modified, size = (seen[server_path][key] for key in ("modify", "size"))
                status = "acquired"
            inventory.append((path, absolute, modified, size, status, row["note"]))

        inspector.listings.clear()
        for kind, initial in (("dir", directories), ("file", seen)):
            for path, before in initial.items():
                if inspector.facts(path, kind) != before:
                    raise ValueError(f"Source metadata changed during capture: {path}")

    save_capture(capture, inventory, hashes, started, base, args.release)


class PathUnavailable(ValueError):
    def __init__(self, status, note, *, command=None, code=None, missing=False):
        super().__init__(note)
        self.status = status
        self.note = note
        self.command = command
        self.code = code
        self.missing = missing

    def permits_fallback(self, command):
        return self.command == command and self.code in MLS_FALLBACK_CODES


def mlsx_entry(line):
    raw, _, name = line.partition(" ")
    if not name or not raw.endswith(";"):
        raise ValueError("Malformed MLS entry")
    fields = {}
    for field in raw[:-1].split(";"):
        key, separator, value = field.partition("=")
        key = key.lower()
        if not separator or not key or key in fields:
            raise ValueError("Malformed or duplicate MLS fact")
        fields[key] = value
    return name, fields


class SourceMetadata:
    def __init__(self, ftp, diagnostics):
        self.ftp = ftp
        self.diagnostics = diagnostics
        self.listings = {}
        self.cwd = "/"

    def request(self, path, operation, *args):
        try:
            response = operation(*args)
        except ftplib.Error as error:
            reply = re.match(r"[1-5][0-9]{2}\b", str(error))
            code = reply[0] if reply else None
            command = self.ftp.command
            note = f"FTPS {command} for {path}: {code or 'invalid reply'}"
            if self.diagnostics:
                print(note, file=sys.stderr, flush=True)
            if isinstance(error, ftplib.error_perm):
                missing = code == "550" and re.search(r"no such file|not found|does not exist",
                                                       str(error), re.I)
                raise PathUnavailable("inaccessible", note, command=command, code=code,
                                      missing=missing) from None
            raise ValueError(note) from None
        return response

    def listing(self, parent, command):
        key = (parent, command)
        if key in self.listings:
            return self.listings[key]
        if command != "MLSD" and self.cwd != parent:
            self.cwd = None
            self.request(parent, self.ftp.cwd, parent)
            if self.request(parent, self.ftp.pwd) != parent:
                raise ValueError(f"FTPS PWD did not confirm the LIST directory {parent}")
            self.cwd = parent
        lines = []
        wire = f"MLSD {parent}" if command == "MLSD" else command
        try:
            response = self.request(parent, self.ftp.retrlines, wire, lines.append)
        except PathUnavailable as error:
            if command != "MLSD" or not error.permits_fallback("MLSD"):
                raise
            self.listings[key] = None
            return None
        if self.diagnostics and command != "MLSD":
            print(f"FTPS {command} for {parent}: {response[:3]}", file=sys.stderr, flush=True)

        entries = {}
        for index, line in enumerate(lines):
            if command == "MLSD":
                try:
                    name, fields = mlsx_entry(line)
                except ValueError:
                    raise PathUnavailable("inaccessible", f"Malformed FTPS MLSD listing for {parent}") from None
                kind = fields.get("type", "").lower()
                if kind in {"cdir", "pdir"}:
                    continue
            else:
                if index == 0 and re.fullmatch(r"total +[0-9]+", line):
                    continue
                entry = UNIX_LIST_ENTRY.fullmatch(line)
                if entry is None:
                    raise PathUnavailable("inaccessible", f"Unrecognized FTPS LIST format for {parent}")
                mode, name = entry.groups()
                if mode == "l":
                    name = name.partition(" -> ")[0]
                kind = {"-": "file", "d": "dir"}.get(mode, mode)
            if name in {".", ".."}:
                continue
            if not name or "/" in name or name in entries or any(ord(char) < 32 for char in name):
                raise PathUnavailable("inaccessible", f"Ambiguous FTPS {command} listing for {parent}")
            entries[name] = kind
        self.listings[key] = entries
        return entries

    def facts(self, path, kind):
        if not path.startswith("/") or not safe_path(path[1:]):
            raise ValueError("FTPS path falls outside the approved tree")
        parent, name = posixpath.split(path)
        if parent != "/":
            self.facts(parent, "dir")
        machine_listing = self.listing(parent, "MLSD")
        machine_type = machine_listing.get(name) if machine_listing is not None else None
        # Some servers report the target's type in MLSD and MLST for a symlink.
        listed = self.listing(parent, "LIST").get(name)
        if listed is None and name.startswith("."):
            listed = self.listing(parent, "LIST -a").get(name)
        if listed is not None and listed != kind:
            raise PathUnavailable("withheld", f"FTPS lists a link or unexpected object type for {path}")
        if machine_type is not None and machine_type != kind:
            raise PathUnavailable("withheld", f"FTPS MLSD lists a link or unexpected object type for {path}")
        try:
            response = self.request(path, self.ftp.sendcmd, f"MLST {path}")
        except PathUnavailable as error:
            if listed is None and machine_type is None and error.command == "MLST" and error.missing:
                raise PathUnavailable("absent", f"{error.note} (path missing)") from None
            if listed != kind or not error.permits_fallback("MLST"):
                raise
            fields = {"type": kind}
        else:
            lines = response.split("\n")
            try:
                if (len(lines) != 3 or not lines[0].startswith("250-")
                        or not lines[1].startswith(" ") or not lines[2].startswith("250 ")):
                    raise ValueError("Unexpected MLST response")
                reported, fields = mlsx_entry(lines[1][1:])
                if reported not in {name, path} or fields.get("type", "").lower() != kind:
                    raise ValueError("MLST did not confirm the path and object type")
            except ValueError:
                raise PathUnavailable("withheld", f"FTPS MLST did not verify a regular {kind} at {path}") from None
        if listed is None or (machine_listing is not None and machine_type is None):
            raise PathUnavailable("inaccessible", f"No typed parent listing entry for {path}")
        if kind == "file":
            if "size" not in fields:
                self.request(path, self.ftp.voidcmd, "TYPE I")
                fields["size"] = self.file_fact(path, "SIZE", r"[0-9]+")
            if "modify" not in fields:
                fields["modify"] = self.file_fact(path, "MDTM", FTP_MTIME)
            if not re.fullmatch(r"[0-9]+", fields["size"]) or not re.fullmatch(FTP_MTIME, fields["modify"]):
                raise PathUnavailable("withheld", f"FTPS size or UTC modification time is invalid for {path}")
        return fields

    def file_fact(self, path, command, pattern):
        response = self.request(path, self.ftp.sendcmd, f"{command} {path}")
        match = re.fullmatch(rf"213 ({pattern})", response)
        if match is None:
            raise PathUnavailable("withheld", f"Malformed FTPS {command} metadata for {path}")
        return match[1]


def screened_source(inspector, path, budget):
    metadata = inspector.facts(path, "file")
    size = int(metadata["size"])
    if size > min(MAX_PREFLIGHT_FILE, budget):
        raise PathUnavailable("withheld", "Exceeds the in-memory screening limit")
    data = bytearray()

    def append(block):
        if len(data) + len(block) > size:
            raise ValueError("FTPS file size changed during screening. Restart the workflow.")
        data.extend(block)

    inspector.request(path, inspector.ftp.retrbinary, f"RETR {path}", append)
    if len(data) != size or metadata != inspector.facts(path, "file"):
        raise ValueError(f"FTPS file metadata changed during screening for {path}. Restart the workflow.")
    try:
        source = data.decode("utf-8")
    except UnicodeDecodeError:
        raise PathUnavailable("withheld", "Source could not be screened as UTF-8 text") from None
    if not source or "\x00" in source or SENSITIVE_SOURCE.search(source):
        raise PathUnavailable("withheld", "Content screening flagged the file for private review")
    return data, metadata


def theme_from_auth(screened):
    themes = set()
    for path in AUTH_HANDLERS:
        if path not in screened:
            continue
        source = screened[path][0].decode("utf-8")
        themes.update(re.findall(rf"\bview\(\s*['\"]templates\.({THEME_NAME})\.blades\.", source))
        themes.update(re.findall(rf"\$template\s*=\s*['\"]({THEME_NAME})['\"]\s*;", source))
        if re.search(r"\$template\s*=\s*config\(", source):
            return ""
    return themes.pop() if len(themes) == 1 else ""


def save_proposal(staging, rows):
    target = staging / "REVIEW-PLAN.proposed.tsv"
    with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", newline="", dir=staging,
                                     delete=False) as file:
        temporary = Path(file.name)
        try:
            write_table(file, PLAN_COLUMNS, ((path, *entry) for path, entry in sorted(rows.items())))
            file.close()
            temporary.replace(target)
        finally:
            temporary.unlink(missing_ok=True)
    return target


def approve_proposal(proposal, proposed, screened):
    print(f"Proposed plan: {proposal}")
    print(f"{len(screened)} files passed screening and are pending your approval.")
    print("To omit a screened path, edit its status to withheld and give a non-sensitive reason.")
    while True:
        answer = input("Enter VIEW, EDIT, or COLLECT. Press Enter to stop after preflight: ").strip()
        if answer == "VIEW":
            for row in plan_rows(proposal):
                print("\t".join(row[column] for column in PLAN_COLUMNS))
        elif answer == "EDIT":
            editor = shlex.split(os.getenv("VISUAL") or os.getenv("EDITOR") or "vi")
            subprocess.run([*editor, str(proposal)], check=False)
        elif answer == "COLLECT":
            rows = plan_rows(proposal)
            if {row["path"] for row in rows} != proposed.keys():
                raise ValueError("The proposal paths changed. Restart preflight.")
            for row in rows:
                path, status, note = (row[column] for column in PLAN_COLUMNS)
                if (status, note) == proposed[path]:
                    if path in screened:
                        row["status"] = "reviewed"
                elif path not in screened or status != "withheld":
                    raise ValueError("You can only withhold screened files in the proposal")
            return rows
        elif not answer:
            return None


def workflow(args):
    seed = {row["path"]: row for row in plan_rows(args.plan)}
    if seed.get("public/index.php", {}).get("status") == "withheld":
        raise ValueError("The seed plan withholds the required serving front controller")
    if args.plan.resolve() == (args.staging / "REVIEW-PLAN.proposed.tsv").resolve():
        raise ValueError("Use the original REVIEW-PLAN.tsv as the seed")
    with session(interactive_username(args.staging)) as ftp:
        if ftp.pwd() != "/":
            raise ValueError("The account does not expose its document root as FTPS /")
        if input(f"Type CONFIRM to confirm this FTPS account maps to {DOCUMENT_ROOT}: ") != "CONFIRM":
            return
        started = utc_now()
        inspector = SourceMetadata(ftp, args.diagnostics)
        try:
            front = screened_source(inspector, "/index.php", MAX_PREFLIGHT_TOTAL)
            base = front_controller_base(front[0])
            prefix = base.removeprefix(DOCUMENT_ROOT)
            for entry in ("vendor/autoload.php", "bootstrap/app.php"):
                inspector.facts(f"{prefix}/{entry}", "file")
        except PathUnavailable as error:
            raise ValueError(f"Serving front controller or Laravel target: {error.note}") from None
        print(f"Serving index.php resolves Laravel to {base}")

        screened = {"public/index.php": front}
        proposed = {"public/index.php": ("pending", "Passed automated screening")}
        budget = MAX_PREFLIGHT_TOTAL - len(front[0])

        def screen(path):
            nonlocal budget
            if seed.get(path, {}).get("status") == "withheld":
                proposed[path] = ("withheld", "Withheld in the seed plan")
                return
            if path == ".htaccess" and base == DOCUMENT_ROOT:
                proposed[path] = ("withheld", "Duplicate of the serving public/.htaccess")
                return
            server_path = server_location(base, path).removeprefix(DOCUMENT_ROOT)
            try:
                result = screened_source(inspector, server_path, budget)
            except PathUnavailable as error:
                proposed[path] = (error.status, error.note)
            else:
                budget -= len(result[0])
                screened[path] = result
                proposed[path] = ("pending", "Passed automated screening")

        for path in AUTH_HANDLERS:
            screen(path)
        theme = theme_from_auth(screened)
        if theme:
            print(f"Static member auth references suggest the {theme} theme.")
        else:
            print("FTPS could not identify the effective theme from static auth source. Bento stays a candidate.")
        override = input("Enter the confirmed theme directory if known, or press Enter: ").strip()
        allowed = template_paths("bento") | template_paths(override or theme or "bento")
        print("Checking candidate paths and screening source in memory.", flush=True)
        for path in sorted(allowed - proposed.keys()):
            screen(path)
        for path in seed.keys() - allowed:
            if seed[path]["status"] == "withheld":
                proposed[path] = ("withheld", "Withheld in the seed plan")
            else:
                proposed[path] = ("pending", "Requires specific allowlist review outside automated scope")

        proposal = save_proposal(args.staging, proposed)
        rows = approve_proposal(proposal, proposed, screened)
        if rows is None:
            return
        if not any(row["path"] == "public/index.php" and row["status"] == "reviewed" for row in rows):
            raise ValueError("Collection requires approval of the serving front controller")

        inspector.listings.clear()
        inventory = []
        hashes = {}
        for row in rows:
            path, status, note = (row[column] for column in PLAN_COLUMNS)
            absolute = server_location(base, path)
            modified = size = ""
            if status == "reviewed":
                data, metadata = screened[path]
                try:
                    current = inspector.facts(absolute.removeprefix(DOCUMENT_ROOT), "file")
                except PathUnavailable as error:
                    raise ValueError(f"FTPS path could not be verified after approval: {error.note}") from None
                if current != metadata:
                    raise ValueError(f"FTPS metadata changed after screening: {path}")
                modified, size = metadata["modify"], metadata["size"]
                hashes[path] = digest(data)
                status = "acquired"
            inventory.append((path, absolute, modified, size, status, note))

    capture = Path(tempfile.mkdtemp(prefix="serving-", dir=args.staging))
    print(f"Private capture directory: {capture}", flush=True)
    for path in hashes:
        local = capture / "source" / path
        local.parent.mkdir(parents=True, exist_ok=True)
        with local.open("xb") as file:
            file.write(screened[path][0])
    save_capture(capture, inventory, hashes, started, base, args.release)


def zip_hash(archive, path):
    if path not in archive.NameToInfo:
        return "absent"
    return digest(archive.read(path))


def compare(args):
    capture = args.capture
    if not (capture / "CAPTURE.txt").is_file():
        raise ValueError("Use a completed FTPS capture")
    rows = read_table(capture / "EXPORT-NOTES.tsv", INVENTORY_COLUMNS)
    acquired = {row["path"] for row in rows if row["status"] == "acquired"}
    if "public/index.php" not in acquired:
        raise ValueError("The capture is missing the serving front controller")
    source = capture / "source"
    if source.is_symlink():
        raise ValueError("The source directory is a link")
    files = list(source.rglob("*"))
    if any(path.is_symlink() or not (path.is_file() or path.is_dir()) for path in files):
        raise ValueError("The source directory contains a link or special file")
    present = {path.relative_to(source).as_posix() for path in files if path.is_file()}
    if acquired != present:
        raise ValueError("The inventory and acquired file paths differ")
    serving = {path: digest((source / path).read_bytes()) for path in sorted(acquired)}
    expected = "".join(f"{sha256}  source/{path}\n" for path, sha256 in serving.items())
    if expected != (capture / "SOURCE.SHA256SUMS").read_text(encoding="ascii"):
        raise ValueError("The acquired files do not match SOURCE.SHA256SUMS")
    with args.development.open("rb") as file:
        dev_digest = hashlib.file_digest(file, "sha256").hexdigest()
    if args.development_sha256 and dev_digest != args.development_sha256.lower():
        raise ValueError("The local development ZIP does not match the supplied SHA-256")

    feature_tree = set(subprocess.check_output(["git", "ls-tree", "-r", "--name-only", "4c3b915"],
                                               text=True).splitlines())
    report = []
    with ZipFile(args.history) as history, ZipFile(args.development) as development:
        for archive in (history, development):
            if len(archive.namelist()) != len(archive.NameToInfo):
                raise ValueError("A baseline archive has duplicate entries")
        for row in rows:
            path, status = row["path"], row["status"]
            if status not in {"acquired", "absent"}:
                report.append((path, status, "", "", "", ""))
                continue
            feature = (digest(subprocess.check_output(["git", "show", f"4c3b915:{path}"]))
                       if path in feature_tree else "absent")
            report.append((path, status, serving.get(path, ""), zip_hash(history, path),
                           zip_hash(development, path), feature))
    with (capture / "source-comparison.tsv").open("w", encoding="utf-8") as file:
        write_table(file, ("path", "serving_status", "serving_sha256", "historical_sha256",
                           "development_zip_sha256", "feature_4c3b915_sha256"), report)
    provenance = "custodian digest matched" if args.development_sha256 else "workstation ZIP only"
    (capture / "DEVELOPMENT-ZIP.txt").write_text(f"sha256={dev_digest}\nprovenance={provenance}\n",
                                                 encoding="ascii")
    evidence = ("CAPTURE.txt", "DEVELOPMENT-ZIP.txt", "EXPORT-NOTES.tsv", "SOURCE.SHA256SUMS",
                "source-comparison.tsv")
    (capture / "EVIDENCE.SHA256SUMS").write_text(
        "".join(f"{digest((capture / path).read_bytes())}  {path}\n" for path in evidence),
        encoding="ascii")
    print(f"Compared {len(acquired)} verified source files. Development provenance: {provenance}.")


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    template = commands.add_parser("template", help="print a pending review plan")
    template.add_argument("--theme", required=True)
    acquisition = commands.add_parser("collect", help="collect exact reviewed paths by explicit FTPS")
    acquisition.add_argument("plan", type=Path)
    acquisition.add_argument("--staging", type=Path, required=True)
    acquisition.add_argument("--laravel-base", required=True)
    acquisition.add_argument("--release", default="unknown")
    acquisition.add_argument("--diagnostics", action="store_true", help="show FTPS refusals and LIST results")
    interactive = commands.add_parser("workflow", help="screen FTPS source and collect after approval")
    interactive.add_argument("plan", type=Path, help="seed REVIEW-PLAN.tsv")
    interactive.add_argument("--staging", type=Path, required=True)
    interactive.add_argument("--release", default="unknown")
    interactive.add_argument("--diagnostics", action="store_true", help="show FTPS refusals and LIST results")
    comparison = commands.add_parser("compare", help="verify a capture and compare local baselines")
    comparison.add_argument("capture", type=Path)
    backups = Path.home() / "workspace/backups"
    comparison.add_argument("--history", type=Path, default=backups / "daxiapro-2026-11-29"
                            / "daxiapro-before-deployment-2026-11-29.zip")
    comparison.add_argument("--development", type=Path, default=backups / "daxiapro-source.zip")
    comparison.add_argument("--development-sha256")
    args = parser.parse_args()
    try:
        if args.command == "template":
            print_template(args.theme)
        elif args.command == "collect":
            collect(args)
        elif args.command == "workflow":
            workflow(args)
        else:
            compare(args)
    except (ftplib.Error, getpass.GetPassWarning) as error:
        parser.exit(1, f"Stopped during FTPS capture ({type(error).__name__}). Check the local capture.\n")
    except (EOFError, KeyboardInterrupt):
        parser.exit(1, "Stopped by operator.\n")
    except (OSError, ValueError) as error:
        parser.exit(1, f"Stopped: {error}\n")


if __name__ == "__main__":
    main()
