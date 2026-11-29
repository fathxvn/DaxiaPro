# Laporan baseline DaxiaPro

**Phase 2 · Siap untuk review demonstrasi via kernel.** Baseline SQLite dan smoke MySQL lulus. Akses browser masih terhambat installer resmi. Tidak ada persetujuan atau verifikasi untuk penggunaan produksi.

## Hasil Phase 2

| Verifikasi | Hasil aktual |
| --- | --- |
| PHPUnit 11.5.55 bawaan, SQLite in-memory | **10 tes lulus, 39 assertion.** Empat deprecation tersisa dari anotasi `@test` pada suite admin lama. Homepage diuji saat feed gagal serta saat fixture sintetis tersedia. Pengujian tetap menuntut HTTP `200`. |
| Smoke autentikasi dan DXP, MySQL 8.4.11 | **10 tes lulus, 236 assertion.** Registrasi dengan email, login username, OTP, pemisahan guard, rotasi sesi login user, logout, otorisasi operator, kepemilikan riwayat, validasi, transaksi atomik dan akses offline. Dua proses DB konkuren membuktikan batas debit dan deduplikasi. |
| Homepage dan dashboard | Melalui kernel, homepage dan dashboard user/admin menampilkan status layanan tidak tersedia. Tidak ada angka pengganti untuk kurs atau data pasar. Homepage dengan fixture yang valid tetap merender snapshot. |
| Kepemilikan dan rute berisiko | Pemilik record deposit dummy dapat membuka detail. Pengguna lain menerima `404`. GET/POST utilitas legacy menerima `404` ketika allowlist offline dimatikan dalam test. Smoke offline menolak rute trading/webhook dan memastikan handler tidak dipanggil. |
| MySQL akhir | **43 tabel dan 56 catatan migrasi unik**, terdiri dari 55 migrasi legacy dan satu migrasi DXP lokal. Jumlah settings, menu dan metadata cron tetap 21, 5 dan 10. User, admin, KYC, transaksi, deposit, withdrawal, investasi, trading, metode pembayaran, job, dan ketiga tabel DXP masing-masing 0 baris setelah pengujian. |
| Aset dan HTTP loopback | Build Vite 7.3.1 berhasil dengan 53 modul. CSS merespons `200`. Entrypoint `/` masih `302` ke `/install/index.php` yang merespons `404`. Pemeriksaan instalasi asli tetap berlaku. |
| Kontrol isolasi | `APP_ENV=local`, mode offline aktif, feature flag DXP nonaktif, mailer `array`, `NullQueue`. 35 konfigurasi kredensial/redirect layanan kosong. `schedule:list` melaporkan jadwal kosong. |

Registrasi dengan username serta email dummy berhasil. Handler juga menerima permintaan tanpa email, sementara `users.email` masih `NOT NULL`; Phase 1 mengonfirmasi error MySQL `1048`. Skema, aturan validasi email, dan kontrak MFA tetap seperti baseline sampai keputusan pemilik. Sesi dan OTP diverifikasi melalui kernel; verifikasi cookie browser, CSRF browser, dan perilaku JavaScript loading masih menunggu installer resmi serta aset dan transport OTP lokal.

Tindak lanjut dan inventaris lengkap ada di [laporan Phase 2](phase-2-implementation-and-verification.md). Prosedur installer dan perintah uji ada di [panduan lokal](../development/local-development.md).

## Rekam jejak Phase 1

**PARTIALLY READY** pada penutupan Phase 1. Angka dan perilaku di bagian berikut merupakan hasil pengukuran saat itu.

## Lingkungan dan keselamatan operasi

