# F7 client review manifest

Local archive directory `/home/fathan/workspace/client-work/DaxiaPro-client-review/F7-702e424`. Reviewed source `702e424d58a764c93fd29c1fbe803f6fa49cb682`. License incident `90a5c628a3cb4382b868bdce5f73e5c85043fed3` and CI/CD `c3fb765b51906a554a0059e9111898eb8e120a78` remain separate. The existing license package is outside this set.

| Archive | Review scope | Changed runtime paths | Archive SHA256 |
| --- | --- | ---: | --- |
| `01-authentication-review.zip` | Authentication evidence | 0 | `8b795b4ba30b447e389012c0fa8a2fd40e6687a0f4a9e363a9d19b2b58f9ce15` |
| `02-deposit-security-review.zip` | Deposit candidate, paired with Accounting | 8 | `11250da4b5906b33d743beded7f8e0693d810a700076e4693d185f8269a8f592` |
| `03-accounting-safeguards-review.zip` | Accounting candidate, paired with Deposit | 13 | `aa8fa12ce5791ff5e850ea638698836733c0638208f98c6372210b381185d316` |
| `04-dxp-dummy-review.zip` | Dummy DXP only | 16 | `c0f1548b4df2776a417304edbd9836f633bcd194f7b33167977c2da0242ba2c6` |

Each archive contains `MANIFEST.md` and a member `SHA256SUMS`. The three source bundles also contain `changes.review.patch`. Per-package manifests identify exact paths and final blob SHA256 values, dependencies, baseline commits, compatibility requirements and blockers. Authentication is evidence only, since Git records no scoped auth runtime changes.

Deposit and Accounting are one review candidate split into disjoint final-state patches against `90a0c615faad0b069332619469c1aca1d8d6068a`. Both are needed for the tested active runtime. The historical F2 and F3-A overlaps are:

- `app/Http/Controllers/Admin/DepositController.php`
- `app/Http/Controllers/Admin/Settings/DepositController.php`
- `app/Http/Controllers/User/DepositController.php`
- `app/Http/Controllers/User/Payments/NowpaymentController.php`
- `app/Support/DepositCheckout.php`
- `app/Support/DepositProof.php`
- `resources/views/templates/bento/blades/admin/deposits/view.blade.php`
- `resources/views/templates/bento/blades/user/deposits/view.blade.php`
- `routes/admin.php`
- `routes/user.php`

They share Deposit models and storage, checkout/proof helpers, existing auth guards and manual evidence. DXP shares existing auth and the development runtime. The DXP patch is for the isolated non-monetary demo and has no financial package dependency. The dormant provider view, shared bootstrap/provider configuration, license fix, workflow and deployment files are excluded.

## Verification

Compared both financial patches together with the 21 active paths at the reviewed source and the DXP patch with its 16 source paths using temporary Git indexes. Every staged blob matched. Verified exact ZIP membership, archive integrity and member SHA256. The outer `SHA256SUMS` covers all archives and this manifest. F6 passed both SQLite runs (25 tests, 312 assertions each; four existing deprecations) and MySQL smoke (15 tests, 402 assertions). DXP default stays off.

## Release blockers

Owner-authorized post-reactivation baseline and browser compatibility review are still required. Confirm legacy proof URL blocking, reconcile old deposit/provider records and existing balance writers, and approve policies for approvals, reversals, operators and retention before considering release. Approve recipient ID/visibility, precision and transfer policy separately for any future DXP work. These are review artifacts, with no production deployment package.
