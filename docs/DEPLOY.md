# Deployment dan Operasional

Dokumen ini menutup T-030: checklist keamanan AGENTS §1.6, hardening endpoint
ADMS, header keamanan, serta prosedur deploy, cron, backup, dan restore.
Target server: Ubuntu 24.04 + Apache + PHP 8.2+ + MySQL 8.

---
# Start aplikasi supaya bisa diakses komp lain
php spark serve --host 0.0.0.0 --port 9999

## 1. Checklist keamanan (AGENTS §1.6)

Seluruh butir sudah diterapkan di kode dan diverifikasi pada T-030.

- [x] **Query hanya lewat Query Builder/Model, parameter ter-bind.**
      Semua repository memakai Query Builder; tiga query mentah
      (`AttendanceDailyRepository::findEmployeesWithoutSchedule()`,
      `AttendanceDailyRepository::findForUpdate()`,
      `CalculationQueueRepository::lockBatch()`) memakai placeholder `?`.
      Tidak ada SQL yang disusun dari input pengguna.
- [x] **Output View di-escape.**
      Semua view memakai `esc()` untuk teks dan `esc(..., 'attr')` untuk atribut.
- [x] **Form web memakai CSRF CI4.**
      Filter `csrf` aktif global; hanya `iclock/*` dan `api/*` yang dikecualikan
      (keduanya memakai filter autentikasi khusus).
- [x] **Endpoint `iclock/*` dilindungi pengganti kontrol akses.**
      `AdmsDeviceFilter` memeriksa IP (`adms.allowedIps`), pola SN, dan rate
      limit per SN (`adms.rateLimitPerMinute`, bawaan 120/menit). Body > 2 MB
      dibalas HTTP 413. Detail error hanya masuk log server.
- [x] **Endpoint `api/*` dilindungi pengganti kontrol akses (T-043).**
      `ApiAuthFilter` memeriksa token Bearer (hash SHA-256 terhadap `api_clients`),
      scope, allowlist IP/CIDR per klien, dan rate limit per menit. Token mentah
      hanya dicetak sekali saat provisioning dan tidak pernah dicatat ke log.
- [x] **Password memakai `password_hash()`/`password_verify()`.**
      Seeder dan `AuthService` memakai `PASSWORD_DEFAULT`; tidak ada hash buatan
      sendiri. ID sesi dibuat ulang setelah login (anti session fixation).
- [x] **Rahasia hanya di `.env`, tidak di-commit.**
      `.env` ada di `.gitignore`; `.env.example` hanya memuat placeholder.
- [x] **Validasi input di sisi server.**
      Semua form memakai aturan validasi CI4 di controller; nilai enum/opsi
      dibatasi katalog (`SettingCatalog`, `RoleFilter`, rentang laporan).
- [x] **Upload dibatasi dan tidak pernah dieksekusi.**
      Satu-satunya upload adalah impor CSV pegawai: ekstensi `csv`, MIME
      whitelist, maksimum 2 MB, dibaca di memori dari temp upload, dan tidak
      pernah disimpan ke `public/`.
- [x] **Hanya `writable/` yang dapat ditulis user web.**
      Langkah permission di bagian 2 dan vhost di bagian 3 menetapkan
      `public/` sebagai satu-satunya DocumentRoot.
- [x] **Hak akses per role di Filter.**
      `AuthFilter` dan `RoleFilter` menolak akses tanpa login/role yang salah;
      supervisor dibatasi ke `department_id` sesi di repository laporan,
      exception, schedule, dan dashboard.
- [x] **Password/token tidak dicatat ke log.**
      Audit `log_message()` hanya memuat serial number, jumlah baris, dan pesan
      exception; tidak ada password, hash, atau token sesi.
- [x] **Header keamanan aktif.**
      Filter `secureheaders` menambahkan `X-Frame-Options`,
      `X-Content-Type-Options`, `X-Download-Options`,
      `X-Permitted-Cross-Domain-Policies`, dan `Referrer-Policy` pada setiap
      respons (diuji `tests/feature/SecurityHeadersTest.php`). HSTS ditambahkan
      di vhost HTTPS (bagian 3).
- [x] **Retensi data debug dibatasi.**
      `php spark adms:prune` menghapus `adms_request_logs` lebih tua dari
      `adms.requestLogRetentionDays` (bawaan 14 hari).

---

## 2. Persiapan server

```bash
sudo apt update
sudo apt install -y apache2 mysql-server php php-cli php-mysql php-mbstring \
    php-intl php-curl php-xml php-zip composer unzip
sudo a2enmod rewrite headers ssl
sudo systemctl restart apache2
```

Konfigurasi PHP produksi (`/etc/php/8.3/apache2/php.ini`, sesuaikan versi):

