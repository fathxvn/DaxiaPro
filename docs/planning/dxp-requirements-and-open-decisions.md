# Rekonsiliasi kebutuhan dan keputusan DXP

## Kebutuhan yang sudah dikonfirmasi dalam brief proyek

- Phase 1 meminta pemulihan lingkungan lokal, bukti baseline dan peninjauan arsitektur sebelum implementasi fitur finansial. DXP direncanakan sebagai prototipe lokal dengan dummy data dan pemisahan penuh dari alur uang nyata.
- Brief Phase 2 mengonfirmasi demonstrasi poin non-moneter, feature flag nonaktif secara default, saldo dan riwayat milik pengguna, serta panel operator dummy dengan izin eksplisit dan jejak audit. Username login yang sudah berfungsi dipertahankan. Kontrak kewajiban email dan MFA menunggu keputusan pemilik.
- Transfer, referensi USD, settlement, pembayaran, pencairan, referral, investasi, trading, dan integrasi akun member sungguhan berada di luar demonstrasi yang disetujui.

## Ringkasan sistem pemilik

Dokumen ringkasan pemilik yang disebut dalam brief Phase 2 belum tersedia dalam percakapan atau checkout. Tidak ada persyaratan baru yang dapat diatribusikan ke dokumen tersebut. Ketika sumber diterima, catat versi/tanggal serta keputusan eksplisit untuk setiap poin, lalu cocokkan dengan brief Phase 2 dan batas demo. Istilah transfer, referensi USD dan settlement yang disebut dalam batasan Phase 2 dicatat sebagai cakupan yang dikecualikan. Brief Phase 2 belum menyetujui kemampuan tersebut untuk produksi.

## Implementasi demonstrasi lokal

| Bagian | Perilaku yang diimplementasikan |
| --- | --- |
| Akses user | `/user/dxp` menampilkan saldo dan riwayat akun dummy yang terdaftar. Pemilik ditentukan dari guard web dan OTP. ID akun dari URL/query tidak digunakan untuk memilih riwayat. |
| Akses operator | `/admin/dxp` menampilkan operator panel dan audit. Guard admin, OTP, status aktif, identitas dummy dan registrasi operator diperlukan. Panel menolak sesi impersonasi. |
| Penyimpanan | Tiga tabel lokal `dxp_demo_accounts`, `dxp_demo_operators` dan `dxp_demo_entries`. Catatan menyimpan delta, saldo setelah perubahan, operator, alasan, waktu UTC dan kunci permintaan. Histori tidak menyediakan operasi edit/hapus. |
| Konsistensi | Transaksi InnoDB mengunci operator kemudian akun, memeriksa batas saldo, menyimpan entri dan memperbarui saldo secara atomik. Kunci unik per operator mencegah efek ganda. Payload identik mengembalikan hasil yang sama; payload berbeda dengan kunci sama menerima konflik. |
| Isolasi | `DXP_POINTS_DEMO=false` adalah default. Aktivasi dibatasi lingkungan `local`/`testing`, mode offline aktif, dan DB MySQL Compose DaxiaPro. Demo tidak menulis saldo atau histori finansial. Tidak ada panggilan gateway, scheduler, worker, math kurs atau settlement. |

## Asumsi demonstrasi dan keputusan terbuka

| Topik | Asumsi demonstrasi | Keputusan yang dibutuhkan |
| --- | --- | --- |
| Unit dan cap | Bilangan bulat, saldo awal 0, rentang saldo 0–10.000 DXP, maksimal 10.000 DXP per aksi. | Makna unit, skala, batas nilai dan kebijakan saldo merupakan keputusan produk yang belum disetujui untuk produksi. |
| Izin dan audit | Daftar operator lokal eksplisit, akun dengan domain dummy, OTP, akses audit via panel operator. Dua kode alasan tetap. | Matriks peran, pemilik pemberi izin, persetujuan kedua, cakupan audit dan kebijakan akses. |
| Koreksi dan retensi | Koreksi demo adalah debit/credit baru dengan kode alasan; entri sumber tidak diubah. FK melarang penghapusan berantai saat identity masih terkait. | Retensi, anonimisasi, mekanisme referensi reversal, hak audit dan proses penghapusan akun. |
| Registrasi | Login username dipertahankan. Rangkaian verifikasi demo memakai email dummy dan OTP. | Putuskan apakah email wajib, mekanisme MFA untuk akun tanpa email dan migrasi skema yang diperlukan. |
| Review browser | Kernel membuktikan alur dan batas akses. Aplikasi browser memerlukan installer resmi, aset JavaScript autentikasi lokal dan transport OTP lokal. | Pemilik/vendornya perlu mengesahkan jalur pengaktifan pada domain pengembangan. |

## Fitur finansial yang perlu verifikasi tambahan

