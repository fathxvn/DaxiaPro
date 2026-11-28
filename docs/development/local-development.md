# Pengembangan lokal DaxiaPro

Gunakan checkout privat dan Docker Compose project `daxiapro-dev`. Lingkungan yang diverifikasi memakai Docker Compose 5.7.0, Laravel 12.53.0, PHP 8.4.28, MySQL 8.4.11, Node 24.18.0, npm 11.16.0, dan Vite 7.3.1. Lock file mengunci dependensi aplikasi. Tag image PHP, Composer, MySQL, dan Nginx mengikuti keluarga versi pada konfigurasi, sehingga patch image dapat berbeda pada build baru.

## Menyiapkan checkout baru

Jalankan dari direktori repositori. Checkout yang sudah memiliki `.env`, `APP_KEY`, dan `vendor` dapat memakai file tersebut setelah memverifikasi bahwa konfigurasinya lokal dan dependensinya sesuai lock file.

```bash
umask 077
if [ ! -f .env ]; then cp .env.example .env; fi
mkdir -p vendor bootstrap/cache storage/app/{private,public} \
  storage/framework/{cache/data,sessions,testing,views} storage/{logs,untranslated}
export DXP_UID="$(id -u)" DXP_GID="$(id -g)"
docker compose -p daxiapro-dev build app
docker compose -p daxiapro-dev --profile dependencies run --rm --no-deps composer-dependencies
```

Profil `dependencies` menjalankan Composer berdasarkan lock file dengan plugin dan script dimatikan. Container unduhan mendapat dua manifest Composer serta direktori `vendor`. Profil ini punya jaringan sendiri dan tidak dipakai oleh aplikasi. Laravel menemukan paket saat bootstrap melalui `bootstrap/cache` yang writable. File `.env.example` memuat akun database dummy yang sesuai Compose, tanpa kunci aplikasi atau kredensial layanan.

Jalankan hanya jika `APP_KEY` belum diisi. Mount tambahan memberi akses tulis ke `.env` hanya untuk proses pembangkitan kunci.

```bash
docker compose -p daxiapro-dev run --rm --no-deps \
  -v "$PWD/.env:/app/.env" app php artisan key:generate --no-interaction
```

`npm ci` mengambil tarball dari registry npm sesuai lock file dan melewati lifecycle scripts. Build eksplisit menjalankan Vite dengan template Bento. Gunakan manifest build dan pastikan `public/hot` tidak menunjuk ke server HMR lama.

```bash
npm ci --ignore-scripts --no-audit --no-fund --registry=https://registry.npmjs.org
npm run build
docker compose -p daxiapro-dev up -d --no-build
```

## Inisialisasi database baru

Gunakan rangkaian ini hanya untuk database yang benar-benar kosong. Dump memiliki `DROP TABLE IF EXISTS`. Perintah impor memverifikasi nama database, akun Compose, dan ketiadaan objek skema sebelum meneruskan SQL ke klien MySQL di container. Jangan ulangi impor dump pada volume yang sudah diinisialisasi. Jika muncul kegagalan di tengah impor, periksa keadaan target terlebih dahulu karena DDL MySQL dapat sudah ter-commit.

```bash
sha256sum database/schema/mysql-schema.sql
# 634d2be49609822791668febc1678bd06e506b0da1ae8880683f76cb8afbe92b

docker compose -p daxiapro-dev exec -T mysql sh -ec '
  test "$MYSQL_DATABASE" = daxiapro_dev && test "$MYSQL_USER" = daxiapro
  export MYSQL_PWD="$MYSQL_PASSWORD"
  objects=$(mysql --protocol=socket --user="$MYSQL_USER" daxiapro_dev \
    --batch --skip-column-names -e "SELECT
      (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()) +
      (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE()) +
      (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()) +
      (SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE());")
  test "$objects" = 0
  exec mysql --protocol=socket --user="$MYSQL_USER" daxiapro_dev
' < database/schema/mysql-schema.sql

docker compose -p daxiapro-dev exec -T app php artisan migrate:status --no-ansi
docker compose -p daxiapro-dev exec -T app php artisan migrate --no-interaction
docker compose -p daxiapro-dev exec -T app php artisan db:seed --class=LocalBaselineSeeder --no-interaction
docker compose -p daxiapro-dev exec -T app php artisan migrate:status --no-ansi
```