```ini
date.timezone = Asia/Jakarta
display_errors = Off
log_errors = On
memory_limit = 256M
upload_max_filesize = 2M
post_max_size = 3M
max_execution_time = 60
opcache.enable = 1
```

Buat database dan user dengan hak minimum:

```sql
CREATE DATABASE absensi CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'absensi'@'localhost' IDENTIFIED BY 'ganti-password-kuat';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES
      ON absensi.* TO 'absensi'@'localhost';
FLUSH PRIVILEGES;
```

Hak `CREATE/ALTER/DROP/REFERENCES` hanya dibutuhkan saat `migrate`. Setelah
migrasi produksi selesai, operator dapat mencabutnya bila kebijakan internal
mewajibkan.

---

## 3. Deploy aplikasi

```bash
sudo mkdir -p /var/www/absensi
sudo chown -R "$USER":www-data /var/www/absensi
git clone <url-repo> /var/www/absensi
cd /var/www/absensi

composer install --no-dev --optimize-autoloader
cp .env.example .env
# edit .env: CI_ENVIRONMENT=production, kredensial DB, admin awal, baseURL HTTPS
php spark key:generate
php spark migrate
php spark db:seed InitialSeeder
```

Isi `.env` produksi minimal:

```dotenv
CI_ENVIRONMENT = production
app.baseURL = 'https://absensi.example.com/'
app.indexPage = ''
app.forceGlobalSecureRequests = true
cookie.secure = true
session.matchIP = true
adms.allowedIps = '10.10.0.10,10.10.0.11'
adms.rateLimitPerMinute = 120
adms.requestLogRetentionDays = 14
```

`session.matchIP = true` mengikat sesi ke alamat IP. Bila Apache berada di
belakang reverse proxy/load balancer, isi `app.proxyIPs` agar IP klien asli yang
dipakai; jika tidak, sesi dapat terus terputus.

Hak akses file:

```bash
sudo chown -R www-data:www-data writable
sudo chown root:www-data .env
sudo chmod 640 .env
sudo find writable -type d -exec chmod 2775 {} \;
sudo find writable -type f -exec chmod 664 {} \;
```

Pastikan `app/`, `vendor/`, `tests/`, `docs/`, `writable/`, dan `.env` tidak
berada di dalam DocumentRoot. DocumentRoot wajib `.../absensi/public`.

### Virtual host Apache

```apache
<VirtualHost *:80>
    ServerName absensi.example.com
    Redirect permanent / https://absensi.example.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName absensi.example.com
    DocumentRoot /var/www/absensi/public

    SSLEngine on
    SSLCertificateFile      /etc/letsencrypt/live/absensi.example.com/fullchain.pem
    SSLCertificateKeyFile   /etc/letsencrypt/live/absensi.example.com/privkey.pem

    <Directory /var/www/absensi/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted

        <FilesMatch "^\.">
            Require all denied
        </FilesMatch>
    </Directory>

    # Folder di luar public tidak boleh dapat diakses lewat symlink/alias.
    <DirectoryMatch "^/var/www/absensi/(app|vendor|writable|tests|docs)">
        Require all denied
    </DirectoryMatch>

    # Mesin absensi biasanya datang dari jaringan internal.
    # Sesuaikan daftar IP dengan environment; jangan dibiarkan terbuka.
    <LocationMatch "^/iclock/">
        Require ip 10.10.0.10 10.10.0.11
    </LocationMatch>

    Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set Referrer-Policy "same-origin"

    ErrorLog  ${APACHE_LOG_DIR}/absensi-error.log
    CustomLog ${APACHE_LOG_DIR}/absensi-access.log combined
</VirtualHost>
```

Aktifkan dan uji:

```bash
sudo a2ensite absensi
sudo apache2ctl configtest
sudo systemctl reload apache2
curl -I https://absensi.example.com/login
```

### Provisioning klien API eksternal (T-043)

Buat satu kredensial per aplikasi pemanggil setelah `php spark migrate`:

```bash
php spark api:create-client kepegawaian "Aplikasi Kepegawaian" attendance:read 10.20.0.0/24 60
php spark api:create-client ecuti "Aplikasi Ecuti" leaves:write 203.0.113.10 120
```

- Argumen: `<code> <name> <scopes> [allowedIps] [rateLimitPerMinute]`; scope yang dikenal: `attendance:read` dan `leaves:write`; bawaan rate limit 60 request/menit.
- Simpan token 64-hex yang dicetak **sekali** di secret manager aplikasi klien; database hanya menyimpan `token_hash` SHA-256. Bila token hilang, buat klien/token baru (rotasi).
- Batasi akses `/api/v1` di firewall atau vhost Apache ke IP aplikasi klien (selain `allowed_ips` di `api_clients`), dan wajibkan HTTPS.
- Verifikasi identitas klien:

