Aturan umum: MySQL 8, InnoDB, `utf8mb4` (buat database dengan `CHARACTER SET utf8mb4`). Semua tabel kecuali yang disebut lain memiliki `created_at DATETIME NOT NULL` dan `updated_at DATETIME NULL` yang diisi otomatis oleh Model CI4 (`useTimestamps`) — tidak ditulis ulang di DDL. Implementasikan sebagai migration CI4 berurutan sesuai urutan di bawah; DDL ini adalah acuan struktur, bukan file yang dijalankan langsung. Tidak ada `ON DELETE CASCADE` kecuali disebut; data master dinonaktifkan, bukan dihapus.

```sql
-- ===== Organisasi dan akses =====
CREATE TABLE departments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id INT UNSIGNED NULL,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(100) NOT NULL,
  head_employee_id INT UNSIGNED NULL,          -- FK ditambahkan di akhir (sirkular dengan employees)
  UNIQUE KEY uq_departments_code (code),
  CONSTRAINT fk_departments_parent FOREIGN KEY (parent_id) REFERENCES departments (id)
);

CREATE TABLE employees (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_no VARCHAR(30) NOT NULL,
  pin VARCHAR(20) NOT NULL,                    -- ID pegawai di mesin absensi
  nik VARCHAR(20) NULL,
  name VARCHAR(150) NOT NULL,
  device_name VARCHAR(150) NULL,               -- nama alternatif yang dikirim ke mesin (T-031/T-034)
  department_id INT UNSIGNED NOT NULL,
  position VARCHAR(100) NULL,
  join_date DATE NULL,
  resign_date DATE NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  UNIQUE KEY uq_employees_no (employee_no),
  UNIQUE KEY uq_employees_pin (pin),
  KEY idx_employees_department (department_id),
  CONSTRAINT fk_employees_department FOREIGN KEY (department_id) REFERENCES departments (id)
);

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0, -- 1 = wajib ganti password pada login pertama
  name VARCHAR(100) NOT NULL,
  role ENUM('admin','hr','supervisor') NOT NULL,
  department_id INT UNSIGNED NULL,             -- wajib terisi untuk supervisor
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  UNIQUE KEY uq_users_username (username),
  CONSTRAINT fk_users_department FOREIGN KEY (department_id) REFERENCES departments (id)
);

CREATE TABLE api_clients (                     -- kredensial API eksternal (T-043)
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_code VARCHAR(40) NOT NULL,
  name VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL,                -- hash('sha256', token acak 64-hex); token mentah tidak disimpan
  scopes VARCHAR(255) NOT NULL,                -- daftar scope dipisah koma: attendance:read, leaves:write
  allowed_ips VARCHAR(255) NULL,               -- NULL/kosong = semua IP; '*' = semua; IP/CIDR dipisah koma
  rate_limit_per_minute SMALLINT UNSIGNED NOT NULL DEFAULT 60, -- 0 = tanpa batas
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_api_clients_code (client_code),
  UNIQUE KEY uq_api_clients_token_hash (token_hash)
);

-- ===== Device dan log =====
CREATE TABLE devices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  serial_number VARCHAR(50) NOT NULL,
  name VARCHAR(100) NOT NULL,
  location VARCHAR(150) NULL,
  ip_address VARCHAR(45) NULL,
  timezone VARCHAR(50) NOT NULL DEFAULT 'Asia/Jakarta',
  firmware VARCHAR(50) NULL,
  push_version VARCHAR(20) NULL,
  last_seen_at DATETIME NULL,
  last_attlog_stamp VARCHAR(30) NULL,
  last_operlog_stamp VARCHAR(30) NULL,
  status ENUM('pending','active','disabled') NOT NULL DEFAULT 'pending',
  UNIQUE KEY uq_devices_serial (serial_number)
);

CREATE TABLE device_commands (                  -- antrian perintah server -> mesin
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  command_text VARCHAR(500) NOT NULL,
  status ENUM('pending','sent','done','failed') NOT NULL DEFAULT 'pending',
  return_code INT NULL,
  sent_at DATETIME NULL,
  acked_at DATETIME NULL,
  KEY idx_device_commands_pick (device_id, status, id),
  CONSTRAINT fk_device_commands_device FOREIGN KEY (device_id) REFERENCES devices (id)
);

CREATE TABLE device_users (                    -- snapshot pengguna mesin (T-031)
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  pin VARCHAR(20) NOT NULL,                    -- PIN/User ID di mesin
  name VARCHAR(150) NULL,                      -- nama panggilan yang dikirim mesin
  privilege SMALLINT NULL,                     -- kolom Pri bila ada
  employee_id INT UNSIGNED NULL,               -- hasil pemetaan/auto-link
  last_command_id BIGINT UNSIGNED NULL,        -- perintah DATA UPDATE USERINFO terakhir
  push_status ENUM('none','queued','done','failed') NOT NULL DEFAULT 'none',
  first_seen_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL,
  UNIQUE KEY uq_device_users_device_pin (device_id, pin),
  KEY idx_device_users_pin (pin),
  KEY idx_device_users_employee (employee_id),
  KEY idx_device_users_push_status (push_status),
  CONSTRAINT fk_device_users_device FOREIGN KEY (device_id) REFERENCES devices (id),
  CONSTRAINT fk_device_users_employee FOREIGN KEY (employee_id) REFERENCES employees (id),
  CONSTRAINT fk_device_users_last_command FOREIGN KEY (last_command_id) REFERENCES device_commands (id)
);

CREATE TABLE adms_request_logs (                -- debug payload; hanya created_at; retensi 14 hari
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  serial_number VARCHAR(50) NOT NULL,
  method VARCHAR(10) NOT NULL,
  path VARCHAR(100) NOT NULL,
  query_string VARCHAR(500) NULL,
  body MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_adms_logs_created (created_at)
);

CREATE TABLE raw_logs (                         -- IMMUTABLE; hanya received_at
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  pin VARCHAR(20) NOT NULL,
  punch_time DATETIME NOT NULL,                -- waktu lokal mesin, tanpa konversi zona
  status_code SMALLINT NULL,
  verify_type SMALLINT NULL,
  work_code VARCHAR(20) NULL,
  raw_line VARCHAR(255) NOT NULL,
  employee_id INT UNSIGNED NULL,               -- hasil pemetaan PIN; NULL = belum terdaftar
  received_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  UNIQUE KEY uq_raw_logs_dedup (device_id, pin, punch_time),
  KEY idx_raw_logs_employee_time (employee_id, punch_time),
  KEY idx_raw_logs_pin_time (pin, punch_time),
  KEY idx_raw_logs_processed (processed_at),
  CONSTRAINT fk_raw_logs_device FOREIGN KEY (device_id) REFERENCES devices (id),
  CONSTRAINT fk_raw_logs_employee FOREIGN KEY (employee_id) REFERENCES employees (id)
);

-- ===== Master data =====
CREATE TABLE holidays (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  holiday_date DATE NOT NULL,
  name VARCHAR(150) NOT NULL,
  type ENUM('national','joint_leave','company') NOT NULL,
  department_id INT UNSIGNED NULL,             -- NULL = berlaku untuk semua departemen
  scope_key INT UNSIGNED GENERATED ALWAYS AS (IFNULL(department_id, 0)) STORED,
  UNIQUE KEY uq_holidays_date_scope (holiday_date, scope_key),
  CONSTRAINT fk_holidays_department FOREIGN KEY (department_id) REFERENCES departments (id)
);

CREATE TABLE shifts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(100) NOT NULL,
  color VARCHAR(7) NULL DEFAULT '#0d6efd', -- warna penanda grid jadwal (#RRGGBB)
  default_days VARCHAR(7) NULL,            -- digit ISO-8601 terurut unik, mis. 12345 = Sen–Jum
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  is_overnight TINYINT(1) NOT NULL DEFAULT 0,  -- 1 bila jam pulang jatuh di hari berikutnya
  checkin_open_before_min SMALLINT UNSIGNED NOT NULL DEFAULT 180,
  checkout_close_after_min SMALLINT UNSIGNED NOT NULL DEFAULT 360,
  late_tolerance_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  early_leave_tolerance_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  break_start TIME NULL,
  break_duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  min_work_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  overtime_min_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  overtime_step_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_shifts_code (code)
);

CREATE TABLE exception_types (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(100) NOT NULL,
  counts_as_present TINYINT(1) NOT NULL DEFAULT 0,
  is_paid TINYINT(1) NOT NULL DEFAULT 1,
  requires_attachment TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_exception_types_code (code)
);

CREATE TABLE employee_exceptions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  exception_type_id INT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  start_time TIME NULL,                        -- NULL = seharian; terisi = izin parsial (hanya jika start_date = end_date)
  end_time TIME NULL,
  reason VARCHAR(255) NULL,
  source VARCHAR(30) NULL DEFAULT NULL,           -- 'ecuti' untuk cuti dari aplikasi ecuti; NULL = pengajuan web
  external_id VARCHAR(64) NULL DEFAULT NULL,      -- ID unik pengajuan di ecuti; kunci idempotensi
  attachment_path VARCHAR(255) NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  UNIQUE KEY uq_exceptions_source_external (source, external_id),
  KEY idx_exceptions_employee_dates (employee_id, start_date, end_date),
  CONSTRAINT fk_exceptions_employee FOREIGN KEY (employee_id) REFERENCES employees (id),
  CONSTRAINT fk_exceptions_type FOREIGN KEY (exception_type_id) REFERENCES exception_types (id),
  CONSTRAINT fk_exceptions_approver FOREIGN KEY (approved_by) REFERENCES users (id)
);

-- ===== Jadwal =====
CREATE TABLE schedules (                        -- hasil akhir per pegawai per hari
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  shift_id INT UNSIGNED NULL,                  -- NULL = hari off
  override_holiday TINYINT(1) NOT NULL DEFAULT 0, -- 1 = tetap bekerja walau tanggal merah
  source ENUM('manual','pattern','import') NOT NULL DEFAULT 'manual',
  UNIQUE KEY uq_schedules_employee_date (employee_id, work_date),
  KEY idx_schedules_date (work_date),
  CONSTRAINT fk_schedules_employee FOREIGN KEY (employee_id) REFERENCES employees (id),
  CONSTRAINT fk_schedules_shift FOREIGN KEY (shift_id) REFERENCES shifts (id)
);

CREATE TABLE schedule_patterns (                -- pola mingguan/rotasi; generator mengisi tabel schedules
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,                -- untuk pola mingguan wajib hari Senin
  effective_to DATE NULL,
  cycle_days TINYINT UNSIGNED NOT NULL,        -- 7 = mingguan; selain itu = rotasi
  CONSTRAINT fk_patterns_employee FOREIGN KEY (employee_id) REFERENCES employees (id)
);

CREATE TABLE schedule_pattern_days (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pattern_id INT UNSIGNED NOT NULL,
  day_index TINYINT UNSIGNED NOT NULL,         -- 0-based: indeks = (tanggal - effective_from) mod cycle_days
  shift_id INT UNSIGNED NULL,                  -- NULL = off
  UNIQUE KEY uq_pattern_day (pattern_id, day_index),
  CONSTRAINT fk_pattern_days_pattern FOREIGN KEY (pattern_id) REFERENCES schedule_patterns (id) ON DELETE CASCADE,
  CONSTRAINT fk_pattern_days_shift FOREIGN KEY (shift_id) REFERENCES shifts (id)
);

-- ===== Hasil kalkulasi =====
CREATE TABLE attendance_daily (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  shift_id INT UNSIGNED NULL,
  shift_start DATETIME NULL,                   -- snapshot jam resmi: histori tidak berubah bila shift diedit
  shift_end DATETIME NULL,
  first_in DATETIME NULL,
  last_out DATETIME NULL,
  punch_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('HADIR','ALPHA','INCOMPLETE','LIBUR','OFF','EXCEPTION','PENDING') NOT NULL,
  exception_type_id INT UNSIGNED NULL,
  late_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  early_leave_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  work_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  is_manual_override TINYINT(1) NOT NULL DEFAULT 0,
  manual_note VARCHAR(255) NULL,
  is_locked TINYINT(1) NOT NULL DEFAULT 0,
  calculated_at DATETIME NOT NULL,
  UNIQUE KEY uq_attendance_employee_date (employee_id, work_date),
  KEY idx_attendance_date_status (work_date, status),
  CONSTRAINT fk_attendance_employee FOREIGN KEY (employee_id) REFERENCES employees (id),
  CONSTRAINT fk_attendance_shift FOREIGN KEY (shift_id) REFERENCES shifts (id),
  CONSTRAINT fk_attendance_exception FOREIGN KEY (exception_type_id) REFERENCES exception_types (id)
);

CREATE TABLE calculation_queue (                -- hanya created_at
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  reason VARCHAR(30) NOT NULL,                 -- raw_log | schedule | holiday | exception | shift | manual | nightly
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_queue_employee_date (employee_id, work_date),
  CONSTRAINT fk_queue_employee FOREIGN KEY (employee_id) REFERENCES employees (id)
);

CREATE TABLE calculation_runs (                 -- audit eksekusi kalkulasi manual/terjadwal
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  triggered_by VARCHAR(50) NOT NULL,           -- username atau 'cron'
  status ENUM('running','success','failed') NOT NULL DEFAULT 'running',
  stats_json JSON NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL
);

CREATE TABLE payroll_periods (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  locked_at DATETIME NULL,
  locked_by INT UNSIGNED NULL,
  UNIQUE KEY uq_payroll_period (period_start, period_end),
  CONSTRAINT fk_payroll_locked_by FOREIGN KEY (locked_by) REFERENCES users (id)
);

-- ===== Pendukung =====
CREATE TABLE settings (                         -- hanya updated_at
  setting_key VARCHAR(60) PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL,
  description VARCHAR(255) NULL,
  updated_at DATETIME NULL
);

CREATE TABLE audit_logs (                       -- hanya created_at
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  action VARCHAR(50) NOT NULL,
  entity VARCHAR(50) NOT NULL,
  entity_id VARCHAR(50) NULL,
  old_values JSON NULL,
  new_values JSON NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_audit_entity (entity, entity_id),
  KEY idx_audit_created (created_at)
);

ALTER TABLE departments
  ADD CONSTRAINT fk_departments_head FOREIGN KEY (head_employee_id) REFERENCES employees (id);
```

