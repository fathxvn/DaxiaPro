# F2 deposit security and reliability

Branch `feat/deposit-dxp-development`. Scope starts at `90a0c61`. Local checkpoints are `5f55842` for decimal precision, `1ff8db8` for proof access and `9ad7869` for checkout validation.

| Stage | Verified evidence |
| --- | --- |
| F2-A | Reproduced the isolated owner detail HTTP 500. The settings singleton had loaded before the fixture wrote its setting. The deposit model also lacked a runtime fallback for an invalid or missing scale. The fixture clears the memoized settings and asserts a non-default precision. The model and receipt use the existing range of 0–8 and a two-decimal fallback. Standalone and reverse-order tests passed. |
| F2-B | Guests and other members cannot access a member's deposit detail, pay, receipt or proof. Owners retain access, and the existing admin guard authorizes proof access. New proofs are private. Guarded reads reject unsafe paths, unexpected image content and files above 5 MiB. The legacy file stays in place. [Hosting compatibility](../development/deposit-proof-compatibility.md) |
| F2-C | Checkout rejects invalid method, currency, session, quote, expiry and resumed state. Manual submissions use the validated quote expiry and a private proof. Mocked gateway responses validate order, pay currency, exact amount and expiration. Rejected fixture requests left deposits, history and balances intact. Mixed-width amounts sort numerically on SQLite and MySQL. |
| F2-D | SQLite fault injection reproduced a completed and credited deposit with no transaction record. Deterministic interleaving reproduced a double credit for admin approvals and for duplicate delivery of one dummy gateway event. Sequential callback retries after completion were ignored. An expiry update could overwrite a competing completion. Legacy history deletion removed records without reversing the balance. |

Focused SQLite passed 17 tests and 237 assertions. Default and shuffled SQLite each passed 25 tests and 263 assertions with four existing PHPUnit metadata deprecations. MySQL smoke passed 11 tests and 243 assertions. Runtime checks confirmed the feature volume, internal network, offline HTTP guard, array mail, null queue, disabled DXP flag and empty deposit and transaction tables after testing.

## F3 accounting design and owner decisions

Use one completion service for admin approval and gateway callbacks. Authenticate and reconcile provider events against the stored order, provider payment ID, currency and amount before entering the write transaction. Keep external calls outside locks. In a MySQL transaction lock the deposit and affected account, enforce the allowed transition, and persist a unique deposit-linked posting, balance and status atomically. Make expiry use the same locked or conditional transition. Retain records and use explicit reversals with operator attribution. Move notifications after commit and keep delivery independently retryable. Before adding uniqueness or restrictive foreign keys, inspect existing duplicate references, balances, orphaned records and historical statuses against an authorized baseline.

The owner needs to decide which admin roles can complete, reverse and view proofs, how to handle late, partial and disputed payments, what precision and rounding apply per currency, and what audit and proof retention rules apply. Owner confirmation is also needed for the mechanism that denies legacy static proof URLs and for the provider's actual response contract. The public path may still serve legacy files until the web server or CDN rule is in place. In-flight sessions created before F2 must restart checkout. Quotes and older deposits with expired or invalid instructions remain readable in history. Gateway response drift may reject a payment after the provider has allocated it, so review reconciliation for untracked provider orders before enabling a live rollout.

F2 is ready for F3 development with dummy data. Release readiness requires F3 accounting fixes, approval of the policy decisions, legacy proof URL protection, and compatibility testing against a fresh owner-authorized baseline.

## Selective runtime manifest

Compare these exact paths and their integration hunks against the post-reactivation checkout. The shared route files and the admin settings controller contain unrelated routes or credential-management logic. Review the deposit hunks individually.

```text
app/Http/Controllers/Admin/DepositController.php
app/Http/Controllers/Admin/Settings/DepositController.php
app/Http/Controllers/User/DepositController.php
app/Http/Controllers/User/Payments/NowpaymentController.php
app/Models/Deposit.php
app/Support/DepositCheckout.php
app/Support/DepositProof.php
resources/views/templates/bento/blades/admin/deposits/view.blade.php
resources/views/templates/bento/blades/pdf/receipt.blade.php
resources/views/templates/bento/blades/user/deposits/general.blade.php
resources/views/templates/bento/blades/user/deposits/payments/nowpayments.blade.php
resources/views/templates/bento/blades/user/deposits/view.blade.php
routes/admin.php
routes/user.php
```

Existing runtime dependencies to confirm are the deposit and payment method schemas and relationships, the `web` and `admin` authentication and OTP middleware, the configured private and legacy filesystem disks, Laravel validation and response handling, Brick Math, Dompdf, the Bento layouts and assets, the existing settings and currency conversion helpers, the NOWPayments service and the existing webhook route. The conversion helper still depends on the vendor for nonmatching currencies. Compare its contract during authorized compatibility testing. No new dependency or database migration was added. Release packaging uses an explicit file allowlist and excludes tests, developer tooling, local config and environment files, keys, dumps, installation markers, caches and stored proofs.
