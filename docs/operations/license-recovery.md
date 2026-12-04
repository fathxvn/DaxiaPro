# Production license recovery

The patch corrects the admin activation screen and credential persistence. Production purchase ownership, the vendor binding and the handler of the incident homepage require independent confirmation. Leave the existing encryption key and install marker in place.

## Release preparation

Run this block in the incident worktree on Linux with Bash, Git, tar with gzip support, and the coreutils commands `mktemp` and `sha256sum`. It pins the reviewed runtime commit and its pre-patch baseline so later runbook edits cannot change either. The baseline manifest normalizes CRLF. The release manifest checks the exact replacement bytes. Keep the package in private storage and verify its digest through a separate trusted channel.

```bash
set -euo pipefail
umask 077
rev=90a5c628a3cb4382b868bdce5f73e5c85043fed3
baseline=000593e06884994b8244c2258ac8ee6de49a2e5d
cr=$(printf '\r')
stage=$(mktemp -d)
controller=app/Http/Controllers/Admin/Settings/ActivationController.php
view=resources/views/templates/bento/blades/admin/settings/activation.blade.php
service=app/Services/ActivationSettings.php
git archive "$rev" "$controller" "$view" "$service" | tar -xf - -C "$stage"
for f in "$controller" "$view"; do
    hash=$(git show "$baseline:$f" | sed "s/${cr}$//" | sha256sum)
    printf '%s  %s\n' "${hash%% *}" "$f"
done > "$stage/before.sha256"
(cd "$stage" && sha256sum "$controller" "$view" "$service" > after.sha256)
tar -C "$stage" -czf "$stage/license-fix.tgz" before.sha256 after.sha256 "$controller" "$view" "$service"
sha256sum "$stage/license-fix.tgz"
```

## Attribution and release approval

1. Have the hosting provider trace the archived homepage request. Use its timestamp and the owner's redacted browser capture from the private incident record. Establish the effective response handler, rewrites, PHP worker pool, prepend and append files, OPcache behavior, and Laravel base and cache paths. Check the install marker as the serving PHP worker. The archived front controller checks for its existence.
2. Have the owner use the vendor's private support channel tied to the original purchase. Request confirmation of entitlement, any binding reset, the matching official release, and the license API response contract. Use the private case for incident identifiers and the approved secret channel for credentials. Redact license keys from request URLs, headers, screenshots, and logs before sharing evidence. The patch expects HTTP 200 or 201 with a data object bound to the requested hostname. A different contract needs review and a fixture update.
3. Obtain explicit production approval and confirm the admin defect on a matching baseline. Keep the installer blocked, including rewrite aliases, and preserve admin authentication. Have the host pause traffic and configuration writers during the file switch. Confirm the host can restrict the activation endpoints during rollback. Route a hosting-layer issue to the hosting provider.

## Backup and file switch

Run as the application owner in one Bash session on the Linux host. Supply the verified absolute Laravel root, absolute private package path, approved SHA-256 digest, and an existing absolute private backup directory (`RECOVERY_PARENT`). The package and backup directory must be outside all served paths and aliases. Confirm the CLI uses the same PHP build, environment file and overrides as the serving workers. If Laravel uses a custom config-cache path, set `APP_CONFIG_CACHE` in the shell to the verified absolute path it actually uses. These commands assume the environment file is the app-root `.env` and the web worker runs as its owner. Resolve any discrepancy before the switch.

