Kerjakan berurutan. Setiap task berdiri sendiri: baca dokumen acuannya, penuhi acceptance criteria, lalu jalankan Definition of Done (AGENTS §1.8). Centang task di file ini setelah selesai.

### Fase 0 — Fondasi

- [x] **T-001 Bootstrap proyek.** Acuan: AGENTS §1.2, ARCHITECTURE §3.3. Buat proyek CI4, set timezone `Asia/Jakarta`, struktur folder §3.3 (folder kosong diberi `.gitkeep`), `.env.example`, script Composer (`test`, `analyse`, `fix`), konfigurasi PHPStan level 6 dan PHP-CS-Fixer PSR-12, serta `docs/DECISIONS.md`. _Acceptance:_ ketiga script berjalan (boleh 0 tes); halaman awal tampil; `.env` ada di `.gitignore`; versi PHP sesuai server.
- [x] **T-002 Migration dan seeder.** Acuan: DATABASE (seluruh bagian). Buat migration sesuai urutan dan seeder awal. _Acceptance:_ `migrate` dan `migrate:rollback` sukses di database kosong; seeder mengisi `exception_types`, `settings`, dan admin; tes memverifikasi unique key `raw_logs` dan `schedules`.
- [x] **T-003 Autentikasi dan RBAC.** Login/logout, `AuthFilter`, `RoleFilter`, pembatasan percobaan login (5 kali/15 menit), ganti password wajib untuk admin awal. _Acceptance:_ akses tanpa login diarahkan ke login; role tak berhak mendapat 403; ada tes filter.
- [x] **T-004 Layout dasar UI.** Template Bootstrap 5 (menu sesuai UI_REPORTS §7.1), flash message, komponen tabel dan paginasi, helper format tanggal/durasi. _Acceptance:_ semua halaman memakai layout yang sama; menu tampil sesuai role.

### Fase 1 — Device dan ADMS

- [x] **T-005 AdmsParser dan AdmsResponseBuilder.** Acuan: ADMS §5.4, REFERENCE_CODE. Class murni dengan tes berbasis fixture. _Acceptance:_ kasus valid, baris rusak, tanggal tidak valid (2026-02-31), baris kosong, serta pemisah baris CRLF dan LF lulus.
- [x] **T-006 Endpoint ADMS.** Acuan: ADMS §5.2–§5.6. Controller tipis, `AdmsService`, `AdmsDeviceFilter`, pengecualian CSRF untuk `iclock/*`. _Acceptance:_ seluruh skenario §5.7 lulus; setiap request tercatat di `adms_request_logs`; push ulang tidak menambah baris `raw_logs`.
- [x] **T-007 Manajemen device (UI).** List, detail, aktifkan/nonaktifkan, status online, antrian perintah (reboot, tarik ulang log). _Acceptance:_ aktivasi device `pending` meng-enqueue `raw_logs` yang belum diproses; perintah muncul pada `getrequest` berikutnya.
- [x] **T-008 Pemetaan PIN.** Halaman PIN belum terdaftar (dari `raw_logs.employee_id IS NULL`, dikelompokkan per PIN) dengan aksi menghubungkan ke pegawai: isi `employee_id` pada log lama dan enqueue. _Acceptance:_ tes pemetaan massal; log lama ikut terpetakan.

### Fase 2 — Master data

- [x] **T-009 Departemen.** CRUD hierarki dan validasi hapus (FR-MD-1). _Acceptance:_ tidak bisa dihapus bila punya pegawai/sub-departemen; parent melingkar ditolak.
- [x] **T-010 Pegawai.** CRUD, nonaktifkan, impor CSV (kolom: `employee_no, pin, nik, name, department_code, position, join_date`). _Acceptance:_ PIN dan nomor pegawai unik; impor melaporkan baris invalid per baris tanpa menggagalkan baris valid.
- [x] **T-011 Kalender libur.** CRUD; berlaku semua atau satu departemen. _Acceptance:_ tidak ada duplikat (tanggal + lingkup); perubahan meng-enqueue pegawai terdampak untuk tanggal itu.
- [x] **T-012 Shift.** CRUD sesuai tabel `shifts`. Validasi: jam pulang ≤ jam masuk hanya sah bila `is_overnight = 1`; istirahat harus berada di dalam rentang shift. _Acceptance:_ tes validasi; shift yang dipakai tidak dapat dihapus, hanya dinonaktifkan.
- [x] **T-013 Exception.** Master jenis, pengajuan, approval; validasi tumpang tindih; parsial hanya untuk satu hari. _Acceptance:_ approval meng-enqueue hari terdampak; supervisor hanya melihat departemennya.