```bash
curl -i https://absensi.example.com/api/v1/me \
  -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN"
```

Kontrak lengkap (envelope JSON, error, daftar endpoint dan contoh payload) ada di `docs/API.md`.

### Verifikasi alur integrasi setelah deploy (T-046)

Setelah provisioning kedua klien dan cron `attendance:calculate` berjalan, periksa dua arah integrasi:

```bash
# Arah kepegawaian: identitas, master, laporan, dan tap mentah
curl -fsS -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN" https://absensi.example.com/api/v1/me
curl -fsS -G -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN" \
  https://absensi.example.com/api/v1/attendance/report \
  --data-urlencode "start_date=2026-12-01" --data-urlencode "end_date=2026-12-31" \
  --data-urlencode "per_page=500"
curl -fsS -G -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN" \
  https://absensi.example.com/api/v1/raw-data \
  --data-urlencode "start_date=2026-12-01" --data-urlencode "end_date=2026-12-31"

# Arah ecuti: kirim cuti, tunggu antrian kalkulasi habis, lalu baca ulang laporan
curl -fsS -X POST -H "Authorization: Bearer $API_TOKEN_ECUTI" -H "Content-Type: application/json" \
  https://absensi.example.com/api/v1/leaves \
  -d '{"external_id":"ECUTI-2026-00123","employee_no":"PEG-0012","start_date":"2026-12-21","end_date":"2026-12-23","reason":"Cuti tahunan"}'
curl -fsS -X POST -H "Authorization: Bearer $API_TOKEN_ECUTI" -H "Content-Type: application/json" \
  https://absensi.example.com/api/v1/leaves/cancel \
  -d '{"external_id":"ECUTI-2026-00123"}'
```

Pastikan baris cuti muncul sebagai `status = "EXCEPTION"` dengan `exception_type_code = "CUTI"` pada Attendance Report setelah antrian diproses, lalu kembali ke status semula setelah pembatalan; tap di Raw Data tetap utuh dan baris `attendance_daily` terkunci/manual override tidak ditimpa.

---

## 4. Cron

Jalankan sebagai user yang sama dengan pemilik `writable/` (biasanya
`www-data`). Pasang lewat `sudo crontab -u www-data -e`:

```cron
* * * * *  cd /var/www/absensi && php spark attendance:calculate >> writable/logs/cron.log 2>&1
10 0 * * * cd /var/www/absensi && php spark attendance:nightly  >> writable/logs/cron.log 2>&1
15 2 * * * cd /var/www/absensi && php spark device:pull-users    >> writable/logs/cron.log 2>&1
30 3 * * 0 cd /var/www/absensi && php spark adms:prune          >> writable/logs/cron.log 2>&1
```

- `attendance:calculate` memproses satu batch antrian; aman dijalankan bersamaan
  karena memakai `SELECT ... FOR UPDATE SKIP LOCKED`.
- `attendance:nightly` meng-enqueue seluruh pegawai aktif untuk H-1 dan hari ini.
- `device:pull-users` meminta daftar pegawai (`DATA QUERY USERINFO`) dari setiap
  device aktif; perintah serupa yang masih menunggu dilewati agar tidak menumpuk.
- `adms:prune` menghapus log request lebih tua dari
  `adms.requestLogRetentionDays` (bawaan 14 hari).

Verifikasi manual:

```bash
cd /var/www/absensi
php spark attendance:calculate --limit=10
php spark attendance:nightly
php spark device:pull-users
php spark adms:prune
```

### Sinkronisasi nama pegawai

Pengaturan `employee_name_sync` (bawaan `1`, tersedia di **Pengaturan → Device**)
mengontrol pemicu otomatis `DATA UPDATE USERINFO` saat nama pegawai berubah.
Bila firmware mesin belum mendukung perintah ini, matikan toggle tersebut;
pegawai tetap dapat dikirim manual per baris atau seluruhnya dari halaman
**Pegawai Mesin**. Hanya device berstatus `active` yang menerima perintah.

Operasional harian:

1. Pastikan `device:pull-users` berjalan agar `device_users` tetap segar.
2. Isi **Nama di mesin** pada form pegawai bila nama printable di mesin harus
   berbeda dari nama lengkap (mis. nama panggilan). Kosongkan untuk memakai
   nama lengkap.
3. Setelah perubahan, cek kolom **Sinkron** di `/devices/users`: `Terkirim`
   berhasil diantrikan, `Berhasil`/`Gagal` berasal dari ack `devicecmd`.