```bash
set -euo pipefail
umask 077
: "${APPROOT:?verified absolute Laravel base}" "${PACKAGE:?absolute private package path}"
: "${DIGEST:?approved SHA-256}" "${RECOVERY_PARENT:?absolute private backup directory}"
for path in "$APPROOT" "$PACKAGE" "$RECOVERY_PARENT"; do
    case "$path" in /*) ;; *) exit 1 ;; esac
done
test -d "$RECOVERY_PARENT"
test -f "$PACKAGE"
cd "$APPROOT"
test -f artisan
test -f public/index.php
test -f .env
controller=app/Http/Controllers/Admin/Settings/ActivationController.php
view=resources/views/templates/bento/blades/admin/settings/activation.blade.php
service=app/Services/ActivationSettings.php
cfg=${APP_CONFIG_CACHE:-"$APPROOT/bootstrap/cache/config.php"}
case "$cfg" in /*) ;; *) exit 1 ;; esac
for f in .env "$controller" "$view" "$service" "$cfg"; do
    test ! -L "$f"
done
test ! -e "$service"
if test -e "$cfg"; then test -f "$cfg"; fi
archive_digest=$(sha256sum < "$PACKAGE")
test "${archive_digest%% *}" = "$DIGEST"
snap=$(mktemp -d "$RECOVERY_PARENT/dxp-license-recovery.XXXXXXXX")
printf '%s\n' "$snap"  # retain this private path for rollback
mkdir "$snap/stage"
tar -xzf "$PACKAGE" -C "$snap/stage"
cr=$(printf '\r')
for f in "$controller" "$view"; do
    hash=$(sed "s/${cr}$//" "$f" | sha256sum)
    printf '%s  %s\n' "${hash%% *}" "$f"
done | cmp - "$snap/stage/before.sha256"
sha256sum "$controller" "$view" > "$snap/live-before.sha256"
tar -cpf "$snap/originals.tar" .env "$controller" "$view"
(cd "$snap" && sha256sum originals.tar > originals.sha256 && sha256sum -c originals.sha256)
if test -f "$cfg"; then cp -p "$cfg" "$snap/config.before"; fi
(cd "$snap/stage" && sha256sum -c after.sha256)
php -l "$snap/stage/$controller"
php -l "$snap/stage/$service"
for f in "$service" "$controller" "$view"; do
    tmp=$(mktemp "$(dirname "$f")/.dxp-change.XXXXXXXX")
    install -m 0644 "$snap/stage/$f" "$tmp"
    mv -f "$tmp" "$f"
done
sha256sum -c "$snap/stage/after.sha256"
php artisan view:clear
```

Have the hosting provider reload the serving PHP workers if OPcache requires it. Preserve the original cache mode during the code switch. Resume controlled admin access first.

## Verify and recover

With authorized vendor access, open the authenticated Activation Settings screen. An unreadable stored key must show a recovery prompt. A vendor denial or transport failure must leave the installation unverified. Production verification uses the owner's genuine entitlement. The negative cases have already been exercised locally with fakes.

After the vendor clears the binding, submit the original purchase key once on the verified HTTPS hostname. If the form reports a local save failure, check the active environment path, permissions and ownership. Reconcile activation with the vendor before retrying. For a successfully saved change on a previously cached deployment, run `php artisan config:cache` as the application owner with FPM-equivalent settings, then reload the serving workers if needed. Reopen the screen in a fresh request. Verify the bound hostname, the homepage, absence of the incident message, and the expected installer routing using the operator's normal browser. Retain redacted results. A successful admin lookup alone does not close the homepage incident.

## Rollback

Have the hosting provider quiesce traffic and writers and block the activation and installer endpoints before restoring the snapshot. Keep those restrictions in effect after rollback because the prior controller could report false verification. The backup contains credentials. Keep it private. If other environment edits occurred after the backup, reconcile those changes with their owner before restoring `.env`.

```bash
# Same account, verified APPROOT, snap, cfg and service from the file switch.
set -euo pipefail
umask 077
cd "$APPROOT"
test ! -L "$cfg"
(cd "$snap" && sha256sum -c originals.sha256)
tar -xpf "$snap/originals.tar"
# The preflight required the service to be absent.
rm -f -- "$service"
if test -f "$snap/config.before"; then
    tmp=$(mktemp "$(dirname "$cfg")/.dxp-cache.XXXXXXXX")
    cp -p "$snap/config.before" "$tmp"
    mv -f "$tmp" "$cfg"
else
    rm -f -- "$cfg"
fi
php artisan view:clear
sha256sum -c "$snap/live-before.sha256"
tar -df "$snap/originals.tar"
```

Have the hosting provider refresh the same serving workers and verify the homepage and route restrictions. Reconcile any vendor-side activation or transfer through the same private case.