### Fase 3 — Schedule

- [x] **T-014 Schedule manual.** `ScheduleService`, grid bulanan, penugasan massal. _Acceptance:_ upsert idempoten per (pegawai, tanggal); perubahan meng-enqueue; grid 200 pegawai × 31 hari tampil < 3 detik.
- [x] **T-015 Pola jadwal.** CRUD pola dan `ScheduleGenerator` (spark `schedule:generate`) yang menulis ke `schedules` dengan `source = pattern` tanpa menimpa `source = manual`. _Acceptance:_ tes pola mingguan (indeks berbasis Senin) dan rotasi 3 hari.

### Fase 4 — Core engine

- [x] **T-016 Domain value object.** Enum, `Policy`, `ShiftSpec`, `DayContext`, `DayResult`, `Minutes`, dan `PolicyFactory` (dari `settings`). Acuan: REFERENCE_CODE. _Acceptance:_ PHPStan bersih; tes `Minutes` (selisih bertanda, detik diabaikan).
- [x] **T-017 PunchResolver.** Window, dedup, dan pembagian tap pada window tumpang tindih (BUSINESS_RULES §4.1). _Acceptance:_ tes dedup 5 menit, tap di luar window dibuang, shift malam, dua window tumpang tindih.
- [x] **T-018 AttendanceCalculator.** Sesuai BUSINESS_RULES §3–§4. _Acceptance:_ seluruh 16 kasus BUSINESS_RULES §6 hijau sebagai data provider test.
- [x] **T-019 DayContextBuilder.** Merakit `DayContext` dari `schedules`, `holidays` (menghormati `override_holiday`), `employee_exceptions` (penuh/parsial → `effectiveStart`/`effectiveEnd`), dan tap dari `raw_logs` lewat `PunchResolver`. _Acceptance:_ tes integrasi dengan database untuk kasus §6 nomor 10–13 dan exception parsial.
- [x] **T-020 CalculationService dan antrian.** `enqueue()` (upsert), worker `attendance:calculate` (batch, `SKIP LOCKED`, transaksi per batch), `attendance:nightly`; tulis `attendance_daily` (upsert; hormati lock/override), isi `raw_logs.processed_at`, catat `calculation_runs`. _Acceptance:_ idempoten; dua worker bersamaan tidak memproses pasangan yang sama; baris lock/override tidak berubah.
- [x] **T-021 Pemicu enqueue.** Sambungkan semua sumber perubahan (log, jadwal, libur, exception, shift, aktivasi device) sesuai BUSINESS_RULES §5. _Acceptance:_ tes per sumber memastikan pasangan yang tepat (dan hanya itu) masuk antrian.
- [x] **T-022 Halaman Calculate, override, kunci periode.** UI sesuai §7.3, override manual + audit, lock/unlock `payroll_periods`. _Acceptance:_ periode tidak bisa dikunci bila ada `INCOMPLETE`/`PENDING` (kecuali admin dengan catatan); baris terkunci tidak berubah oleh hitung ulang.

### Fase 5 — Laporan

- [x] **T-023 Raw Data report.** Sesuai UI_REPORTS §7.4. _Acceptance:_ filter tanggal wajib; tanpa aturan bisnis; paginasi sisi server.
- [x] **T-024 Attendance report.** Sesuai §7.4, termasuk kolom Keterangan turunan. _Acceptance:_ pembatasan departemen untuk supervisor diuji; rentang maksimum 31 hari.
- [x] **T-025 Summary report.** Agregasi SQL sesuai BUSINESS_RULES §7 dan §7.4. _Acceptance:_ total cocok dengan penjumlahan Attendance Report pada periode yang sama (tes konsistensi); 500 pegawai ≤ 5 detik.
- [x] **T-026 Export CSV.** Semua laporan; UTF-8 BOM; streaming. _Acceptance:_ file terbuka benar di Excel; 10.000 baris tidak melampaui batas memori.