- Pengikatan nilai ke USD, transfer antarmember, penukaran dan penyelesaian finansial memerlukan persetujuan cakupan, penilaian kepatuhan, bukti pendanaan atau likuiditas, aturan rekonsiliasi dan kontrol penyalahgunaan sebelum dirancang untuk produksi.
- Imbal hasil investasi, pencairan, deposit dan gateway memerlukan definisi hak pengguna, dasar pendanaan, pengendalian risiko, persetujuan otorisasi, validasi provider dan audit keamanan terpisah. Sebelum klaim performa digunakan, pemilik harus menyetujui sumber, asumsi dan cara penyajian. Proyeksi hanya menggambarkan skenario; proyeksi tidak menjanjikan imbal hasil atau membentuk saldo yang bisa ditarik.
- Catatan Credit/Debit finansial, idempotensi gateway, presisi nominal dan pemisahan izin operator legacy masih membutuhkan review dan remediasi terpisah. [Audit arsitektur](../audit/financial-architecture-review.md)

Implementasi dan hasil pengujian Phase 2 tercatat di [laporan verifikasi](../audit/phase-2-implementation-and-verification.md).

## Rekonsiliasi kebutuhan client — 29 November 2026

### Kebutuhan P2P yang disampaikan client

- Nama resmi: DXP (Daxia Point).
- Transfer DXP antarmember.
- Identifikasi penerima menggunakan User ID.
- Tidak ada minimum transfer yang ditentukan client.
- Riwayat transaksi tersedia bagi member dan admin.
- Admin dapat melakukan Credit/Debit DXP.
- Deposit dan DXP menjadi prioritas review awal.

### Hasil pemeriksaan sistem existing

- Primary key `users.id` menggunakan bigint unsigned auto increment.
- Username memiliki unique constraint.
- Belum tersedia kolom Public Member ID atau UUID pada tabel users.
- Halaman profil member sudah tersedia.
- Implementasi DXP saat ini terbatas pada demonstrasi poin non-moneter dengan akun dummy.

### Usulan teknis

- Mempertahankan primary key internal.
- Mempertimbangkan Public Member ID sebagai identitas publik yang terpisah.
- Menampilkan identitas publik pada halaman profil member.
- Mempertahankan histori perubahan poin untuk kebutuhan audit.

### Keputusan terbuka

- Format Public Member ID.
- Presisi nominal dan satuan terkecil DXP.
- Batas saldo dan kebijakan transfer.
- Mekanisme konfirmasi identitas penerima.
- Kebijakan koreksi dan penyelesaian sengketa.
- Verifikasi kepatuhan, pendanaan, serta kelayakan finansial.

Seluruh kebutuhan baru dicatat sebagai requirement client dan belum merupakan persetujuan aktivasi transaksi finansial. Demonstrasi Phase 2 tetap terisolasi dari saldo member dan pembayaran sungguhan.

## Rancangan integrasi Deposit–DXP

### Kondisi sistem existing

- Deposit menggunakan mekanisme persetujuan admin.
- Deposit yang berstatus completed menambah saldo finansial pengguna.
- Histori transaksi dicatat melalui fungsi `recordTransaction()`.
- Ledger DXP demonstrasi masih terpisah dari sistem deposit.
- Belum tersedia integrasi Deposit–DXP.

### Kebutuhan bisnis dari client

- Deposit menggunakan USDT.
- DXP memiliki referensi nilai terhadap USD.
- Client mengusulkan pembagian 80% USDT dan 20% DXP pada alur investasi.
- Hubungan antara deposit, pembelian paket investasi, dan penerbitan DXP perlu dikonfirmasi agar tidak terjadi kesalahan interpretasi.

### Release blocker

- Persetujuan deposit existing belum menggunakan transaksi database atomik pada controller yang diperiksa.
- Perlindungan concurrent approval belum memadai.
- Penghapusan histori deposit masih tersedia.
- Presisi nominal finansial membutuhkan evaluasi.
- Mekanisme rekonsiliasi pembayaran dan histori belum terverifikasi.
- Kepatuhan, pendanaan, dan kelayakan skema finansial belum terverifikasi.

### Batas implementasi

Pada tahap review awal, ledger DXP tetap menggunakan akun dummy dan poin non-moneter. Tidak ada perubahan saldo finansial member, penerbitan DXP bernilai uang, ataupun integrasi pembayaran sungguhan.

Implementasi finansial membutuhkan keputusan bisnis, verifikasi kelayakan, serta pengujian tambahan sebelum aktivasi.

## DXP-05 admin USD adjustment decision brief

The standalone member-wallet credit and debit route remains held. The existing fixture verified HTTP 401 for guests and members, 403 for an admin without OTP, and 409 for an OTP-verified admin, including malformed and repeated submissions. The requests left balances, postings and history unchanged. Authorized history remained readable. The historical writer committed the wallet balance before inserting transaction history. The paired manual deposit approval establishes an atomic posting pattern for deposits. Standalone adjustments still require their own policy and reconciliation design. [Hold regression](../../tests/Feature/DepositConsistencyTest.php) · [Accounting evidence](../audit/deposit-f3-a.md)

