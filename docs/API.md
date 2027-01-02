# API Integrasi Eksternal

Dokumen ini adalah acuan integrasi dua arah antara aplikasi absensi dengan:

1. **Aplikasi kepegawaian** — mengambil data pegawai, Attendance Report, dan Raw Data dengan filter rentang tanggal serta pegawai.
2. **Aplikasi ecuti** — mengirim pengajuan cuti (petugas, tanggal cuti, alasan cuti) agar tercatat sebagai `employee_exceptions` jenis `CUTI` dengan penanda sumber `ecuti`.

Implementasi seluruh kontrak ini telah selesai sesuai `docs/TASKS.md`: **T-043 fondasi autentikasi**, **T-044 baca data & laporan**, **T-045 terima cuti dari ecuti**, dan **T-046 verifikasi integrasi end-to-end**. Semua endpoint pada dokumen ini sudah diterapkan dan diuji.

Untuk uji manual lewat Postman, impor `docs/postman/Absensi-API.postman_collection.json` (berisi request beserta assertion otomatis dan variabel lingkungan); ikuti petunjuk di deskripsi koleksi untuk provisioning token. Untuk contoh kode integrasi dari aplikasi klien **CodeIgniter 3.11** (kepegawaian/ecuti), lihat `docs/API_CLIENT_CI3.md`.

---

## 1. Fondasi dan keamanan (T-043)

| Aspek | Ketentuan |
| ----- | --------- |
| Prefix | `/api/v1` |
| Protokol | HTTPS wajib di produksi; JSON (`application/json; charset=utf-8`), UTF-8 tanpa escape Unicode |
| Autentikasi | Header `Authorization: Bearer <token>` per klien; skema `Bearer` tidak sensitif huruf besar/kecil |
| Penyimpanan token | Database hanya menyimpan `token_hash = hash('sha256', $token)` (`CHAR(64)`, unik); token mentah 64-hex acak hanya dicetak sekali saat provisioning |
| Provisioning | `php spark api:create-client <code> <name> <scopes> [allowedIps] [rateLimitPerMinute]` |
| Otorisasi | Scope per klien: `attendance:read` (baca data/laporan), `leaves:write` (kirim cuti); pada argumen filter route, titik dua scope ditulis sebagai titik karena CI4 memotong argumen pada `:`, misalnya `apiauth:attendance.read` |
| Pembatasan akses | Allowlist IP/CIDR per klien (`allowed_ips`; `NULL`/kosong = semua IP, `*` = semua IP, koma untuk beberapa entri IPv4/IPv6) |
| Rate limit | Jendela tetap 60 detik per `client_id`, bawaan 60 request/menit (`rate_limit_per_minute`); respons ke-lembau+1 = HTTP 429 |
| CSRF | Seluruh `api/*` dikecualikan dari filter CSRF CI4 (mesin dan klien eksternal tidak memiliki token CSRF); pengganti kontrol akses adalah `ApiAuthFilter` (`apiauth`) |
| Identitas klien | Dibaca dari `Services::apiAuthService()->currentClient()` di controller, bukan dari header yang dipercaya mentah |
| Zona waktu | `Asia/Jakarta`; semua tanggal bisnis `Y-m-d` dan datetime lokal tanpa konversi UTC; detik diabaikan pada hitungan menit |

**Tabel `api_clients`** (migration `2026-12-28-000010_CreateApiClientsTable.php`, detail di `docs/DATABASE.md`):

| Kolom | Tipe | Keterangan |
| ----- | ---- | ---------- |
| `id` | `INT UNSIGNED AUTO_INCREMENT` | PK |
| `client_code` | `VARCHAR(40)` | Unik, huruf kecil `2–40` karakter `[a-z0-9_-]`, diawali huruf |
| `name` | `VARCHAR(100)` | Nama tampilan klien |
| `token_hash` | `CHAR(64)` | Unik; SHA-256 dari token mentah |
| `scopes` | `VARCHAR(255)` | Daftar scope dipisah koma, hanya nilai di `ApiAuthService::SUPPORTED_SCOPES` |
| `allowed_ips` | `VARCHAR(255) NULL` | Daftar IP/CIDR dipisah koma atau `*` |
| `rate_limit_per_minute` | `SMALLINT UNSIGNED` | Bawaan `60`; `0` mematikan pembatasan (command `api:create-client` menerima `1–65535`) |
| `is_active` | `TINYINT(1)` | `0` = klien dinonaktifkan (token ditolak 401) |
| `created_at` / `updated_at` | `DATETIME` / `DATETIME NULL` | Audit pembuatan |

### 1.1 Membuat klien API