### Fase 6 — Penyelesaian

- [x] **T-027 Audit log.** Helper audit untuk perubahan master, override, kunci periode, settings. _Acceptance:_ tiap aksi tercatat dengan nilai lama/baru dan user.
- [x] **T-028 Halaman Settings.** Edit nilai `settings` dengan validasi (mis. `late_mode` hanya `from_start`/`excess_only`). _Acceptance:_ perubahan memengaruhi hitung ulang berikutnya; tercatat di audit.
- [x] **T-029 Dashboard.** Kartu sesuai §7.3. _Acceptance:_ data sesuai query; tampil < 2 detik.
- [x] **T-030 Hardening dan dokumen operasional.** Jalankan checklist AGENTS §1.6, rate limit ADMS, header keamanan, tulis `docs/DEPLOY.md` (vhost Apache, cron, backup, restore). _Acceptance:_ semua checklist tercentang; uji push 500 baris ADMS < 1 detik; pembaruan `docs/ARCHITECTURE.md` bila ada penyimpangan.

### Fase 7 — Sinkronisasi pegawai mesin

- [x] **T-031 Terima data pegawai dari mesin.** Acuan: ADMS §5.4–§5.7, DATABASE. Tambah tabel `device_users` dan kolom `employees.device_name` lewat migration; buat `DeviceUserParser` (format posisional dan `key=value`), `DeviceUserRepository`, dan `DeviceUserService`; tangani `table=USERINFO` di `AdmsService`; body USERINFO tidak disimpan ke `adms_request_logs`; tautkan baris ke `employees` lewat PIN. _Acceptance:_ USERINFO tersimpan idempoten per `(device_id, pin)`; password dan card tidak pernah disimpan atau masuk log; nama dan `last_seen_at` diperbarui tanpa menghapus `employee_id` yang sudah ada; baris rusak dilewati tanpa menggagalkan batch; device `disabled` tidak menyimpan apa pun.
- [x] **T-032 Tarik daftar pegawai dari mesin.** Acuan: ADMS §5.3–§5.6, UI_REPORTS §7.3. Tambah `DeviceService::queueUserPull()` dengan teks `DATA QUERY USERINFO`, tombol di detail device, cron `device:pull-users`, dan pemicu saat device diaktifkan; cegah perintah ganda saat tombol diklik berulang. _Acceptance:_ device `active` menerima perintah pada polling berikutnya; klik ganda tidak menumpuk perintah; device `pending`/`disabled` ditolak dengan pesan yang jelas.
- [x] **T-033 Halaman Pegawai Mesin.** Acuan: UI_REPORTS §7.2–§7.3. Halaman `/devices/users` untuk admin: daftar dengan filter mesin/status/pencarian, aksi buat pegawai dari baris mesin, petakan ke pegawai yang ada (backfill `raw_logs` lewat `PinMappingService`), dan tautan ke halaman PIN belum terdaftar. _Acceptance:_ PIN tak dikenal dapat dipetakan atau dibuatkan pegawai; log lama ikut terisi dan masuk antrian kalkulasi; hanya admin yang dapat mengakses.
- [x] **T-034 Kirim nama lengkap ke mesin.** Acuan: ADMS §5.3, PRD FR-DEV-4. Tambah field "Nama di mesin" pada form pegawai, perintah `DATA UPDATE USERINFO`, perbaikan `AdmsResponseBuilder` agar mempertahankan TAB (hanya membuang CR/LF), trigger otomatis saat nama berubah (dapat dimatikan lewat Settings), aksi kirim per baris/semua, serta pembaruan status dari `devicecmd`. _Acceptance:_ perubahan nama menghasilkan tepat satu perintah per device `active` yang memiliki PIN tersebut; ack `Return=0` menandai `done`, selain itu `failed`; teks perintah tidak dapat memecah baris respons.
- [x] **T-035 Dokumentasi dan verifikasi sinkronisasi pegawai.** Acuan: seluruh dokumen. Perbarui `ADMS_PROTOCOL.md`, `DATABASE.md`, `UI_REPORTS.md`, `ARCHITECTURE.md`, `DEPLOY.md`, `PRD.md`, dan `DECISIONS.md`; tambahkan pengaturan sinkronisasi ke `SettingCatalog`. _Acceptance:_ `composer test`, `composer analyse`, dan `composer fix` bersih; migrasi naik-turun sukses; tidak ada rahasia atau data nyata di repo.