- Branch `chore/local-development-setup` berada di commit `8fbd8d5440c35b6403ec2be8699d59105930ecb6`. Tiga file manual belum di-commit saat mulai. `.dockerignore` dan `Dockerfile` dipertahankan, dan `compose.yaml` diperluas. `.env` serta `APP_KEY` lokal yang sudah ada dipertahankan. Tidak ada commit, push, merge, atau deployment.
- Label Compose mengonfirmasi kepemilikan stack dan volume DaxiaPro. PHP berjalan sebagai UID/GID `1000:1000`, mount `/app` read-only, dan `storage` serta `bootstrap/cache` writable. Nginx 1.28.3 hanya mempublikasikan `127.0.0.1:8083`, PHP dan MySQL hanya bergabung ke jaringan `development` internal, dan tabel routing IPv4 PHP tidak memiliki default route. Publikasi langsung dari jaringan internal tidak berfungsi pada Docker Desktop ini, sehingga ingress memakai proxy tersendiri.
- Konfigurasi runtime memakai `mysql/daxiapro_dev`, `APP_ENV=local`, debug off, mailer `array`, `NullQueue`, cache `file`, dan sesi `database`. Verifikasi aplikasi memeriksa 35 konfigurasi kredensial/redirect layanan dan seluruhnya kosong. URL market data dikunci ke loopback tanpa listener. `Http::preventStrayRequests()` menolak panggilan keluar Laravel HTTP client. CSP proxy membatasi subresource, koneksi script dan pengiriman form ke origin lokal.
- Startup aplikasi mendaftarkan helper, konfigurasi, view composer dan listener. Settings dimuat saat dipakai. Menu user/admin diambil dari DB dan di-cache. Listener terjemahan dapat menulis file di `storage/untranslated` dan mengecek tabel notifikasi saat key belum dikenal. Scheduler bawaan kosong menurut `schedule:list`, dan proses yang berjalan hanya server HTTP/proxy serta MySQL. Pendefinisian `cron_jobs` adalah metadata konfigurasi.
- Rute utilitas warisan dapat memanggil `Artisan` melalui HTTP. Salah satunya mendispatch investasi, worker, trading dan patch. Pembatas offline menolak rute-rute itu sebelum eksekusi. Paket Composer terpasang lolos seluruh pemeriksaan platform. Dry run profil unduhan Composer memakai lock file dan melaporkan nol perubahan dependensi.
- File log Laravel lama tidak dapat ditulisi oleh UID aplikasi. Log stack dan pengujian dipisahkan dari file lama dengan kanal stderr atau null, sehingga isi dan ownership file lama dipertahankan.

## Asal skema dan fixture

Dump SHA-256 `634d2be49609822791668febc1678bd06e506b0da1ae8880683f76cb8afbe92b` ditinjau seluruhnya. Isinya DDL 35 tabel InnoDB, statement pengaturan sesi MySQL dan 41 `INSERT` khusus histori migrasi. Dua komentar DDL `structured_data` mendokumentasikan contoh bentuk payload pembayaran di metadata kolom. Pemeriksaan tidak menemukan baris pengguna, admin, transaksi, gateway atau data akun. Dump tidak memuat trigger, routine, event, atau pemilihan database lain.

Semua 41 nama migrasi dalam dump cocok dengan file repositori. Empat belas file tersisa ditinjau untuk DDL dan efek data. Efeknya mencakup setting KYC/modul/login/preloader, satu menu update, registrasi metadata cron beserta `TRUNCATE` internal pada salah satu migration, dan template contoh tim/ulasan yang tertanam dalam kode. Migrasi tersebut tidak mengeksekusi job atau menghubungi layanan. Tabel `stocks` hanya ada di dump. Replay file migrasi saja memberi skema berbeda. Karena dump mencakup `DROP TABLE IF EXISTS`, impor dilakukan sekali pada target yang diverifikasi memiliki nol objek.

Hasil akhir MySQL 8.4.11 mencatat **40 tabel, 55 migrasi unik, batch terakhir 32, dan 0 pending**. Sign-off hitungan mencatat 21 settings, 5 menu dan 10 baris metadata cron. `users`, `admins`, `transactions`, `deposits`, `withdrawals`, `investments`, kedua tabel metode pembayaran, `jobs`, dan `failed_jobs` masing-masing berisi 0 baris setelah rollback smoke test. Skema asli dan file migrasi tetap utuh.

| Seeder ditinjau | Keputusan |
| --- | --- |
| `DatabaseSeeder` | Tidak mengisi data. |
| `NowpaymentSeeder` | Memanggil API, dapat menulis ulang JSON aset, dan mengaktifkan metode deposit/withdrawal otomatis. Dilewati. |
| `MenuItemSeeder` | Menjalankan `truncate()` dua kali, dapat membuat admin dengan sandi bawaan dan membersihkan cache. Dilewati. |
| `PaymentMethodSeeder` | Menyediakan metode finansial dan instruksi pembayaran contoh. Dilewati. |
| `InvestmentPlanSeeder` | Menulis katalog rencana investasi. Dilewati. |
| `LocalBaselineSeeder` | Dijalankan hanya pada database offline DaxiaPro. Memasang setting dan menu dummy tanpa membuat akun ataupun saldo finansial. |