```bash
php spark api:create-client kepegawaian "Aplikasi Kepegawaian" attendance:read 10.20.0.0/24 60
php spark api:create-client ecuti "Aplikasi Ecuti" leaves:write 203.0.113.10 120
```

Output sukses menampilkan token **hanya sekali**:

```text
Token API (tampil sekali): 3f9c... (64 karakter heksadesimal)
Klien kepegawaian berhasil dibuat. Simpan token di aplikasi klien.
```

Simpan token tersebut di secret manager aplikasi klien (`.env` klien), jangan di-commit dan jangan dicatat ke log. Bila token hilang, buat kredensial baru (rotasi) karena hash lama tidak dapat dibalik. Argumen `allowedIps` dan `rateLimitPerMinute` opsional dengan bawaan `NULL` (semua IP) dan `60`.

### 1.2 Konvensi respons

**Sukses** — `data` selalu ada; `meta` hanya muncul bila tidak kosong (paginasi, rentang, total):

```json
{
  "data": { "client_code": "kepegawaian", "name": "Aplikasi Kepegawaian", "scopes": ["attendance:read"] }
}
```

**Error** — `details` hanya muncul untuk error validasi per field:

```json
{
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "Parameter tidak sah.",
    "details": { "start_date": "Format Y-m-d wajib." }
  }
}
```

| HTTP | `error.code` | Makna |
| ---- | ------------ | ----- |
| 401 | `INVALID_API_TOKEN` | Header Bearer tidak ada/format salah, token tidak dikenal, atau klien nonaktif |
| 403 | `INSUFFICIENT_SCOPE` | Klien tidak memiliki scope yang dibutuhkan route |
| 403 | `IP_NOT_ALLOWED` | IP pemanggil di luar `allowed_ips` |
| 404 | `NOT_FOUND` | Sumber daya yang dirujuk tidak ditemukan (mis. `external_id` saat batal cuti) |
| 405 | `METHOD_NOT_ALLOWED` | Metode HTTP tidak didukung endpoint |
| 422 | `VALIDATION_ERROR` | Parameter wajib/format/rentang, pegawai/jenis cuti, atau tumpang tindih tidak sah (`details` per field) |
| 429 | `RATE_LIMIT_EXCEEDED` | Batas request per menit terlampaui |
| 500 | `INTERNAL_ERROR` | Gangguan internal; detail hanya di log server |

Setiap respons API memuat `X-Content-Type-Options: nosniff` meskipun ditolak oleh filter `before`. Header `secureheaders` lainnya ditambahkan oleh filter global `after` pada respons yang mencapai controller.

### 1.3 Endpoint tersedia: identitas klien

`GET /api/v1/me` — verifikasi token, scope, dan IP saat integrasi disiapkan. Tidak membutuhkan scope tambahan.

```bash
curl -i https://absensi.example.id/api/v1/me \
  -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN"
```

```json
{
  "data": {
    "client_code": "kepegawaian",
    "name": "Aplikasi Kepegawaian",
    "scopes": ["attendance:read"]
  }
}
```

---

## 2. Konvensi data untuk endpoint integrasi

Ketentuan berikut dipakai konsisten oleh T-044 dan T-045 agar klien tidak perlu belajar format berbeda per endpoint.

- **Filter tanggal:** `start_date` dan `end_date` berformat `Y-m-d`, `start_date <= end_date`, rentang maksimal **31 hari** (`App\Domain\Attendance\PeriodRange::MAX_DAYS`, sama dengan laporan web).
- **Filter pegawai:** `employee_nos` (array/`employee_nos[]`, atau nilai tunggal `employee_no`) adalah kunci bisnis yang disarankan untuk semua endpoint baca karena sama dengan yang dipakai ecuti/leaves. `employee_ids` (array ID `employees.id`) dan `pins` (array PIN mesin, khusus Raw Data) tetap didukung untuk kompatibilitas; **jangan menggabungkan** `employee_nos` dengan `employee_ids` atau `pins` dalam satu request (422 `VALIDATION_ERROR`). Bila tidak diisi, semua pegawai dalam batas akses klien dikembalikan. Jika `employee_no` tidak ditemukan, API mengembalikan 422 dengan detail field `employee_nos`.
- **Paginasi:** `page` (mulai 1, bawaan 1) dan `per_page` (bawaan 100, maksimal **500**). `meta` memuat `page`, `per_page`, `total`, `total_pages`.
- **Urutan:** menaik menurut `work_date` lalu `employee_id` untuk laporan; `punch_time DESC, id DESC` untuk Raw Data (konsisten dengan `docs/DECISIONS.md` T-023).
- **Status kehadiran:** `HADIR`, `ALPHA`, `INCOMPLETE`, `LIBUR`, `OFF`, `EXCEPTION`, `PENDING`; keterangan turunan mengikuti `AttendanceDescription` (T-024). Menit (`late_minutes`, `early_leave_minutes`, `work_minutes`, `overtime_minutes`) bilangan bulat.
- **Baca saja / tidak menimpa:** endpoint baca tidak pernah mengubah `raw_logs` (immutable) maupun `attendance_daily` yang `is_locked = 1` atau `is_manual_override = 1`.

