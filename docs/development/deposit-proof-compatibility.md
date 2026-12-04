# Deposit proof storage compatibility

New proofs use the local private disk under `storage/app/private/deposit-proofs`. Member downloads use the same authentication, OTP, status and KYC middleware as deposit details and require ownership. Admin downloads use the existing deposit administration guard and OTP middleware. Both return private, non-cacheable JPEG or PNG responses.

Existing `deposits/<filename>` references remain readable through these routes and keep their original files. Before shipping, the hosting owner must block static access to the legacy proof directory at the web server or CDN, including aliases of `/storage/deposits/`. Purge cached proof URLs where applicable and verify an anonymous request to a known dummy proof URL is blocked while authorized application retrieval succeeds. Laravel middleware cannot intercept files served directly by a web server. Preserve backups and choose any later physical relocation separately. Confirm nonstandard names, non-JPEG/PNG files and files above 5 MiB against the hosting inventory because the new endpoints reject them.

## Local Apache rehearsal

With the existing public `.htaccess`, a loopback-only Apache 2.4 fixture served a dummy proof through both a `public/storage` symlink and an Apache `Alias`. Denying the backing directory alone blocked the alias while the symlinked URL still returned HTTP 200. The rehearsal denied both filesystem paths in the temporary virtual host.

```apache
<Directory "/path/to/app/storage/app/public/deposits">
    Require all denied
</Directory>
<Directory "/path/to/app/public/storage/deposits">
    Require all denied
</Directory>
```

With both rules, anonymous GET and HEAD returned HTTP 403 for both URLs. An unrelated public file still returned HTTP 200, and the stored proof was unchanged. The existing Laravel proof-access test passed against isolated SQLite with dummy files and networking disabled (1 test, 34 assertions).

On the authorized hosting baseline, identify the actual symlinks, aliases, and CDN paths. Verify both methods against each served URL and confirm that authorized member and admin downloads still work. The Deposit and Accounting review packages are applied together for this check. The local rehearsal leaves hosting sign-off open.
