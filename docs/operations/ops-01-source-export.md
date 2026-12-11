# OPS-01 serving source acquisition

## Interactive production FTPS

Run the combined preflight and collection from a local terminal at the repository root with Python 3.11 or newer. Confirm the FTP account's directory is the production document root through the existing cPanel account mapping or hosting confirmation. When the typed root listing has no `index.php`, the script checks the root `.htaccess` rewrite into `public/` and the `public/.htaccess` rewrite to `index.php`. It verifies that `public/index.php` loads `vendor/autoload.php` and `bootstrap/app.php` from the same approved application root. The inventory records the original paths for both rewrite files and all public files. If the serving rules use a different rewrite chain, verify it in cPanel and use the [file-by-file export](#download-from-the-serving-release).

The script can suggest a theme from literal auth views. For a runtime-selected theme, enter the confirmed theme if known or keep the Bento candidate. Source bytes are screened in memory. The proposal contains paths and generic findings. Pattern screening cannot establish that a file is free of all sensitive content, and symlink checks depend on the types reported by the FTP server.

```bash
OPS_EXPORT=/home/fathan/workspace/backups/daxiapro-ops-01-source.GJIS5h6E
python3 docs/operations/ops-01-source.py workflow "$OPS_EXPORT/REVIEW-PLAN.tsv" \
  --staging "$OPS_EXPORT" --diagnostics
```

Diagnostics report the FTPS command, account-relative path, and numeric reply for refusals and `LIST` results. The script requires exact Unix-style `LIST` entries for every path component because some servers report the symlink target’s type through `MLSD` and `MLST`. If `MLSD` is refused, the typed `LIST` supplies the directory evidence. A hidden candidate missing from `LIST` also gets a `LIST -a` check. If `MLST` cannot supply size or modification time, the script requires binary `SIZE` and UTC `MDTM`. Links and ambiguous types stop collection of the affected path. `NLST` provides names only and cannot verify file types.

Enter the FTPS credentials at the prompts. At the approval prompt, use `VIEW` to read `REVIEW-PLAN.proposed.tsv` or `EDIT` to open it in your terminal editor. A `pending` row with `Passed automated screening` is eligible for collection. To exclude one, change it to `withheld` and give a non-sensitive reason. Other rows stay outside the capture. Enter `COLLECT` to approve the eligible rows, or press Enter to stop with the proposal alone. The next preflight refreshes that proposal. Exact paths outside the built-in candidates, such as site-specific migrations or P2P files, still require individual allowlist review. A completed collection uses the existing capture inventory and checksums.

### Manual source selection

