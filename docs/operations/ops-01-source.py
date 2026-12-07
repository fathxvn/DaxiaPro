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
ROOT_FILES = {".htaccess", "composer.json", "composer.lock"}
SOURCE_DIRS = {"app", "bootstrap", "config", "database", "modules", "packages",
               "public", "resources", "routes", "vendor"}
EXCLUDED = {"jaricentre.com", "storage", "cache", "caches", "logs", "sessions", "uploads",
            "upload", "proofs", "backups", "backup", "node_modules", "seeders", "factories",
            "dumps", "credentials", "secrets", "keys", "licenses", "install", "records"}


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


def print_template(theme):
    if not re.fullmatch(r"[A-Za-z0-9_-]+", theme):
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
    write_table(sys.stdout, PLAN_COLUMNS, ((path, "pending", "") for path in sorted(paths)))


def front_controller_base(data):
    """Recognize direct Laravel require paths without running any PHP."""
    base_paths = []
    for entry in ("vendor/autoload.php", "bootstrap/app.php"):
        expression = (rf"\brequire(?:_once)?\s+(?:(__DIR__)\s*\.\s*)?"
                      rf"['\"](/[^'\"\r\n]*{re.escape(entry)})['\"]\s*;")
        requirements = re.findall(expression, data.decode("utf-8"))
        if len(requirements) != 1:
            raise ValueError(f"Review the serving {entry} require in cPanel before proceeding")
        relative, target = requirements[0]
        resolved = posixpath.normpath(DOCUMENT_ROOT + target if relative else target)
        base_paths.append(resolved.removesuffix("/" + entry))
    base, bootstrap_base = base_paths
    if base != bootstrap_base:
        raise ValueError("The Composer and Laravel bootstrap paths point to different roots")
    if base != DOCUMENT_ROOT:
        suffix = base.removeprefix(DOCUMENT_ROOT + "/")
        if suffix == base or not safe_path(suffix):
            raise ValueError("The front controller resolves outside the approved FTPS tree")
    return base


def facts(ftp, path, kind):
    response = ftp.sendcmd(f"MLST {path}")
    lines = response.splitlines()
    if len(lines) != 3 or not lines[1].startswith(" ") or not lines[1].split():
        raise ValueError(f"Unexpected file metadata for {path}")
    fields = dict(field.split("=", 1) for field in lines[1].split()[0].split(";") if field)
    fields = {key.lower(): value for key, value in fields.items()}
    if fields.get("type", "").lower() != kind:
        raise ValueError(f"Expected FTP type {kind} for {path}")
    if kind == "dir":
        return fields
    if (not fields.get("size", "").isdigit()
            or not re.fullmatch(r"[0-9]{14}(\.[0-9]+)?", fields.get("modify", ""))):
        raise ValueError(f"Expected a regular file with size and modification time for {path}")
    return fields


def session(username):
    warnings.simplefilter("error", getpass.GetPassWarning)
    password = getpass.getpass("Production FTPS password: ")
    if not password:
        raise ValueError("An interactive FTPS password is required")
    ftp = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=30)
    try:
        ftp.connect(ADDRESS, 21)
        ftp.host = HOST  # Use the canonical name for certificate checks and SNI on both channels.
        ftp.login(username, password)
        ftp.prot_p()
        return ftp
    except BaseException:
        ftp.close()
        raise


def collect(args):
    rows = read_table(args.plan, PLAN_COLUMNS)
    approved = {row["path"] for row in rows if row["status"] == "reviewed"}
    if any(row["status"] not in PLAN_STATUSES for row in rows):
        raise ValueError("Unknown review status in the plan")
    if any(row["status"] in {"absent", "inaccessible", "withheld"} and not row["note"] for row in rows):
        raise ValueError("Record a non-sensitive reason for each omission")
    if "public/index.php" not in approved:
        raise ValueError("Review the serving front controller before collecting any source")
    if not args.staging.is_dir() or args.staging.stat().st_mode & 0o077:
        raise ValueError("Choose an existing private staging directory (mode 0700)")
    if not os.isatty(0):
        raise ValueError("Run collection from a local interactive terminal")
    username = input("Production FTPS username: ").strip()
    if not username or "\r" in username or "\n" in username:
        raise ValueError("A production FTPS username is required")

    with session(username) as ftp:
        if ftp.pwd() != "/":
            raise ValueError("The account does not expose the confirmed document root as FTPS /")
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
                    directories[parent] = facts(ftp, parent, "dir")
            metadata = facts(ftp, server_path, "file")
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

                ftp.retrbinary(f"RETR {server_path}", append)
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
            absolute = (f"{DOCUMENT_ROOT}/{path.removeprefix('public/')}" if path.startswith("public/")
                        else f"{base}/{path}")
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

        for kind, initial in (("dir", directories), ("file", seen)):
            for path, before in initial.items():
                if facts(ftp, path, kind) != before:
                    raise ValueError(f"Source metadata changed during capture: {path}")

    with (capture / "EXPORT-NOTES.tsv").open("x", encoding="utf-8") as file:
        write_table(file, INVENTORY_COLUMNS, inventory)
    entries = "".join(f"{hashes[path]}  source/{path}\n" for path in sorted(hashes))
    (capture / "SOURCE.SHA256SUMS").write_text(entries, encoding="ascii")
    (capture / "CAPTURE.txt").write_text(
        f"started_utc={started}\nfinished_utc={utc_now()}\ndocument_root={DOCUMENT_ROOT}\n"
        f"laravel_base={base}\nrelease={args.release}\n", encoding="utf-8")
    print(f"Captured {len(hashes)} reviewed files. SOURCE.SHA256SUMS and EXPORT-NOTES.tsv are ready.")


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
        else:
            compare(args)
    except (ftplib.Error, getpass.GetPassWarning) as error:
        parser.exit(1, f"Stopped during FTPS capture ({type(error).__name__}). Check the local capture.\n")
    except (OSError, ValueError) as error:
        parser.exit(1, f"Stopped: {error}\n")


if __name__ == "__main__":
    main()
