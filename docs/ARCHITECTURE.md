### 3.1 Gambaran umum

```text
Klien API ──HTTPS (Bearer)──► ApiAuthFilter ──► Api\*Controller ──► Service ──┬──► laporan / master (baca)
                                                                              └──► employee_exceptions (cuti ecuti) ──► calculation_queue
Mesin Absen ──HTTP (ADMS)──► IclockController ──► AdmsService ──► raw_logs
                                                        │
                                    calculation_queue (employee_id, work_date)
                                                        │  spark attendance:calculate (cron, tiap menit)
                                                        ▼
   schedules + shifts + holidays + employee_exceptions ──► DayContextBuilder
                                                        │
                                                        ▼
                     PunchResolver ──► AttendanceCalculator ──► attendance_daily
                                                                        │
                   Raw Data ◄── raw_logs            Attendance Report ◄┤
                                                       Summary Report ◄──┘
```

Prinsip: endpoint ADMS dan API eksternal hanya menerima/menyajikan data dan membalas cepat; semua perhitungan berjalan asinkron lewat antrian berbasis database (tanpa Redis). Sinkronisasi pegawai bersifat dua arah: mesin mengirim `USERINFO` yang disimpan sebagai `device_users` (T-031), aplikasi mengirim balik nama lewat antrian `device_commands` `DATA UPDATE USERINFO` yang diambil mesin pada `getrequest` (T-034). Kedua arah tidak pernah menimpa `employees.pin`; pemetaan memakai PIN sebagai kunci. Integrasi API eksternal (T-043..T-046) memakai token Bearer per klien, scope, allowlist IP/CIDR, dan rate limit, dengan kontrak detail di `docs/API.md`.

### 3.2 Layer dan aturan dependensi

| Layer              | Folder                           | Tanggung jawab                                                                  | Boleh bergantung pada     |
| ------------------ | -------------------------------- | ------------------------------------------------------------------------------- | ------------------------- |
| Controller         | `app/Controllers`                | Terima request, validasi input, panggil Service, kembalikan view/response       | Service                   |
| Service            | `app/Services`                   | Use-case dan orkestrasi (transaksi, antrian, audit)                             | Repository, Domain, Model |
| Domain             | `app/Domain`                     | Aturan bisnis murni (PHP biasa, **tanpa dependensi CI4/DB**)                    | Hanya PHP standar         |
| Repository / Model | `app/Repositories`, `app/Models` | Akses data; Model untuk CRUD sederhana, Repository untuk query kompleks/laporan | Database                  |

Aliran dependensi searah: Controller → Service → (Domain, Repository). Domain tidak boleh meng-import kelas CI4. Ini membuat kalkulasi bisa dites tanpa database.

### 3.3 Struktur folder

```text
absensi/
├── AGENTS.md
├── docs/                         # semua dokumen paket ini + DECISIONS.md
├── app/
│   ├── Commands/                 # spark: AttendanceCalculate, AttendanceNightly, ScheduleGenerate, DevicePullUsers, AdmsPrune, ApiCreateClient
│   ├── Config/                   # Routes, Filters, Services (+ Attendance.php: default Policy)
│   ├── Controllers/
│   │   ├── Adms/IclockController.php
│   │   ├── Api/                  # BaseApiController, ClientController (T-043); laporan & cuti menyusul
│   │   ├── DeviceUserController.php  # halaman Pegawai Mesin (admin)
│   │   ├── Master/               # Department, Employee, Holiday, Shift, Exception
│   │   ├── Process/              # Schedule, Calculate
│   │   └── Report/               # RawData, Attendance, Summary
│   ├── Domain/Api/               # ApiAuthResult (T-043)
│   ├── Domain/Attendance/        # Enum, value object, PunchResolver, AttendanceCalculator
│   ├── Domain/Device/            # DeviceStatus, DeviceUserPushStatus, DeviceUserCreateResult
│   ├── Filters/                  # AuthFilter, RoleFilter, AdmsDeviceFilter, ApiAuthFilter
│   ├── Libraries/Adms/           # AdmsParser, AdmsResponseBuilder, DeviceUserParser
│   ├── Libraries/Api/            # ApiResponder (envelope JSON API)
│   ├── Libraries/Spreadsheet/    # SimpleXlsx (baca/tulis .xlsx via ZipArchive + DOMXPath, tanpa paket eksternal)
│   ├── Libraries/Schedule/       # DTO internal impor jadwal (ScheduleImportPayload)
│   ├── Models/
│   ├── Repositories/
│   ├── Services/                 # AdmsService, ApiAuthService, DeviceUserService, EmployeeNameSyncService, UserService, ScheduleService, CalculationService, ReportService
│   ├── Views/
│   └── Database/{Migrations,Seeds}
├── tests/{unit,feature,_support/adms}
└── writable/
```