The requester confirmed production authentication with exit code 0 and a source directory listing. Run collection from a local terminal at the repository root with Python 3.11 or newer. The collector connects to `203.175.8.12` on port 21 using explicit FTPS and validates `burangrang.iixcp.rumahweb.net` on both channels. Enter the production account name and password directly at the prompts. The password prompt disables echo. [Python FTPS reference](https://docs.python.org/3/library/ftplib.html#ftplib.FTP_TLS) · [FTP file metadata](https://www.rfc-editor.org/rfc/rfc3659.html#section-7)

1. Confirm `daxiapro.com` serves `/home/daxm6284/public_html` in cPanel. View the document-root `.htaccess` and the serving `index.php`. For the rewrite into `public/`, also view `public/.htaccess` and `public/index.php`. Resolve the Composer autoload and Laravel bootstrap paths to the same Laravel base and confirm the files shown in the FTP account correspond to that tree. Confirm the effective theme from approved hosting evidence and note the active release ID if available. Check the selected files and each parent directory for symlinks in File Manager. If the controller is indirect or points outside the account tree, use the [cPanel export](#download-from-the-serving-release) for the confirmed paths.
2. Create a local review plan. At the theme prompt, use the directory name established in step 1. The template includes the 21 paired paths, their active-theme equivalents, and the known auth, routing, dependency and DXP candidates.

   ```bash
   umask 077
   export OPS_EXPORT="$HOME/workspace/backups/daxiapro-ops-01-source.GJIS5h6E"
   mkdir -p -m 700 "$OPS_EXPORT"
   read -r -p 'Reviewed active theme directory: ' OPS_THEME
   (set -o noclobber; python3 docs/operations/ops-01-source.py template --theme "$OPS_THEME" \
     > "$OPS_EXPORT/REVIEW-PLAN.tsv")
   ```

3. Review against the [file allowlist](#file-allowlist). In `REVIEW-PLAN.tsv`, change `pending` to `reviewed` only after confirming the exact path is in scope and clean, including configuration, package metadata, migrations and module manifests. Add exact paths for relevant migrations, native P2P source, directly included auth files and any other items discovered within the allowlist. Record why each additional path is needed. Use `absent` for confirmed missing paths, `inaccessible` for access failures, and `withheld` for exclusions. Add a brief non-sensitive note for each omission. With a root `index.php` and a Laravel base at the document root, record the duplicate `.htaccess` row as `withheld` and review `public/.htaccess` as the serving copy. With the rewrite into `public/`, review both `.htaccess` and `public/.htaccess` for the manual collector. Leave unreviewed items `pending`. Exclude the separately hosted site, symlinks, environment files, backups, ZIP archives, storage, credentials, license data, production records and uploads.
4. Run the download. Enter the absolute Laravel base resolved from the serving controller and the release ID if known. The collector verifies the serving mapping first, sends retrieval requests for exact reviewed paths, and checks file type, size and UTC modification metadata. A transfer or metadata check that fails after capture starts leaves a private partial directory without a completion receipt. If the server supplies insufficient metadata, use the cPanel file-by-file method.

   ```bash
   read -r -p 'Reviewed absolute Laravel base: ' OPS_LARAVEL_BASE
   read -r -p 'Release ID, if known: ' OPS_RELEASE
   python3 docs/operations/ops-01-source.py collect "$OPS_EXPORT/REVIEW-PLAN.tsv" \
     --staging "$OPS_EXPORT" --laravel-base "$OPS_LARAVEL_BASE" \
     --release "${OPS_RELEASE:-unknown}"
   ```

5. Set `OPS_CAPTURE` to the private directory printed by the collector. Check the November 29 source archive against its recorded SHA-256 and run the local comparison. The default development input is the independently found November 28 workstation ZIP. If the custodian confirms that the FTPS-listed ZIP is the intended candidate and supplies its SHA-256 independently, also pass `--development-sha256 DIGEST`. A current loose development tree needs a separate reviewed inventory and file hashes.

   ```bash
   read -r -p 'Completed capture directory: ' OPS_CAPTURE
   (
     set -euo pipefail
     cd "$HOME/workspace/backups/daxiapro-2026-11-29"
     awk '$2 == "daxiapro-before-deployment-2026-11-29.zip"' SHA256SUMS | sha256sum -c -
   ) && python3 docs/operations/ops-01-source.py compare "$OPS_CAPTURE" && (
     cd "$OPS_CAPTURE" && sha256sum -c SOURCE.SHA256SUMS && sha256sum -c EVIDENCE.SHA256SUMS
   )
   ```

The comparison writes one row per planned path to `source-comparison.tsv`, with serving, November 29, workstation ZIP and feature `4c3b915` hashes where applicable. `EXPORT-NOTES.tsv`, `CAPTURE.txt` and `DEVELOPMENT-ZIP.txt` record provenance and scope. Keep the capture and reports in restricted local storage. Use the serving source to trace auth routes, theme and native P2P, and compare the paired financial preimages with the review base `90a0c61`. Effective runtime, activation and denial, proof access, checkout/accounting, and the guest-root redirect require their own evidence on the approved baseline.

### Targeted authentication follow-up

Use the existing `collect` mode after private File Manager review of the withheld paths. It reads only the exact reviewed paths and the files required to establish the serving mapping. Use the prior capture for existing evidence and keep the follow-up in its own private staging directory.

```bash
umask 077
OPS_AUTH_STAGE=$(mktemp -d "$HOME/workspace/backups/daxiapro-ops-01-auth.XXXXXXXX")
read -r -p 'Confirmed effective theme directory: ' OPS_THEME
python3 docs/operations/ops-01-source.py template --scope auth --theme "$OPS_THEME" \
  > "$OPS_AUTH_STAGE/REVIEW-PLAN.tsv"
```

The printed plan starts with every path pending. Mark a file `reviewed` after confirming its source is in scope and safe to export. In the `public/` layout, review both rewrite files and `public/index.php`. Record actual absence separately from access failures. Add exact paths for directly referenced auth source discovered during private review. Configuration and metadata containing sensitive values stay withheld. Credentials go directly into the existing terminal prompts.

```bash
read -r -p 'Verified absolute Laravel base: ' OPS_LARAVEL_BASE
read -r -p 'Release ID, if known: ' OPS_RELEASE
python3 docs/operations/ops-01-source.py collect "$OPS_AUTH_STAGE/REVIEW-PLAN.tsv" \
  --staging "$OPS_AUTH_STAGE" --laravel-base "$OPS_LARAVEL_BASE" \
  --release "${OPS_RELEASE:-unknown}"
read -r -p 'Completed auth follow-up directory: ' OPS_AUTH_CAPTURE
python3 docs/operations/ops-01-source.py verify "$OPS_AUTH_CAPTURE"
```

- Record the effective `site.template` value, release identity and how the host determined the value for the serving web worker. A repository default, static asset prefix or source config file alone leaves the effective theme open. Keep raw environment and cached configuration files private.
- For dependency metadata, record the serving PHP/FPM version and applicable extension presence, direct runtime requirements, and the installed production package names, versions and non-sensitive source references. Keep URLs, credentials and other configuration values private. If `composer.lock` is unavailable, use the installed inventory for the as-served comparison and record the lockfile status separately.
- For `users.username`, record the type and length, nullability, uniqueness and collation, plus a counts-only indication of existing accounts without usernames or affected by the proposed username rules. Verify current email verification and OTP policy, and determine how existing users without usernames retain access before switching the serving form. Omit account rows and identifiers.
- Tie the new capture to the applicable serving release before combining it with earlier preimages. Compare overlapping front controller, rewrite, bootstrap and route hashes. Review any changed overlap before applying a patch. Keep the auth patch limited to the verified member controllers and active theme views, plus the root route and its middleware. Assembly and tests use isolated dummy accounts and capture no production records.

## Download from the serving release

1. In **cPanel → File Manager → Settings**, select the DaxiaPro document root, `/home/daxm6284/public_html`, and enable **Show Hidden Files**. Use **View** to follow the serving rewrite rules to the front controller, then locate the Laravel base path it loads. Record both paths and the export date, time zone and release/build ID if shown. If the front controller points outside the document root, follow only its confirmed application path. [cPanel File Manager](https://docs.cpanel.net/cpanel/files/file-manager/)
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

The cPanel export provides the same serving-source input as the interactive production FTPS procedure. Record the provider-confirmed origin and the development candidate's provenance when interpreting the results. [OPS-01 serving-source checkpoint](../audit/production-baseline-ops-01a.md#2026-12-07-serving-source-comparison-from-9e418b3)