| Decision | Owner sign-off needed |
| --- | --- |
| Authorization | Name the roles that can submit, approve, reverse and review. Define member scope, active status, OTP and impersonation rules, and who grants or revokes access. |
| Reasons and limits | Approve allowed credit and debit reasons, supporting evidence, minimum and maximum amounts, cumulative limits and time windows, and permitted balance outcomes. Specify how blocked or insufficient-balance requests should be handled. |
| Approval | Decide which actions or thresholds require a second approver, whether self-approval is barred, and how pending, rejected, expired and cancelled requests are recorded. Confirm when a decision may post. |
| Precision | Confirm USD storage scale, accepted input precision, rounding or rejection rules, and handling of historical values. Confirm how USD is identified when the wallet displays a configured currency. |
| Reversals | Specify who may authorize an offsetting posting linked to the original, when partial or repeated reversals are allowed, and how disputes or insufficient funds are handled. Preserve original postings. |
| Audit history | Approve immutable fields such as actor, approver, target, reason, evidence reference, amount, prior and resulting balance, timestamp and request ID. Set visibility, retention and legal holds. |
| Reconciliation | Assign an owner and cadence, identify all writers to the wallet, and decide how to investigate missing, duplicate or ambiguous history. Use diagnostic results as review evidence. Approve any corrective postings separately. |

After sign-off, the proposed acceptance work is to verify one immutable posting and the corresponding balance change in one transaction, using a stable request identity. Synthetic tests should cover replay, competing requests, rollback on posting failure, unauthorized access and preservation of original entries during reversals. Compatibility with the applied schema and other wallet writers requires an authorized baseline. The current hold stays in place.

## DXP-09 admin ROI configuration

**Requirement Clarification.** The client requests a manually configurable ROI of approximately 1%, with lower or higher percentages possible. Treat 1% as an example pending confirmation of the period, basis and intended use.

- Confirm what the percentage represents, the eligible product and members, the principal or other calculation basis, and whether the figure expresses an estimate or an amount payable. Define the period, simple or compounded treatment, precision, rounding, and any proration or exclusions.
- Confirm change limits and effective dates, the time zone and treatment of existing positions, and how to correct or roll back a configuration change. Decide whether prior terms are grandfathered and how versions are retained.
- Define who may propose, approve and publish a rate, whether independent approval is required, and what immutable change history is visible to administrators.
- Approve the member-facing disclosure, including rate period and basis, effective date, change notices, applicable terms, and any risks or conditions. Have qualified legal and compliance reviewers confirm the product classification, relevant jurisdictions, permitted claims and required disclosures. Obtain owner sign-off on funding and operational feasibility before any posting design.
- Review how this requirement would relate to the existing investment plans, position terms and scheduler only after the intended scope is confirmed. Financial return calculation and activation stay outside this item while requirements are unresolved. [Existing investment flow evidence](../audit/financial-architecture-review.md)

## Consolidated owner decision gate

Local synthetic implementations and defensive checks are complete where stated in Project 5. The following owner decisions are the remaining gates; no financial behavior or activation is authorized by this brief.

| Project items | Decisions or evidence required before further work |
| --- | --- |
| DXP-01 / DXP-02 | Confirm whether email is required, MFA and recovery for accounts without email, and the hosted browser/compatibility baseline. |
| DXP-03 | Approve USDT network and provider contract, callback authentication/replay/retry behavior, and late/partial/disputed/refunded-payment reconciliation. Provide the authorized host evidence for proof denial and paired Deposit/Accounting acceptance. |
| DXP-04 | Approve DXP units and limits, USD display semantics and any valuation/rounding relationship, and reconciliation with existing balance writers. |
| DXP-05 / DXP-06 / DXP-07 | Approve role separation and authorization, reasons/evidence, limits and precision, second approval, reversal rules, immutable audit visibility/retention, and operator/member scope. USD adjustments remain held. DXP-06 synthetic validation-error browser focus and DXP-07 history keyboard access are verified locally. |
| DXP-08 | Supply version-matched native P2P source; decide public recipient identity and enumeration protections, transfer precision/limits, confirmation, reversal/dispute policy, and required compliance/product approval. |
| DXP-09 | Define what ROI means, its calculation basis and period, estimate versus payable status, effective dates and treatment of existing positions, authorization/history, member disclosures, legal/compliance requirements, and funding feasibility. |

Until the relevant decisions and evidence are supplied, stop feature implementation at the existing non-monetary, synthetic boundary. Keep DXP disabled by default; do not activate gateways, settlement, financial adjustments, transfers, or return calculations.
