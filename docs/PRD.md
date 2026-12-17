### 2.1 Latar belakang dan tujuan

Organisasi memiliki mesin absensi yang mendukung ADMS (push), sedangkan pengolahan kehadiran masih manual. Aplikasi ini mengotomatiskan alur dari tap di mesin hingga rekap bulanan untuk payroll.

Tujuan terukur:

- Log tap tersimpan ≤ 1 detik setelah diterima server (batch ≤ 500 baris).
- Hasil harian tersedia ≤ 2 menit setelah tap terakhir (via antrian kalkulasi).
- Laporan bulanan untuk 500 pegawai tampil ≤ 5 detik.
- Nol kehilangan log: pengiriman ulang dari mesin tidak membuat duplikat.

### 2.2 Di luar cakupan (v1)

Perhitungan gaji (hanya menyediakan rekap), aplikasi mobile, absen berbasis GPS/selfie, manajemen biometrik (template sidik jari/wajah), multi-tenant, dan pengajuan lembur dengan approval (disiapkan untuk v2 lewat tabel `overtime_requests`).

### 2.3 Pengguna dan peran

| Role         | Hak akses                                                                            |
| ------------ | ------------------------------------------------------------------------------------ |
| `admin`      | Semua fitur, termasuk device, settings, user, dan kunci periode                      |
| `hr`         | Master data, jadwal, approve exception, kalkulasi, semua laporan                     |
| `supervisor` | Melihat laporan dan jadwal departemennya; mengajukan/approve exception departemennya |

### 2.4 Kebutuhan fungsional

Prioritas: **M** = Must, **S** = Should, **C** = Could.

**Device**

- FR-DEV-1 (M): Mesin baru yang melakukan handshake terdaftar otomatis berstatus `pending`; admin mengaktifkannya. Data dari mesin `pending` disimpan tetapi belum dikalkulasi.
- FR-DEV-2 (M): Log ATTLOG disimpan idempoten (kunci unik device + PIN + waktu).
- FR-DEV-3 (M): `last_seen_at` diperbarui di setiap request; status Online bila ≤ 5 menit terakhir.
- FR-DEV-4 (S): Antrian perintah ke mesin (reboot, tarik ulang log rentang tanggal, sinkron user). Sinkron user bersifat dua arah: mesin mengirim daftar pengguna (`USERINFO`) yang tersimpan sebagai `device_users`, aplikasi mengirim balik nama lewat `DATA UPDATE USERINFO PIN=<pin>\tName=<nama>`. Nama yang dikirim adalah `employees.device_name` bila diisi, jika tidak `employees.name`; satu perintah dibuat per device aktif yang memiliki PIN tersebut. Pemicu otomatis diatur lewat `settings.employee_name_sync` (bawaan aktif) dan tersedia pula aksi manual per baris/semua pengguna. Hasil ack `devicecmd` tercatat di `device_users.push_status`.
- FR-DEV-5 (M): Payload request mentah dicatat untuk debugging, otomatis dihapus setelah 14 hari.
- FR-DEV-6 (C): Parsing OPERLOG untuk mendeteksi PIN baru di mesin.

**Master Data**

- FR-MD-1 (M) Departemen: CRUD hierarki; tidak bisa dihapus bila masih punya pegawai atau sub-departemen.
- FR-MD-2 (M) Pegawai: CRUD; PIN dan nomor pegawai unik; dinonaktifkan, bukan dihapus; (S) impor CSV.
- FR-MD-3 (M) Kalender libur: CRUD per tanggal (nasional, cuti bersama, perusahaan; berlaku untuk semua atau satu departemen).
- FR-MD-4 (M) Shift: CRUD jam masuk/pulang, shift lintas hari, toleransi terlambat/pulang cepat, istirahat, jendela tap, aturan lembur.
- FR-MD-5 (M) Exception: master jenis (Sakit, Izin, Cuti, Dinas Luar); pengajuan per pegawai (seharian atau parsial jam) berstatus pending/approved/rejected; tidak boleh tumpang tindih dengan exception approved lain milik pegawai yang sama.

