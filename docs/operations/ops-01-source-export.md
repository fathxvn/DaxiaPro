# OPS-01 cPanel source export

## Download from the serving release

1. In **cPanel → File Manager → Settings**, select the DaxiaPro document root, `/home/daxm6284/public_html`, and enable **Show Hidden Files**. Use **View** on the serving `index.php` to locate the Laravel base path it loads. Record both paths and the export date, time zone and release/build ID if shown. If the front controller points outside the document root, follow only its confirmed application path. [cPanel File Manager](https://docs.cpanel.net/cpanel/files/file-manager/)
2. Use **View** as needed to check selected source and configuration for embedded secrets or records. Use **Download** for the individual allowlisted files. Preserve the raw bytes and relative paths. Assemble the ZIP locally so File Manager makes no server-side archive or application changes. [cPanel File Manager](https://docs.cpanel.net/cpanel/files/file-manager/#other-item-actions)
3. Place each file under `source/` in the local staging directory. Preserve Laravel-relative paths. Map the serving front controller, rewrite file and module JSON to `public/index.php`, `public/.htaccess` and `public/assets/json/modules.json` respectively if cPanel shows the public directory under a different name. Export a distinct Laravel-root `.htaccess` as `source/.htaccess` only if it participates in serving and passes review. Record each mapped file's original cPanel path.

Record each downloaded, absent, inaccessible or withheld path in `EXPORT-NOTES.tsv`. Include the cPanel modification timestamp and zone as displayed, byte size, and a short reason for any omission. Missing or withheld items must have distinct statuses. If a file contains sensitive values, omit it and describe the relevant non-secret setting names or presence separately. Record a release change if detected during the downloads.

## File allowlist

Paths below are relative to the Laravel base path, except where the serving public file is mapped as described above. Expand braces to individual names and take only existing source files. For active-theme files use the production theme directory, and record its name in the notes. For the paired patches, the linked 21-file list supplies the exact paths. An item absent from production may be a feature addition, so record absence after checking the path.

| Area | Collect |
| --- | --- |
| Entry, routing and configuration | `public/index.php`, `public/.htaccess`, `bootstrap/{app,providers}.php`, `routes/{web,user,admin,console,utils}.php`, `routes/apis/v1.php`, `app/Providers/{AppServiceProvider,HelperServiceProvider}.php`, `config/{app,auth,session,cache,filesystems}.php`. Include other route or provider files only if the serving bootstrap loads them for these flows. Export configuration only after confirming it contains no secrets. |
| Member and admin authentication | `app/Http/Controllers/User/Auth/{LoginController,RegisterController}.php`, `app/Http/Controllers/Admin/Auth/LoginController.php`, `app/Http/Controllers/Admin/Settings/LoginMethodController.php`, `app/Models/{User,Admin}.php`, `app/Http/Middleware/{OtpVerified,AdminOtpVerified,CheckUserStatus}.php`, and any different serving handler for `/login` or `/register`. From the active theme's `blades/` directory take `user/auth/{login,register,otp}.blade.php`, its `user/auth/passwords/` PHP views, `admin/auth/{login,otp}.blade.php`, its `admin/auth/passwords/` PHP views, and the `layouts/auth.blade.php` and `admin/layouts/auth.blade.php` layouts. Add only directly included auth partials or source scripts that affect the forms. |
| Native P2P | `public/assets/json/modules.json` and any dedicated P2P module manifest. If an implementing module is present, download its provider, route definitions, recipient/transfer/history controllers, models, posting service, views and affected migration definitions. Use exact paths from its manifest or route definitions. Record if only metadata is found, or if the implementing module is inaccessible or vendor-managed. |
| Deposit and Accounting | [All 21 paired runtime files](../audit/deposit-f3-a.md#selective-runtime-manifest), plus `app/Models/{PaymentMethod,Transaction,TradingAccount,Withdrawal}.php`, `app/Services/{NowpaymentService,TradingUtility}.php`, `app/Http/Controllers/User/Trading/TradingAccountController.php`, and the active theme equivalents for Deposit if those paths differ. In the active theme, include `user/deposits/{index,new,scope}.blade.php` and `user/deposits/payments/nowpayments.blade.php` if the checked routes still render them. Include any additional serving payment/proof handlers or wallet posting files identified by these routes. |
| Dependency metadata | `composer.json`, `composer.lock` and, if reviewed and clean, `vendor/composer/installed.json`. If installed metadata contains private URLs or credentials, provide just package names, versions and references for production packages in the notes. |
| Schema definitions | From `database/migrations/`, take the PHP files that create or alter `users`, `admins`, `settings`, `deposits`, `payment_methods`, `transactions`, `trading_accounts`, `withdrawals`, and any native P2P or wallet tables actually used by those routes. Include migrations whose body targets these tables even if the filename is generic. Withhold any definition that embeds sensitive values or records. |
| DXP and license compatibility | If present, take `routes/dxp.php`, `config/dxp.php`, `app/Http/Controllers/PointsDemoController.php`, `app/Http/Middleware/{AuthorizePointsDemo,EnsurePointsDemoAvailable}.php`, `app/Services/PointsDemoLedger.php`, `app/Support/PointsDemo.php`, and `resources/views/dxp/*.blade.php`. For activation include the generic `app/Http/Controllers/Admin/Settings/ActivationController.php`, `app/Services/ActivationSettings.php`, and the active theme's `admin/settings/activation.blade.php` only if they contain no host-specific license values. The install marker and license binding may be reported as presence/status only. |

Exclude the entire `public_html/jaricentre.com/` subtree and all symlinks. Exclude `.env*`, secret and key files, credential-bearing configuration, license data and install markers, production records and SQL dumps, database snapshots and seed data, uploads and payment proofs, `storage/`, `bootstrap/cache/`, logs, sessions, compiled views, backups, `.git/`, `node_modules/`, whole dependency trees, and unrelated assets. The only `vendor/` exception is the reviewed Composer metadata above.

## Local package and checksum

Use the prepared mode-0700 directory `/home/fathan/workspace/backups/daxiapro-ops-01-source.GJIS5h6E` on the shared workstation. The `source/` folder and notes template are ready. On another workstation, set `OPS_EXPORT` to a new private local path and use the same staging layout.

```bash
umask 077
export OPS_EXPORT="$HOME/workspace/backups/daxiapro-ops-01-source.GJIS5h6E"
mkdir -p -m 700 "$OPS_EXPORT/source"
if [ ! -e "$OPS_EXPORT/EXPORT-NOTES.tsv" ]; then
  printf 'archive_path\tcpanel_path\tserver_mtime_and_zone\tbytes\tstatus_or_reason\n' \
    > "$OPS_EXPORT/EXPORT-NOTES.tsv"
fi
```

Set `OPS_EXPORT` to your own staging directory if packaging on another machine. After reviewing the selected files, create the ZIP and hash the finished bytes.

```bash
(
  set -euo pipefail
  umask 077
  cd "$OPS_EXPORT"
  test -n "$(find source -type f -print -quit)"
  test -z "$(find source ! -type d ! -type f -print -quit)"
  test ! -e daxiapro-ops01-source.zip
  find source -type f -print0 | sort -z | xargs -0 sha256sum > SOURCE.SHA256SUMS
  python3 -m zipfile -c daxiapro-ops01-source.zip source EXPORT-NOTES.tsv SOURCE.SHA256SUMS
  sha256sum daxiapro-ops01-source.zip
)
```

Share only `daxiapro-ops01-source.zip` through the agreed private channel. Send the printed SHA-256 through a trusted separate channel. The archive digest verifies the delivered bytes. The notes establish the claimed serving origin and selection.

## Intake and three-way comparison

On receipt, set `OPS_EXPECTED_SHA256` to the independently supplied digest. Verify the ZIP, then list it and review every member against the allowlist before reading source. Keep the payload and reports in the restricted staging directory.

```bash
(
  set -euo pipefail
  cd "$OPS_EXPORT"
  [[ "${OPS_EXPECTED_SHA256:?set the supplied digest}" =~ ^[0-9a-f]{64}$ ]]
  printf '%s  daxiapro-ops01-source.zip\n' "$OPS_EXPECTED_SHA256" | sha256sum -c -
  python3 -m zipfile -l daxiapro-ops01-source.zip
)
```

From the repository root, run the byte comparison below after the member review. It reads the archives directly, verifies the source manifest and compares acquired paths with the November 29 archive and feature checkpoint `4c3b915`. Use the notes for verified absences and scope gaps.

```bash
umask 077
python3 - "$OPS_EXPORT" <<'PY' > "$OPS_EXPORT/three-way-sha256.tsv"
import hashlib
import subprocess
import sys
from pathlib import Path
from zipfile import ZipFile

def digest(data):
    return hashlib.sha256(data).hexdigest()

history = Path.home() / "workspace/backups/daxiapro-2026-11-29/daxiapro-before-deployment-2026-11-29.zip"
feature_commit = subprocess.check_output(["git", "rev-parse", "--verify", "4c3b915^{commit}"]).decode().strip()
with ZipFile(history) as old, ZipFile(Path(sys.argv[1]) / "daxiapro-ops01-source.zip") as current:
    files = [item.filename for item in current.infolist() if not item.is_dir()]
    if len(files) != len(set(files)):
        raise SystemExit("Duplicate ZIP entries")
    manifest = {}
    for line in current.read("SOURCE.SHA256SUMS").decode().splitlines():
        expected, member = line.split("  ", 1)
        if member in manifest:
            raise SystemExit(f"Repeated manifest entry: {member}")
        manifest[member] = expected
    if set(files) != set(manifest) | {"EXPORT-NOTES.tsv", "SOURCE.SHA256SUMS"}:
        raise SystemExit("Archive membership differs from manifest")
    print("path\thistorical_sha256\tcurrent_sha256\tfeature_sha256")
    for member, expected in sorted(manifest.items()):
        path = member.removeprefix("source/")
        if path == member or any(part in {"", ".", ".."} for part in path.split("/")):
            raise SystemExit(f"Invalid source path: {member}")
        actual = digest(current.read(member))
        if actual != expected:
            raise SystemExit(f"Checksum mismatch: {member}")
        previous = digest(old.read(path)) if path in old.NameToInfo else "absent"
        git = subprocess.run(["git", "show", f"{feature_commit}:{path}"], capture_output=True)
        feature = digest(git.stdout) if git.returncode == 0 else "absent"
        print(path, previous, actual, feature, sep="\t")
PY
```

For a changed path, inspect the actual differences privately. For example, when the member login controller exists in all three baselines, run the historical and feature comparisons separately. `diff` exit status 1 reports differences.

```bash
file=app/Http/Controllers/User/Auth/LoginController.php
historical="$HOME/workspace/backups/daxiapro-2026-11-29/daxiapro-before-deployment-2026-11-29.zip"
received="$OPS_EXPORT/daxiapro-ops01-source.zip"
diff -u --label historical --label current \
  <(unzip -p "$historical" "$file") <(unzip -p "$received" "source/$file")
diff -u --label current --label feature \
  <(unzip -p "$received" "source/$file") <(git show "4c3b915:$file")
```

The requester confirmed explicit FTPS login and listing in the development directory on December 7. For source acquisition, the remaining FTPS dependency is an owner-confirmed mapping and read-only access to the allowlisted files in the active serving release. A source-only cPanel export provides the same comparison input without requiring FTPS access to production. If using the listed development ZIP as a candidate, verify its SHA-256 against the local copy before comparing it with the serving export. Runtime, activation, proof access and checkout require separate verification. [OPS-01 serving-source checkpoint](../audit/production-baseline-ops-01a.md#2026-12-07-serving-source-comparison-from-9e418b3)