---

## 3. Arah 1 — Aplikasi kepegawaian mengambil data (T-044)

Semua endpoint berikut membutuhkan scope `attendance:read` dan hanya menerima `GET`; metode lain menghasilkan `405 METHOD_NOT_ALLOWED`.

| Metode & path | Tujuan | Parameter utama |
| ------------- | ------ | --------------- |
| `GET /api/v1/employees` | Master pegawai aktif/nonaktif | `status` (`active`/`inactive`), `department_id`, `employee_nos[]` (disarankan) / `employee_ids[]`, `page`, `per_page` |
| `GET /api/v1/attendance/report` | Attendance Report harian | `start_date`, `end_date`, `employee_nos[]` (disarankan) / `employee_ids[]`, `department_id`, `status`, `page`, `per_page` |
| `GET /api/v1/raw-data` | Log tap mentah dari `raw_logs` | `start_date`, `end_date`, `employee_nos[]` (disarankan) / `pins[]`, `page`, `per_page` |

### 3.1 Contoh permintaan Attendance Report

```bash
curl -G https://absensi.example.id/api/v1/attendance/report \
  -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN" \
  --data-urlencode "start_date=2026-12-01" \
  --data-urlencode "end_date=2026-12-31" \
  --data-urlencode "employee_ids[]=12" \
  --data-urlencode "employee_ids[]=34" \
  --data-urlencode "per_page=500"
```

Bentuk respons (keterangan mengikuti `AttendanceDescription`, yaitu kosong bila tepat waktu tanpa keterangan tambahan; tampilan web menampilkannya sebagai `-`):

```json
{
  "data": [
    {
      "employee_id": 12,
      "employee_no": "PEG-0012",
      "name": "Nama Pegawai",
      "department_code": "MTR",
      "work_date": "2026-12-01",
      "shift_code": "PAGI",
      "shift_start": "2026-12-01 08:00:00",
      "shift_end": "2026-12-01 16:00:00",
      "first_in": "2026-12-01 08:04:00",
      "last_out": "2026-12-01 16:02:00",
      "punch_count": 2,
      "status": "HADIR",
      "description": "",
      "exception_type_code": null,
      "late_minutes": 0,
      "early_leave_minutes": 0,
      "work_minutes": 478,
      "overtime_minutes": 0,
      "is_manual_override": 0,
      "is_locked": 0
    }
  ],
  "meta": { "page": 1, "per_page": 500, "total": 62, "total_pages": 1 }
}
```

### 3.2 Contoh permintaan Raw Data

```bash
curl -G https://absensi.example.id/api/v1/raw-data \
  -H "Authorization: Bearer $API_TOKEN_KEPEGAWAIAN" \
  --data-urlencode "start_date=2026-12-01" \
  --data-urlencode "end_date=2026-12-01" \
  --data-urlencode "pins[]=1001" \
  --data-urlencode "per_page=500"
```

```json
{
  "data": [
    {
      "id": 91021,
      "pin": "1001",
      "employee_id": 12,
      "employee_no": "PEG-0012",
      "name": "Nama Pegawai",
      "punch_time": "2026-12-01 08:04:00",
      "status_code": 0,
      "verify_type": 1,
      "work_code": null,
      "device_serial_number": "SN001"
    }
  ],
  "meta": { "page": 1, "per_page": 500, "total": 2, "total_pages": 1 }
}
```

---

## 4. Arah 2 — Aplikasi ecuti mengirim cuti (T-045)

Endpoint berikut membutuhkan scope `leaves:write`. Cuti masuk ke `employee_exceptions` dengan `exception_types.code = 'CUTI'`, `status = 'approved'`, dan kolom sumber `source = 'ecuti'` serta `external_id` untuk idempotensi (asumsi T-045 telah dikonfirmasi, lihat `docs/DECISIONS.md`).

### 4.1 Kirim / perbarui cuti

`POST /api/v1/leaves`

| Field | Wajib | Format / aturan |
| ----- | ----- | --------------- |
| `external_id` | Ya | ID unik pengajuan di ecuti (`VARCHAR(64)`); dipakai kunci idempotensi |
| `employee_no` | Ya | `employees.employee_no` (kunci pegawai yang disepakati) |
| `start_date` | Ya | `Y-m-d` |
| `end_date` | Ya | `Y-m-d`, `>= start_date` |
| `start_time` | Tidak | `H:i`, hanya sah bila `start_date = end_date` (izin parsial) |
| `end_time` | Tidak | `H:i`, wajib bila `start_time` diisi dan `end_time > start_time` |
| `reason` | Ya | Alasan cuti, maksimal 255 karakter |
| `leave_type` | Tidak | Dipetakan ke `exception_types.code` (`CUTI` bawaan) |