**Seeder awal**

| Tabel             | Isi                                                                                                                                                                                                                           |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `exception_types` | `SAKIT` (counts_as_present 0, paid 1, lampiran wajib), `IZIN` (0, unpaid 0), `CUTI` (0, paid 1), `DINAS` (Dinas Luar: counts_as_present 1, paid 1)                                                                            |
| `settings`        | `late_mode=from_start`, `single_punch_as_absent=0`, `alpha_grace_minutes=120`, `punch_dedupe_minutes=5`, `offday_overtime_min_min=30`, `offday_overtime_step_min=30`, `adms_auto_register=1`, `employee_name_sync=1`, `company_timezone=Asia/Jakarta` |
| `users`           | Satu akun `admin`; username dan password awal dari `.env` (`ADMIN_USERNAME`, `ADMIN_PASSWORD`), wajib diganti saat login pertama                                                                                              |

**Aturan integritas:** `raw_logs` tidak pernah di-UPDATE kecuali kolom `employee_id` dan `processed_at`, dan tidak pernah di-DELETE. Pegawai, shift, dan jenis exception yang sudah dipakai hanya boleh dinonaktifkan.

**Sinkronisasi nama pegawai (T-034):** `employees.device_name` bila terisi menggantikan `employees.name` sebagai nama yang dikirim ke mesin. Setiap antrian `DATA UPDATE USERINFO` menulis `device_users.last_command_id` dan `push_status='queued'`; ack `devicecmd` dengan `Return=0` mengubahnya menjadi `done`, selain itu `failed`. Baris pada device `pending`/`disabled` dan baris tanpa `employee_id` tidak pernah diantrikan. `settings.employee_name_sync = 0` mematikan pemicu otomatis saat nama pegawai berubah, tetapi aksi manual tetap tersedia.

---
