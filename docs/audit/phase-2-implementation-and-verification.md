# Phase 2 · Implementasi dan verifikasi DaxiaPro

**Kesiapan demonstrasi** · Alur poin siap direview lewat kernel Laravel dan MySQL lokal. Feature flag tetap off pada server. **Kesiapan browser dan produksi** · Browser terhambat installer vendor, sementara produksi berada di luar cakupan pengujian dan belum disetujui.

## Review diff dan dampak

| Perubahan | Dampak yang dapat diamati |
| --- | --- |
| Warisan Phase 1 | `config/menus.php` membuat helper menu lokal ke file. `config/services.php` menghapus helper tanpa pemanggil. Keduanya menghilangkan deklarasi fungsi ulang saat bootstrap. `vite.config.js` mengubah host/TLS untuk server dev; build Vite tetap memakai entry Bento. Compose, contoh env, proxy dan seeder merupakan aset lokal. |
| Scope offline | Middleware allowlist dan pemblokiran HTTP Laravel hanya aktif pada `local`/`testing` dengan flag offline aktif. Compose tetap memaksa offline dan jaringan internal. Cache file lokal dipindah ke direktori sementara container setelah verifikasi menemukan cache impor yang tidak dapat ditulis oleh UID aplikasi. Path cache default di luar Compose tetap sama. DXP juga mewajibkan konfigurasi host, nama DB, user dan port khusus Compose serta koneksi tanpa DSN/socket eksternal. |
| Tampilan outage | Pada runtime yang tidak bisa mendapatkan feed, homepage mempertahankan shell serta tautan autentikasi dengan status tidak tersedia. Kedua dashboard mempertahankan shell dan menahan metrik yang bergantung kurs. Riwayat user tetap bisa dibuka. Jalur dengan feed sehat tetap mengambil data, memfilter kutipan yang tidak lengkap, dan merender snapshot. Grafik acak serta angka pemasaran yang tidak didukung di sekitar snapshot dihapus. Kalkulator legacy melabeli hasil sebagai ilustrasi. |
| Utilitas maintenance | Tiga rute HTTP legacy dihapus untuk semua lingkungan. Halaman admin cron tidak lagi menampilkan perintah HTTP lama. Jika pemilik menemukan otomasi hosting yang merujuk endpoint tersebut, inventarisasi terlebih dahulu dan ganti melalui prosedur maintenance yang diotorisasi. Rilis pada lingkungan lain juga memerlukan route cache dibangun ulang agar penghapusan berlaku. |
| Kepemilikan deposit | Query detail memakai relasi `deposits()` dari user sesi. Referensi milik pengguna lain dan referensi yang tidak ada sama-sama mengembalikan `404`. Alur status, receipt, pembayaran, gateway dan settlement tetap mengikuti jalur legacy. |
| DXP | Rute DXP diperiksa sebelum autentikasi saat feature flag mati. Saat aktif, guard, OTP, status, identitas dummy dan enrollment diperlukan. Tabel dan seeder demo memakai path yang harus dipanggil eksplisit. Migrasi utama tidak menambah tabel DXP pada produksi. |

Ledger mengambil lock pada operator dan akun dalam transaksi MySQL. Audit menyimpan delta, saldo setelah perubahan, operator, waktu UTC, alasan, dan kunci request. Perlombaan debit tidak menembus batas bawah. Replay identik mencatat satu perubahan; kunci yang sama dengan payload lain mendapat konflik. Form menyediakan keadaan kosong, pesan validasi, loading ketika submit, dan halaman akses ditolak. Markup diverifikasi lewat kernel dan JavaScript loading belum dijalankan dalam browser.

## Bukti uji

| Cakupan | Eksekusi aktual |
| --- | --- |
| Suite bawaan dan regresi SQLite | **10 tes lulus, 39 assertion, 4 deprecation.** Tes homepage dengan schema fixtures tetap mengharuskan `200`. Fixture HTTP mencakup kegagalan feed dan snapshot valid. Coverage tambahan memeriksa kegagalan kurs, rute maintenance yang dihapus, dan kepemilikan objek deposit. |
| Smoke MySQL | **10 tes lulus, 236 assertion.** Registrasi dummy, login username, OTP, rotasi sesi user, guard admin terpisah, logout, outage dashboard, pembatas offline, feature flag, akses member/operator, validasi, replay, rollback dan konsistensi konkurensi. |
| Total PHPUnit | **20 tes lulus, 275 assertion.** Empat deprecation berasal dari format metadata `@test` lama, tanpa kegagalan atau error. |
| Database | 43 tabel, 56 migrasi unik. 55 migrasi legacy tetap utuh dan migrasi lokal menyumbang tiga tabel DXP. Tes membandingkan saldo user dan data legacy sebelum/sesudah penyesuaian dummy. Setelah suite, tabel user, admin, KYC, deposit, withdrawal, transaksi, investasi, trading, payment methods, jobs dan DXP kosong. |
| Jaringan dan layanan | PHP/MySQL memakai jaringan internal, proxy mempublikasikan loopback saja, mode offline aktif. 35 konfigurasi kredensial/redirect layanan kosong, mailer `array`, `NullQueue`, scheduler kosong. Handler webhook dan command tidak dieksekusi. |
| Build dan HTTP | Vite 7.3.1 membangun 53 modul. CSS build mendapat `200` lewat localhost. `/` mendapat `302`, installer mendapat `404`. `public/install/index.php` dan `storage/installed.json` absen. |

