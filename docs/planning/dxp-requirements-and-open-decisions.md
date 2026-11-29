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