Seeder lokal memeriksa mode offline dan identitas DB sebelum menulis. Eksekusi berulang menyetel ulang setting dan menu yang dikelola fixture. Bonus saldo, OAuth, modul finansial, antrean email dan CAPTCHA eksternal dimatikan. Verifikasi email dan OTP login tetap aktif melalui transport `array`. Suite smoke membuat akun dummy sementara. Fixture transaksional di-rollback, dan uji dua koneksi membersihkan fixture spesifiknya setelah selesai. Seeder demonstrasi terpisah tersedia untuk review yang menggunakan browser setelah instalasi resmi. Hindari `composer setup`, `composer dev`, seeder bawaan yang mengaktifkan metode pembayaran, serta perintah scheduler, trading dan queue worker.

## Akses dan pengujian

Nginx meneruskan port `127.0.0.1:8083` ke PHP pada jaringan internal. Hanya Nginx terhubung ke jaringan ingress dan hanya file konfigurasi Nginx yang dimount ke proxy. PHP memakai UID/GID host, source read-only, dan mount writable untuk `storage` serta `bootstrap/cache`. Cache file lokal memakai direktori sementara container agar cache impor dengan owner berbeda tidak menghambat runtime. MySQL tidak punya port publik dan menyimpan data di volume `daxiapro-dev_mysql-data`.

Middleware mode offline membatasi rute Laravel yang dapat dijalankan ke halaman utama, autentikasi, beberapa tampilan akun, dashboard dan riwayat transaksi. Rute utilitas, gateway dan webhook, trading, OAuth, pengaturan aktivasi serta mutasi finansial diblokir. Laravel HTTP client menolak request yang tidak disediakan sebagai fixture. Proxy menerapkan CSP lokal, termasuk pemblokiran CDN yang masih dirujuk Blade. Transport email `array`, `NullQueue`, dan ketiadaan scheduler menjadi pembatas tambahan.

```bash
docker compose -p daxiapro-dev ps
docker compose -p daxiapro-dev port http 8000
docker compose -p daxiapro-dev exec -T app composer check-platform-reqs --no-interaction
docker compose -p daxiapro-dev exec -T app php artisan route:list --json
docker compose -p daxiapro-dev exec -T app php artisan schedule:list
curl --noproxy '*' -sS -D - -o /dev/null http://127.0.0.1:8083/
curl --noproxy '*' -sS -D - -o /dev/null http://127.0.0.1:8083/install/index.php
```

## Instalasi vendor untuk pengujian browser

HTTP `/` mendapat `302` ke `/install/index.php` pada checkout ini, dan target memberi `404`. Pemeriksaan [entripoint publik](../../public/index.php) mengonfirmasi bahwa `storage/installed.json` adalah marker yang diperiksa. File `public/install/index.php`, sisa isi paket `public/install/`, dan marker tersebut tidak tersedia. Keduanya diabaikan Git. `public/.htaccess` sudah ada dari import lama. Manifest file tambahan atau format marker perlu dikonfirmasi dari paket resmi versi yang cocok.