**Proses**

- FR-PRC-1 (M) Schedule: penugasan shift per pegawai per hari lewat grid bulanan dan penugasan massal per departemen.
- FR-PRC-2 (S) Pola jadwal (mingguan/rotasi) yang digenerate menjadi jadwal harian.
- FR-PRC-3 (M) Calculate otomatis via antrian saat ada log baru atau data pendukung berubah; dapat juga dijalankan manual per periode/departemen.
- FR-PRC-4 (M) Hasil per hari: status, menit terlambat, menit pulang cepat, durasi kerja efektif, menit lembur.
- FR-PRC-5 (M) Override manual oleh `hr` dengan catatan wajib; override tidak ditimpa kalkulasi otomatis.
- FR-PRC-6 (M) Kunci periode payroll: hasil pada periode terkunci tidak berubah.

**Laporan**

- FR-RPT-1 (M) Raw Data: log mentah tanpa filter bisnis (hanya filter teknis: tanggal, mesin, PIN).
- FR-RPT-2 (M) Attendance Report: detail harian per periode.
- FR-RPT-3 (M) Summary Report: rekap bulanan per pegawai untuk payroll.
- FR-RPT-4 (M) Export CSV untuk semua laporan; (S) export Excel.

### 2.5 Kebutuhan non-fungsional

- Keamanan: lihat AGENTS.md §1.6; audit log untuk perubahan master, override, kunci periode, dan perubahan settings.
- Keandalan: endpoint ADMS tidak boleh error 5xx karena satu baris rusak; baris rusak dicatat lalu dilewati.
- Skala: ≤ 500 pegawai, ≤ 10 mesin, ≤ 10.000 log/hari.
- Pemeliharaan: kode terdokumentasi (docblock), tes otomatis untuk domain inti, `docs/DECISIONS.md` selalu diperbarui.
- Cadangan: `mysqldump` harian (lihat `docs/ARCHITECTURE.md` §3.4).

### 2.6 Keputusan kebijakan dan nilai default

Nilai ini disimpan di tabel `settings` (kecuali disebut lain) sehingga HR dapat mengubahnya tanpa deploy.

| Keputusan                             | Default                                           | Lokasi                                                                  |
| ------------------------------------- | ------------------------------------------------- | ----------------------------------------------------------------------- |
| Mode hitung terlambat                 | `from_start`                                      | `settings.late_mode`                                                    |
| Satu tap saja dalam sehari            | `INCOMPLETE`                                      | `settings.single_punch_as_absent` = 0                                   |
| Batas penetapan ALPHA                 | jam pulang shift + 120 menit                      | `settings.alpha_grace_minutes`                                          |
| Jarak minimum antar tap (dedup)       | 5 menit                                           | `settings.punch_dedupe_minutes`                                         |
| Lembur hari kerja                     | otomatis dari log: minimal 30 menit, kelipatan 30 | `shifts.overtime_min_min`, `shifts.overtime_step_min`                   |
| Lembur hari libur/off                 | minimal 30 menit, kelipatan 30                    | `settings.offday_overtime_min_min`, `settings.offday_overtime_step_min` |
| Jam kerja minimum agar dihitung hadir | 0 (nonaktif)                                      | `shifts.min_work_min`                                                   |
| Auto-register mesin baru              | aktif                                             | `settings.adms_auto_register`                                           |

### 2.7 Kriteria penerimaan tingkat produk

1. Mesin yang diarahkan ke server berhasil handshake, muncul sebagai `pending`, dan setelah diaktifkan, tap berikutnya muncul di Raw Data.
2. Mengirim ulang payload yang sama tidak menambah baris `raw_logs`.
3. Seluruh kasus pada `docs/BUSINESS_RULES.md` §6 menghasilkan angka yang persis sama.
4. Mengubah jadwal/libur/exception memicu hitung ulang hari terdampak tanpa menyentuh baris terkunci atau override.
5. Summary Report bulanan cocok dengan penjumlahan Attendance Report pada periode yang sama.

---