```bash
curl -X POST https://absensi.example.id/api/v1/leaves \
  -H "Authorization: Bearer $API_TOKEN_ECUTI" \
  -H "Content-Type: application/json" \
  -d '{
    "external_id": "ECUTI-2026-00123",
    "employee_no": "PEG-0012",
    "start_date": "2026-12-21",
    "end_date": "2026-12-23",
    "reason": "Cuti tahunan"
  }'
```

Respons sukses (`201 Created` untuk baru, `200 OK` untuk pembaruan idempoten). Pengiriman ulang dengan `external_id` yang sama memperbarui baris yang ada (termasuk mengaktifkan kembali cuti yang pernah dibatalkan); tumpang tindih dengan exception approved lain milik pegawai yang sama ditolak 422 pada `start_date`:

```json
{
  "data": {
    "id": 4821,
    "external_id": "ECUTI-2026-00123",
    "employee_id": 12,
    "exception_type_code": "CUTI",
    "start_date": "2026-12-21",
    "end_date": "2026-12-23",
    "reason": "Cuti tahunan",
    "status": "approved",
    "source": "ecuti"
  }
}
```

Efek samping yang diwajibkan: setiap perubahan (tambah/ubah/batal) mengantrekan pasangan `(employee_id, work_date)` yang terdampak ke `calculation_queue` alasan `exception` agar `attendance_daily` dihitung ulang asinkron; aplikasi tidak pernah menulis `attendance_daily` `is_locked = 1` atau `is_manual_override = 1` langsung.

### 4.2 Batalkan cuti

`POST /api/v1/leaves/cancel`

```bash
curl -X POST https://absensi.example.id/api/v1/leaves/cancel \
  -H "Authorization: Bearer $API_TOKEN_ECUTI" \
  -H "Content-Type: application/json" \
  -d '{"external_id": "ECUTI-2026-00123"}'
```

Respons: `{"data": {"external_id": "ECUTI-2026-00123", "status": "rejected"}}` (status batal dipetakan ke `rejected`, lalu hari terdampak di-enqueue ulang). Pembatalan berulang idempoten (200), sedangkan `external_id` yang tidak ditemukan menghasilkan `404 NOT_FOUND`.

---

## 5. Rencana task integrasi

| Task | Lingkup | Status |
| ---- | ------- | ------ |
| T-043 | Tabel `api_clients`, `ApiAuthFilter` (Bearer, hash SHA-256, scope, IP/CIDR, rate limit), pengecualian CSRF `api/*`, `ApiResponder`, `GET /api/v1/me`, command `api:create-client` | Selesai |
| T-044 | Endpoint baca `employees`, `attendance/report`, `raw-data` dengan filter tanggal/pegawai, paginasi, scope `attendance:read` | Selesai |
| T-045 | Endpoint `leaves` dan `leaves/cancel` dari ecuti ke `employee_exceptions` (`source = 'ecuti'`, `external_id`), enqueue ulang, scope `leaves:write` | Selesai |
| T-046 | Uji integrasi end-to-end, dokumentasi final, dan verifikasi `composer test && composer analyse && composer fix` | Selesai |

Asumsi untuk T-045 yang **telah dikonfirmasi pemilik proyek pada 2026-12-29** (dicatat pula di `docs/DECISIONS.md`): (1) cuti dari ecuti langsung berstatus `approved`; (2) kunci pegawai memakai `employee_no`; (3) pembatalan memakai endpoint `cancel` dengan status `rejected` + enqueue ulang; (4) penambahan kolom `source` dan `external_id` pada `employee_exceptions`.

### 5.1 Verifikasi integrasi end-to-end (T-046)

Rantai penuh diuji di `tests/feature/ApiIntegrationEndToEndTest.php`: provisioning dua klien lewat `api:create-client` → `GET /api/v1/me` → baca `/employees`, `/attendance/report`, `/raw-data` → kirim/ubah/batal cuti ecuti → pemrosesan `calculation_queue` oleh `CalculationService::processBatch()` → baca ulang Attendance Report oleh kepegawaian. Pemeriksaan mencakup pemisahan scope, status `EXCEPTION`/keterangan `Cuti` saat cuti aktif, kembalinya status `HADIR` setelah batal, serta jaminan `raw_logs` dan baris `attendance_daily` `is_locked = 1` tidak berubah.