## Bukti pengujian

| Verifikasi | Hasil aktual |
| --- | --- |
| `npm ci --ignore-scripts` | 85 paket terpasang dari lock. Percobaan dalam sandbox mendapat `EAI_AGAIN`; unduhan terotorisasi dari registry npm berhasil. |
| `npm run build` | Vite 7.3.1, 53 modul, manifest serta bundel CSS/JS terbentuk. Path TLS Windows bawaan telah dihapus dari konfigurasi Vite. |
| `route:list --json` | 327 rute, tanpa nama duplikat. Rute user/dashboard memakai guard web, OTP, status dan KYC. Rute admin memakai guard admin dan OTP. Allowlist lokal diverifikasi terpisah. |
| HTTP via `127.0.0.1:8083` | `/` memberi `302` ke installer. `/install/index.php` memberi `404` setelah log runtime diperbaiki. Aset CSS dan JavaScript build memberi `200`. `public/install/index.php` dan `storage/installed.json` tidak ada. |
| PHPUnit 11.5.55 bawaan, SQLite `:memory:` | **6 tes, 10 assertion, 1 gagal, 4 deprecation.** Empat tes akun admin dan satu tes unit lulus. `ExampleTest` mengharapkan `/` memberi `200`, namun menerima `500` karena koneksi SQLite in-memory test tersebut belum memiliki tabel `settings`. Empat deprecation berasal dari anotasi `@test` lama. |
| Smoke kernel, MySQL lokal | **3 tes lulus, 92 assertion.** Halaman registrasi dan login dapat dirender. Registrasi dengan email dummy diverifikasi lewat OTP, login memakai username, password salah ditolak, OTP diperlukan sebelum akses profil, profil dan riwayat dapat dibuka, guard web/admin terpisah, dan logout menutup akses. Rute cron, trading dan webhook mendapat `404`; handler command dan pembayaran diganti expectation *never called* dalam pengujian. |
| Probe diagnostik tambahan, MySQL lokal | **1 tes diagnostik, 20 assertion** yang memeriksa kegagalan yang sudah diamati. Melalui kernel, `/` memberi `500` dengan `$aapl` tidak terdefinisi saat market feed gagal. Dashboard user memberi `500` setelah OTP karena membaca `converted_amount` dari hasil konversi kosong. Registrasi username tanpa email memberi `500` dengan MySQL error `1048`, dan tidak membuat row. |

Percobaan awal suite berhenti fatal karena deklarasi fungsi global saat config dimuat ulang. Perbaikan terbatas membuat helper `config/menus.php` lokal ke file serta menghapus helper tidak terpakai di `config/services.php`. `ExampleTest` dan konfigurasi `phpunit.xml` dipertahankan untuk mengukur suite warisan. Smoke test memakai OTP yang dibuat aplikasi dan ditangkap oleh fixture; Laravel mengabaikan pemeriksaan CSRF normal dalam test harness. Browser, session cookie end-to-end, dan perilaku gateway/trading belum divalidasi. Tidak ada panggilan gateway, transaksi uang, aplikasi patch jarak jauh, atau job scheduler/trading yang dijalankan.

## File dan tindak lanjut

| Area | File |
| --- | --- |
| Stack lokal | `.env.example`, `compose.yaml`, `docker/local/nginx.conf` |
| Mode offline | `config/app.php`, `bootstrap/app.php`, `app/Providers/AppServiceProvider.php`, `app/Http/Middleware/LimitOfflineDevelopmentRoutes.php` |
| Bootstrap dan aset | `config/menus.php`, `config/services.php`, `vite.config.js` |
| Fixture dan verifikasi | `database/seeders/LocalBaselineSeeder.php`, `tests/Smoke/LocalAuthTest.php` |
| Dokumentasi | [Runbook lokal](../development/local-development.md), laporan ini, [audit arsitektur](financial-architecture-review.md), [rencana DXP](../planning/dxp-requirements-and-open-decisions.md) |

