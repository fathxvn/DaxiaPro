# F3-A accounting integrity

Implementation checkpoint `e1ff913` on `feat/deposit-dxp-development`, based on F2 at `5e30d22`. All verification used local dummy data.

## Behavior and evidence

- Existing manual approval requires an active admin, the configured OTP middleware, a non-impersonated session and a fresh pending deposit. Evidence must include a readable image proof, the captured base currency and method fingerprint, and consistent amounts and references. Approval locks the deposit and member, adds the raw principal with exact decimal arithmetic, then commits the balance, posting and status together. A stable posting reference links the transaction to the deposit. Notification delivery runs after commit and is best effort.
- A failed transaction write left balance, status and history unchanged. A retry then posted exactly once. Two MySQL workers with different admins produced one approval and one conflict. A separate worker rejected a deposit whose expiry changed while it waited for the row lock. The expiry command conditionally updates only an unchanged pending row, so it cannot overwrite a saved completion.
- Automatic checkout, payment instructions and callbacks are held pending reconciliation. Repeated callback deliveries send no outbound requests and write neither account data nor callback payloads. The existing standalone admin cash adjustment also returns a conflict pending an approved accounting workflow.
- Deposit and transaction deletion endpoints return a conflict. Member deletion and payment-method deletion lock the parent before checking for deposit or transaction history, so those application paths cannot cascade-delete retained records. Existing read routes and exports remain available. Direct database operations still have the existing foreign keys and permissions.
- SQLite focused passed 17 tests and 286 assertions. Default and shuffled SQLite each passed 25 tests and 312 assertions with four existing PHPUnit metadata deprecations. MySQL smoke passed 12 tests and 261 assertions, including the two-process test. The feature database had no remaining deposit or posting fixtures. The internal network, blocked outbound HTTP, array mail, null queue and disabled DXP option were verified.

## Read-only reconciliation fixtures

`DepositReconciliation::report()` emits a classification keyed by completed deposit ID in the in-memory SQLite test environment. It uses the same `deposit:<id>` reference as manual approval. Multiple postings with that reference are duplicated. A documented deposit with zero linked postings is missing. A single completed credit matches when its owner, principal, converted amount, rate and currencies agree with the deposit and its snapshot. Incomplete manual-deposit evidence or a conflicting posting is insufficiently documented. The report compares recorded fields and leaves proof validity, provider settlement and any corrective action to separate review.

The targeted checkout and accounting suites passed 13 tests with 184 assertions. The reconciliation test checked that the report issued only `SELECT` queries and preserved the complete user, deposit and transaction fixture snapshots. There is no HTTP or scheduled entry point.

## Owner decisions and release blockers

- Decide who may approve, reconcile or reverse an entry, including whether to require a second approver and how to record operator attribution. Decide retention and legal holds for original deposits, postings and proofs. A future reversal should link an offsetting entry to the original and preserve both.
- Decide how to reconcile legacy pending records without captured currency or method evidence, existing balance-to-history gaps and duplicate references. Preserve legacy proof files and verify the approved static URL block before rollout. [Proof storage compatibility](../development/deposit-proof-compatibility.md)
- Approve provider reconciliation and retry handling, including late, partial, disputed and refunded payments, before restoring automatic checkout. Existing callback retries receive a temporary-unavailable response. An authorized baseline is needed to compare historic records, constraints and other legacy writers to the same balance before release.
- The posting reference is protected by the deposit transaction and application check. Database-level uniqueness, restrictive history foreign keys and durable notification retry remain follow-up designs requiring a compatibility check. No schema migration was added.

## F3-B readiness

| Area | Minimum remaining work |
| --- | --- |
| Read-only balance | Reuse the dummy member route and enrollment validation. Decide placement and verify that owner-only view access still holds in the target member layout. |
| History | Keep member entries self-scoped. Decouple operator audit history from the live list of eligible adjustment targets so inactive members remain visible to authorized reviewers. |
| Operator authorization | Reuse separate admin guard, OTP, dummy enrollment and impersonation rejection. The owner still needs to choose which roles can view and which can adjust. |
| User ID | Agree on the existing internal ID or a separate public identifier, then define profile visibility and how a lookup confirms identity while limiting account enumeration. |
| Decimal precision | The demo uses whole points. Decide unit, scale, rounding and policy for historical values before changing the ledger. |

The dummy prototype is ready for scoped F3-B work with its default-off flag. Client review and release still require the owner decisions and a fresh authorized compatibility baseline.

## Selective runtime manifest

These are the 21 active runtime paths changed across F2 and F3-A relative to `90a0c61`. Compare only the relevant hunks where routes or controllers are shared. The F2 NOWPayments form at `resources/views/templates/bento/blades/user/deposits/payments/nowpayments.blade.php` is omitted because the held routes no longer render it. Existing dependencies include Laravel, Brick Math, Dompdf, the legacy deposit, transaction and user tables, configured auth and storage, and existing mail and notification helpers. Package no local fixtures, development dependencies, keys, environment files, dumps, markers, caches or stored proofs.

```text
app/Console/Commands/UpdateExpiredDepositDeposit.php
app/Http/Controllers/Admin/DepositController.php
app/Http/Controllers/Admin/Settings/DepositController.php
app/Http/Controllers/Admin/TransactionController.php
app/Http/Controllers/Admin/UserController.php
app/Http/Controllers/User/DepositController.php
app/Http/Controllers/User/Payments/NowpaymentController.php
app/Models/Deposit.php
app/Services/DepositApproval.php
app/Support/DepositCheckout.php
app/Support/DepositProof.php
resources/views/templates/bento/blades/admin/deposits/index.blade.php
resources/views/templates/bento/blades/admin/deposits/view.blade.php
resources/views/templates/bento/blades/admin/transactions.blade.php
resources/views/templates/bento/blades/admin/users/detail.blade.php
resources/views/templates/bento/blades/pdf/receipt.blade.php
resources/views/templates/bento/blades/user/deposits/general.blade.php
resources/views/templates/bento/blades/user/deposits/view.blade.php
routes/admin.php
routes/apis/v1.php
routes/user.php
```