4. Teks perintah terpusat di `DeviceService::userUpdateCommand()`. Bila firmware
   memakai format lain, ubah konstanta/konverter di satu tempat tersebut lalu
   jalankan ulang `composer test`.

### Rotasi log

`/etc/logrotate.d/absensi`:

```text
/var/www/absensi/writable/logs/*.log {
    daily
    missingok
    rotate 14
    compress
    delaycompress
    notifempty
    copytruncate
    su www-data www-data
}
```

---

## 5. Backup dan restore

### Backup harian

Script `/usr/local/bin/absensi-backup.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail

STAMP="$(date +%F-%H%M)"
DEST="/var/backups/absensi"
mkdir -p "$DEST"

mysqldump --single-transaction --routines --triggers \
    --default-character-set=utf8mb4 \
    -u absensi -p"$DB_PASSWORD" absensi \
    | gzip > "$DEST/absensi-$STAMP.sql.gz"

tar -czf "$DEST/env-$STAMP.tar.gz" -C /var/www/absensi .env

find "$DEST" -type f -mtime +14 -delete
```

Simpan `DB_PASSWORD` di environment unit/cron dengan permission ketat (bukan
di dalam script). Jalankan harian pukul 02:00:

```cron
0 2 * * * DB_PASSWORD='...' /usr/local/bin/absensi-backup.sh >> /var/log/absensi-backup.log 2>&1
```

Salin hasil backup ke lokasi di luar server aplikasi (NAS/object storage) dan
uji restore minimal sebulan sekali.

### Prosedur restore

1. Hentikan cron kalkulasi agar tidak menulis selama restore.
2. Buat database baru dan impor:

   ```bash
   mysql -u root -p -e "CREATE DATABASE absensi_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
   gunzip -c absensi-YYYY-MM-DD-HHMM.sql.gz | mysql -u root -p absensi_restore
   ```

3. Verifikasi jumlah baris kunci:

   ```sql
   SELECT COUNT(*) FROM employees;
   SELECT COUNT(*) FROM raw_logs;
   SELECT COUNT(*) FROM attendance_daily;
   SELECT COUNT(*) FROM users;
   ```

4. Arahkan `.env` ke database hasil restore, jalankan `php spark migrate`
   (migrasi yang sudah diterapkan tidak berefek), lalu login sebagai admin dan
   buka Raw Data, Attendance, Summary, serta Dashboard.
5. Bila verifikasi lolos, hentikan aplikasi, ganti nama database lama, dan
   jadikan database hasil restore sebagai database produksi.
6. Nyalakan kembali cron.

---

## 6. Hardening yang sudah diuji

| Butir | Bukti |
| --- | --- |
| Rate limit ADMS per serial | `tests/feature/IclockControllerTest.php::testFilterAppliesRateLimitPerSerialNumber` |
| Batas body 2 MB dan respons `ERROR` tanpa stack trace | `IclockControllerTest`, `tests/unit/AdmsParserTest.php` |
| Header keamanan global | `tests/feature/SecurityHeadersTest.php` |
| Autentikasi API Bearer, scope, IP/CIDR, rate limit, pengecualian CSRF `api/*` | `tests/feature/ApiAuthTest.php`, `tests/unit/ApiResponderTest.php` |
| Provisioning token sekali tampil (`api:create-client`) | `tests/feature/ApiClientCommandTest.php` |
| Integrasi penuh kepegawaian + ecuti, scope, kalkulasi ulang, dan pengamanan tap/baris terkunci | `tests/feature/ApiIntegrationEndToEndTest.php`, `tests/feature/ApiReadEndpointsTest.php`, `tests/feature/ApiLeaveEndpointsTest.php` |
| Retensi `adms_request_logs` | `tests/feature/AdmsPruneTest.php` |
| Push 500 baris ATTLOG < 1 detik | `IclockControllerTest::testPushOfFiveHundredLinesCompletesWithinOneSecond` |
| Dashboard < 2 detik | `tests/feature/DashboardServiceTest.php` dan `DashboardControllerTest.php` |

Jalankan pemeriksaan sebelum rilis:

```bash
composer test
composer analyse
composer fix
```

---

## 7. Pemantauan rutin

- Periksa `writable/logs/` dan `writable/logs/cron.log` setiap hari.
- Pastikan dashboard menampilkan device offline yang tak terduga dan antrian
  kalkulasi tidak terus bertambah.
- Periksa ukuran `adms_request_logs` setelah `adms:prune` berjalan.
- Uji login, unggah CSV, ekspor laporan, dan push mesin setelah setiap deploy.
- Perbarui sertifikat HTTPS (`certbot renew`) dan pantau masa berlaku domain.