### Fase 8 — Manajemen akun

- [x] **T-036 Halaman Pengguna.** Acuan: PRD §2.3, UI_REPORTS §7.1–§7.2. Route `/users` sudah tercantum di menu tetapi belum punya controller; tambahkan `UserController`, `UserService`, `UserRepository`, form tambah/ubah, daftar pencarian/paginasi, serta aksi aktifkan/nonaktifkan untuk admin. _Acceptance:_ `/users` tidak lagi 404 untuk admin; tamu dialihkan ke login dan role non-admin mendapat 403; password disimpan dengan `password_hash()` dan tidak masuk audit; tes hijau serta `composer test`, `composer analyse`, dan `composer fix` bersih.
- [x] **T-037 Cheat sheet alur absensi.** Ringkasan satu halaman alur aplikasi dan istilah utama di `docs/CHEAT_SHEET.md`.
- [x] **T-038 Shift: warna dan hari default.** Acuan: DATABASE, UI_REPORTS §7.2–§7.3, DECISIONS. Tambah kolom `shifts.color` (`#RRGGBB`, bawaan `#0d6efd`) dan `shifts.default_days` (digit ISO-8601 1–7 terurut unik) lewat migration; form color picker dan checkbox Sen–Min; keunikan hari default antar shift aktif; tampil di daftar shift dan audit. _Acceptance:_ warna/hari default tersimpan, format invalid ditolak, bentrok hari default dengan shift aktif ditolak (termasuk saat mengaktifkan), migration naik-turun, tes hijau serta `composer test`, `composer analyse`, dan `composer fix` bersih.

- [x] **T-039 Schedule paint + indikator.** Acuan: PRD §2.6, UI_REPORTS §7.3, BUSINESS_RULES §3/§5, DECISIONS. Sembunyikan UI Pola jadwal/Generate dari halaman Schedule (route/controller tetap ada). Ganti form penugasan dengan palet/kuas shift (termasuk OFF) dan klik sel (pegawai x tanggal) via AJAX+CSRF untuk menyimpan satu sel; penugasan massal tetap ada. Header tanggal merah untuk Sabtu/Minggu dan libur yang berlaku (global/departemen). Indikator kecil dari `attendance_daily` (hadir/ceklis, terlambat setengah kiri, pulang cepat setengah kanan, exception amplop). Saat mencat shift non-OFF pada tanggal merah/libur minta konfirmasi `override_holiday` (default Batal). _Acceptance:_ simpan per klik hanya mengubah pasangan yang berubah dan mengantrekan alasan `schedule`; tidak menimpa baris `attendance_daily` terkunci/manual override; supervisor hanya lihat; `composer test`, `composer analyse`, `composer fix` bersih.
- [x] **T-040 Terapkan Default Hari massal.** Isi massal hanya sel kosong berdasarkan `shifts.default_days`; tidak menulis apa pun saat load halaman; konfirmasi sebelum menerapkan. _Acceptance:_ hanya sel kosong terisi; sel berisi tidak berubah; enqueue hanya pasangan berubah.

- [x] **T-041 Proses antrian kalkulasi dari UI + progress.** Acuan: UI_REPORTS §7.3, ARCHITECTURE §3.4, CHEAT_SHEET. Tambah endpoint `POST /calculate/process` (admin/HR) yang memproses 1 batch antrian via `CalculationService::processBatch()` dan mengembalikan JSON progres (diproses/ditulis/dilewati/sisa/done). Halaman Calculate menampilkan tombol **Proses Antrian Sekarang**, progress bar, ringkasan kumulatif, dan auto-proses setelah **Hitung Ulang** (`autoprocess=1`) tanpa terminal. Perbaiki ikon indikator jadwal yang mojibake menjadi simbol HTML entity aman encoding. _Acceptance:_ hitung ulang mengantrikan lalu memproses otomatis sampai antrian habis; progress/sisa terlihat; run tercatat di `calculation_runs`; ikon jadwal tampil normal; `composer test`, `composer analyse`, `composer fix` bersih.

---