### 3.4 Pemrosesan asinkron dan deployment

**Antrian kalkulasi.** Tabel `calculation_queue` berisi pasangan unik (`employee_id`, `work_date`). Siapa pun yang mengubah data yang memengaruhi hasil (log baru, jadwal, libur, exception, shift, termasuk impor jadwal Excel) cukup memanggil `CalculationService::enqueue()`/`enqueueMany()`, yang melakukan upsert sehingga pasangan yang sama tidak menumpuk. Worker `php spark attendance:calculate` mengambil satu batch (mis. 200 pasangan), menghitung, menulis `attendance_daily`, lalu menghapus pasangan dari antrian. Worker harus idempoten dan aman dijalankan bersamaan (gunakan `SELECT ... FOR UPDATE SKIP LOCKED` pada MySQL 8 saat mengambil batch).

Pemrosesan antrian juga dapat dipicu langsung dari UI tanpa terminal: `POST /calculate/process` (admin/HR, CSRF) memanggil `CalculateService::processQueue()` → `CalculationService::processBatch()` untuk satu batch global per request. JavaScript di halaman Calculate memanggil endpoint tersebut berulang (otomatis setelah **Hitung Ulang** melalui parameter `autoprocess=1`, atau manual lewat tombol **Proses Antrian Sekarang**) hingga `done=true`, menampilkan progress bar dan ringkasan hasil. Karena token CSRF diregenerasi setiap POST, tiap respons JSON menyertakan `csrf_hash` terbaru yang wajib dipakai ulang oleh request berikutnya. Aturan keamanan data tetap berlaku baik dipicu UI maupun cron: `attendance_daily` dengan `is_locked=1` atau `is_manual_override=1` tidak ditimpa otomatis, `raw_logs` tidak pernah diubah, dan tiap batch tercatat di `calculation_runs` dengan `triggered_by` sesuai pemicu.

**Impor jadwal Excel (sinkron).** `ScheduleController::template()` dan `ScheduleController::import()` (admin/HR) didelegasikan ke `ScheduleService::buildImportTemplate()` dan `ScheduleService::importExcel()`. Kedua method berinteraksi dengan berkas `.xlsx` lewat `App\Libraries\Spreadsheet\SimpleXlsx` (baca sheet pertama via `xl/workbook.xml` + relasi, tulis multi-sheet dengan `inlineStr`, anti-XXE dan batas ukuran entri XML). Impor bersifat sinkron di dalam satu transaksi DB untuk baris yang lolos validasi: hanya tabel `schedules` yang di-upsert dan pasangan berubah dimasukkan ke `calculation_queue` (alasan `schedule`); perhitungan `attendance_daily` tetap berjalan asinkron lewat antrian di atas.

**Antrian perintah mesin.** `DeviceService::insertCommand()` menyimpan teks perintah ke `device_commands`; `IclockController::getRequest()` mengambil yang tertua, menandai `sent`, dan membalas `C:<id>:<perintah>`. Balasan `devicecmd` mengubah status menjadi `done`/`failed`. Untuk update nama, `EmployeeNameSyncService` memilih baris `device_users` pada device aktif dengan PIN yang sama, memakai `employees.device_name` bila diisi jika tidak `employees.name`, lalu menulis `last_command_id` dan `push_status='queued'`. `AdmsService` meneruskan ack ke `DeviceUserService::markPushResult()` sehingga status per baris mengikuti hasil perintah. Teks perintah terpusat di `DeviceService::userUpdateCommand()`; `AdmsResponseBuilder` hanya membuang CR/LF agar TAB format tetap sampai ke mesin. Pemicu otomatis dibaca dari `settings.employee_name_sync` lewat `SettingRepository`, sedangkan aksi manual memanggil service yang sama dari `DeviceUserController`.