1. Pemilik lisensi mengambil arsip versi yang cocok dan Product Key yang sah dari akun Lozand. Pastikan domain pengembangan diizinkan oleh vendor sebelum membuka wizard. Simpan arsip dan kunci secara privat.
2. Tinjau arsip resmi di salinan pengembangan terpisah. Ikuti persyaratan vendor untuk PHP dan ekstensi, validasi `php.ini`, hak tulis direktori runtime, dan dukungan symlink. Wizard memerlukan `.env` lokal, direktori runtime dan file installer sesuai paket. Siapkan database kosong yang khusus untuk proses tersebut agar baseline MySQL yang sudah ada tetap utuh.
3. Pada lingkungan yang disetujui, jalankan wizard resmi `/install`. Vendor mendokumentasikan urutan validasi runtime, aktivasi Product Key lewat server lisensi, pengisian kredensial MySQL lokal, lalu pembuatan admin pengembangan. Wizard yang resmi harus menyelesaikan setup, termasuk marker yang diperiksa aplikasi dan symlink `public/storage` sesuai paket. [Dokumentasi Web Installation Steps Lozand](https://lozand.com/docs)
4. Stack Phase 2 menahan akses keluar dan source bersifat read-only. Pemilik dan vendor perlu menyediakan jalur pengembangan yang sah serta mendukung isolasi tersebut. Setelah itu, gunakan data dummy, sediakan aset autentikasi CDN secara lokal sesuai lisensi, dan siapkan kanal penangkapan OTP lokal yang disetujui. Mailer `array` saat ini hanya menyimpan pesan di proses yang mengirimnya. Browser end-to-end menunggu dependensi ini.

Suite bawaan menggunakan SQLite in-memory. Override CLI berikut diperlukan karena nilai environment bawaan Compose mendahului nilai default `phpunit.xml`.

```bash
docker compose -p daxiapro-dev run --rm --no-deps \
  -e APP_ENV=testing -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
  -e LOG_CHANNEL=null -e CACHE_STORE=array -e SESSION_DRIVER=array \
  -e DXP_OFFLINE_DEVELOPMENT=false app \
  php vendor/bin/phpunit --do-not-cache-result --display-phpunit-deprecations
```

## Pengujian dan demonstrasi poin

Smoke test memakai MySQL lokal yang sudah diinisialisasi dan di-seed. Migrasi DXP berada di bawah path lokal tersendiri dan memverifikasi target database. Jalankan setelah migrasi legacy dan `LocalBaselineSeeder`.

```bash
docker compose -p daxiapro-dev exec -T app php artisan migrate --path=database/local/dxp --no-interaction
docker compose -p daxiapro-dev exec -T app php artisan migrate:status --path=database/local/dxp
docker compose -p daxiapro-dev run --rm --no-deps \
  -e APP_ENV=testing -e LOG_CHANNEL=null -e CACHE_STORE=array -e SESSION_DRIVER=array app \
  php vendor/bin/phpunit --do-not-cache-result tests/Smoke
```

Suite memverifikasi target DB sebelum menulis. Feature flag diaktifkan di test yang memerlukannya. Pengujian menggunakan sesi, cache dan mail in-memory, kemudian me-rollback fixture atau membersihkan ID yang dibuat oleh uji konkurensi. App utama tetap berjalan dengan `DXP_POINTS_DEMO=false`.

Setelah installer dan OTP browser tersedia, gunakan jalur `/user/dxp` untuk user dan `/admin/dxp` untuk operator. Perintah berikut membuat sepasang fixture dummy baru dengan password berbeda yang diinput secara tersembunyi. Seeder menampilkan username dummy saja. Gunakan kredensial dummy yang berbeda dari akun lain.

```bash
read -rsp 'Password dummy member: ' DXP_DEMO_MEMBER_PASSWORD; printf '\n'
read -rsp 'Password dummy operator: ' DXP_DEMO_OPERATOR_PASSWORD; printf '\n'
export DXP_DEMO_MEMBER_PASSWORD DXP_DEMO_OPERATOR_PASSWORD
DXP_POINTS_DEMO=true docker compose -p daxiapro-dev up -d --no-build

docker compose -p daxiapro-dev exec -T \
  -e DXP_DEMO_MEMBER_PASSWORD -e DXP_DEMO_OPERATOR_PASSWORD app \
  php artisan db:seed --class=LocalPointsDemoSeeder --no-interaction
unset DXP_DEMO_MEMBER_PASSWORD DXP_DEMO_OPERATOR_PASSWORD
```

Matikan kembali route demo dengan `DXP_POINTS_DEMO=false docker compose -p daxiapro-dev up -d --no-build`. Toggle mempertahankan ledger dummy. Untuk menghentikan stack dan mempertahankan volume, jalankan `docker compose -p daxiapro-dev stop`. Lihat [laporan Phase 2](../audit/phase-2-implementation-and-verification.md).