Perintah reproduksi ada di [panduan pengembangan](../development/local-development.md). HTTP fixture menggunakan respons sintetis dan tidak menghubungi provider. Uji dua proses membuat fixture ber-ID unik lalu menghapus hanya ID fixture tersebut. Satu eksekusi sempat timeout karena harness melewatkan sinyal siap dari worker. Setelah harness membaca keluaran terakumulasi, tiga pengulangan khusus lulus dengan 20 assertion per eksekusi, lalu suite MySQL penuh lulus. Seeder demo juga berhasil diuji pada cache runtime aktual dalam transaksi rollback. Pemeriksaan instalasi dan lisensi tetap seperti baseline.

## Blocker dan keputusan

- Pemilik/vendor perlu menyediakan arsip installer untuk versi yang cocok dan mekanisme aktivasi development yang sah. Wizard normal memerlukan kontak ke server lisensi. Jalur itu belum disetujui untuk jaringan terisolasi. [Dokumentasi Lozand](https://lozand.com/docs)
- Browser masih memerlukan aset autentikasi lokal dan kanal OTP dummy. Coverage kernel belum menguji JavaScript loading, cookie browser atau verifikasi CSRF pada jalur HTTP browser.
- Registrasi tanpa email masih memiliki konflik schema/validasi yang diukur pada Phase 1. Login username serta registrasi dengan email telah diverifikasi. Pemilik perlu memutuskan kewajiban email dan MFA sebelum mengubah kontrak.
- Ringkasan sistem pemilik belum tersedia. Aturan presisi, cap, retensi, hak operator, dan koreksi dalam prototipe berstatus asumsi demo. Review compliance, pendanaan dan keamanan harus mendahului fungsi uang atau penggunaan produksi. [Rekonsiliasi kebutuhan](../planning/dxp-requirements-and-open-decisions.md)

## Inventaris lengkap dari baseline Git

Daftar ini mencakup perubahan Phase 1, file manual awal dan Phase 2 terhadap `8fbd8d5440c35b6403ec2be8699d59105930ecb6`. `.dockerignore` dan `Dockerfile` adalah file manual awal yang dipertahankan. `.env` aktif, dump skema, dan 55 migrasi lama tetap utuh. Tidak ada commit, merge, push atau deployment.

```text
 M app/Http/Controllers/Admin/DashboardController.php
 M app/Http/Controllers/Admin/Settings/OveriewController.php
 M app/Http/Controllers/Front/HomeController.php
 M app/Http/Controllers/User/DashboardController.php
 M app/Http/Controllers/User/DepositController.php
 M app/Providers/AppServiceProvider.php
 M bootstrap/app.php
 M config/app.php
 M config/cache.php
 M config/menus.php
 M config/services.php
 M resources/views/templates/bento/blades/admin/settings/cron-jobs.blade.php
 M resources/views/templates/bento/blades/pages/index.blade.php
 D routes/utils.php
 M tests/Feature/ExampleTest.php
 M vite.config.js
?? .dockerignore
?? .env.example
?? Dockerfile
?? app/Http/Controllers/PointsDemoController.php
?? app/Http/Middleware/AuthorizePointsDemo.php
?? app/Http/Middleware/EnsurePointsDemoAvailable.php
?? app/Http/Middleware/LimitOfflineDevelopmentRoutes.php
?? app/Services/DashboardExchangeRate.php
?? app/Services/PointsDemoLedger.php
?? app/Support/OfflineDevelopment.php
?? app/Support/PointsDemo.php
?? compose.yaml
?? config/dxp.php
?? database/local/dxp/2026_11_29_000001_create_dxp_demo_tables.php
?? database/seeders/LocalBaselineSeeder.php
?? database/seeders/LocalPointsDemoSeeder.php
?? docker/local/nginx.conf
?? docs/audit/baseline-report.md
?? docs/audit/financial-architecture-review.md
?? docs/audit/phase-2-implementation-and-verification.md
?? docs/development/local-development.md
?? docs/planning/dxp-requirements-and-open-decisions.md
?? resources/views/dxp/history.blade.php
?? resources/views/dxp/layout.blade.php
?? resources/views/dxp/member.blade.php
?? resources/views/dxp/operator.blade.php
?? resources/views/dxp/unauthorized.blade.php
?? resources/views/templates/bento/blades/pages/home-unavailable.blade.php
?? resources/views/templates/bento/blades/partials/dashboard-unavailable.blade.php
?? routes/dxp.php
?? tests/Feature/DashboardExchangeRateTest.php
?? tests/Feature/LegacyRouteProtectionTest.php
?? tests/Smoke/LocalAuthTest.php
?? tests/Smoke/LocalMysqlTestCase.php
?? tests/Smoke/PointsDemoConcurrencyTest.php
?? tests/Smoke/PointsDemoTest.php
```