**API integrasi eksternal (T-043..T-046).** Group `/api/v1` dikecualikan dari CSRF web dan login sesi, serta dilindungi filter `apiauth` (`ApiAuthFilter`) yang mendelegasikan pengecekan ke `ApiAuthService`: token Bearer dicocokkan sebagai `hash('sha256', $token)` terhadap `api_clients.token_hash` (indeks unik), lalu scope, allowlist IP/CIDR, dan rate limit per klien. `ApiResponder` menyatukan envelope `data`/`meta` dan `error` (termasuk header `X-Content-Type-Options: nosniff` pada penolakan awal). Command `php spark api:create-client` mencetak token acak sekali; database hanya menyimpan hash-nya. Pembacaan laporan (T-044) didelegasikan ke repository laporan yang sudah ada, sedangkan cuti dari ecuti (T-045) ditulis ke `employee_exceptions` lewat Service lalu mengantrekan hari terdampak ke `calculation_queue` — tidak pernah menimpa `attendance_daily` terkunci/manual override. Kontrak lengkap ada di `docs/API.md`.

**Cron (Ubuntu).** Jalankan sebagai user web server:

```text
* * * * *  cd /var/www/absensi && php spark attendance:calculate >> writable/logs/cron.log 2>&1
10 0 * * * cd /var/www/absensi && php spark attendance:nightly  >> writable/logs/cron.log 2>&1
15 2 * * * cd /var/www/absensi && php spark device:pull-users    >> writable/logs/cron.log 2>&1
30 3 * * 0 cd /var/www/absensi && php spark adms:prune          >> writable/logs/cron.log 2>&1
```

- `attendance:nightly`: meng-enqueue seluruh pegawai aktif untuk H-1 dan hari ini (menangkap ALPHA dan log yang terlambat sinkron).
- `device:pull-users`: mengantrikan `DATA QUERY USERINFO` ke device aktif; perintah serupa yang masih `pending`/`sent` dilewati agar tidak menumpuk.
- `adms:prune`: menghapus `adms_request_logs` yang lebih tua dari `adms.requestLogRetentionDays` (bawaan 14 hari; nilai 0 mematikan pembersihan). Batas retensi dibaca dari `Config\Adms` agar operator dapat menyesuaikannya lewat `.env`.

**Apache.** `DocumentRoot` mengarah ke `.../absensi/public`; folder `app`, `writable`, `.env`, dan `vendor` tidak boleh terjangkau dari web. Aktifkan HTTPS untuk aplikasi web. Endpoint ADMS umumnya HTTP polos dari mesin: batasi akses `/iclock/*` ke IP mesin (firewall atau `Require ip`) atau lewat VPN.

**Header keamanan.** Filter `secureheaders` aktif secara global sehingga setiap respons memuat `X-Frame-Options`, `X-Content-Type-Options`, `X-Download-Options`, `X-Permitted-Cross-Domain-Policies`, dan `Referrer-Policy`. HSTS ditambahkan pada vhost HTTPS. Content-Security-Policy belum diaktifkan karena layout memuat Bootstrap dari CDN; bila kebijakan internal mewajibkan CSP, aset Bootstrap perlu divendorkan lebih dulu agar `script-src`/`style-src` dapat dibatasi ke `'self'`.

**Cadangan.** `mysqldump --single-transaction` harian ke lokasi di luar server aplikasi; uji restore secara berkala.

**Dokumen operasional.** Langkah lengkap vhost Apache, cron, backup, restore, dan checklist keamanan ada di `docs/DEPLOY.md`.

---
