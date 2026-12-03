Catatan penomoran: simbol § di bagian ini mengacu pada penomoran **di dalam file** `BUSINESS_RULES.md` (mis. “BUSINESS_RULES §4.2”).

### §1 Istilah

- **Tanggal kerja (`work_date`)**: tanggal mulai shift. Untuk shift lintas hari, tap setelah tengah malam tetap milik tanggal kerja sebelumnya.
- **Tap**: satu baris `raw_logs`.
- **Window tap**: rentang waktu tempat sebuah tap dianggap milik satu tanggal kerja.
- **Hari non-kerja**: hari tanpa shift (off) atau tanggal merah yang berlaku.
- **Menit** selalu dihitung dari waktu yang dipotong ke menit (detik diabaikan).
- Nilai default kebijakan dan lokasinya: PRD §2.6. Kebijakan dibaca dari `settings` oleh `PolicyFactory` lalu disuntikkan ke Domain.

### §3 Menentukan status hari (urutan prioritas)

Untuk tiap (pegawai, tanggal), `DayContextBuilder` menyusun konteks, lalu `AttendanceCalculator` memutuskan sesuai urutan berikut dan **berhenti di aturan pertama yang cocok**:

1. Baris `attendance_daily` dengan `is_locked = 1` atau `is_manual_override = 1` → dilewati, tidak diubah.
2. Tidak ada jadwal shift pada tanggal itu → hari off. Ada tanggal merah yang berlaku (`holidays` untuk semua departemen atau departemen pegawai) dan jadwal tidak bertanda `override_holiday` → hari libur. Status `OFF` / `LIBUR`. Bila ada ≥ 2 tap setelah dedup, hitung menit kerja dan lembur hari libur (§4.6).
3. Exception disetujui yang menutup seluruh hari → status `EXCEPTION` + `exception_type_id`. Libur/off sengaja berada **di atas** exception agar cuti yang melewati tanggal merah tidak memotong jatah cuti.
4. Hari kerja terjadwal:
   - 0 tap: sebelum `shift_end + alpha_grace_minutes` → `PENDING`; sesudahnya → `ALPHA`.
   - 1 tap: `INCOMPLETE` (atau `ALPHA` bila `single_punch_as_absent = 1`).
   - ≥ 2 tap: hitung §4. Bila durasi kerja efektif < `shifts.min_work_min` → `ALPHA`, selain itu `HADIR`.

Terlambat dan pulang cepat **bukan status**; keduanya angka (menit) pada baris `HADIR`. Laporan menurunkan label dari angka: `late_minutes > 0` → Terlambat, `early_leave_minutes > 0` → Pulang Cepat.

### §4 Perhitungan

**§4.1 Window tap dan dedup**

- Window shift = \[`shift_start − checkin_open_before_min`, `shift_end + checkout_close_after_min`\] (`shift_end` sudah +1 hari untuk shift lintas hari). Window hari non-kerja = 00:00:00–23:59:59 pada tanggal itu.
- Bila window dua tanggal kerja berdekatan saling tumpang tindih, satu tap hanya boleh dipakai satu tanggal: diklaim oleh tanggal yang batas jadwalnya (jam masuk atau pulang) paling dekat dengan waktu tap; bila sama jauh, tanggal yang lebih awal.
- Dedup: urutkan tap naik; tap yang berjarak < `punch_dedupe_minutes` dari tap terakhir yang dipertahankan dibuang.
- `first_in` = tap pertama, `last_out` = tap terakhir. Kolom `Status` dari mesin (0/1) **tidak dipakai**.

**§4.2 Keterlambatan**

- `raw` = max(0, menit dari jam masuk efektif ke `first_in`). Bila `raw ≤ late_tolerance_min` → 0.
- Mode `from_start`: `late = raw`. Mode `excess_only`: `late = raw − late_tolerance_min`.
- Contoh: masuk 08:25, jam masuk 08:00, toleransi 10 → `from_start` = 25; `excess_only` = 15.

**§4.3 Pulang cepat**

`raw` = max(0, menit dari `last_out` ke jam pulang efektif). `early = raw` bila `raw > early_leave_tolerance_min`, selain itu 0.

**§4.4 Durasi kerja efektif**

`from = max(first_in, jam masuk efektif)`, `to = min(last_out, jam pulang efektif)`, `work = max(0, menit(from → to)) − irisan(from..to dengan jendela istirahat)`. Datang lebih awal atau pulang lebih lambat tidak menambah durasi kerja reguler (kelebihannya masuk hitungan lembur).

**§4.5 Lembur hari kerja**

`raw` = max(0, menit dari jam pulang efektif ke `last_out`). Bila `raw < overtime_min_min` → 0; selain itu dibulatkan **ke bawah** ke kelipatan `overtime_step_min`. Contoh: 130 menit, min 30, step 30 → 120.

**§4.6 Lembur hari libur/off**

Tanpa shift tidak ada potongan istirahat. `work = menit(first_in → last_out)` (butuh ≥ 2 tap); `overtime` = `work` dibulatkan ke bawah per `offday_overtime_step_min` bila ≥ `offday_overtime_min_min`. Status tetap `LIBUR` / `OFF` (bukan `HADIR`) agar hitungan hari hadir tidak terganggu.

### §5 Exception parsial, perubahan data, dan penguncian

- Exception parsial (`start_time`/`end_time` terisi) pada hari kerja menggeser jam efektif: bila menutupi awal shift (`start_time` ≤ jam masuk) → jam masuk efektif = `end_time` exception; bila menutupi akhir shift (`end_time` ≥ jam pulang) → jam pulang efektif = `start_time` exception; bila berada di tengah shift → diabaikan pada v1.
- **Pemicu hitung ulang (enqueue):** log baru; perubahan/penghapusan jadwal; perubahan libur (semua pegawai terdampak pada tanggal itu); perubahan status exception; perubahan shift (jadwal masa kini/depan yang memakai shift itu, bukan periode terkunci); aktivasi device.
- Hitung ulang menimpa baris `attendance_daily` kecuali `is_locked = 1` atau `is_manual_override = 1`.
- **Override manual:** `hr` mengisi status dan/atau menit, wajib mengisi `manual_note`, tercatat di `audit_logs`, set `is_manual_override = 1`.
- **Kunci periode:** set `payroll_periods.locked_at`, lalu `is_locked = 1` pada seluruh baris `attendance_daily` periode itu. Membuka kunci hanya oleh `admin`, dengan audit log.
- Pegawai nonaktif, atau tanggal sebelum `join_date` / sesudah `resign_date`: tidak dihitung (tidak dibuat baris).

### §6 Kasus uji (wajib menjadi unit test)

Shift Pagi: 08:00–16:00, toleransi terlambat 10, toleransi pulang cepat 0, istirahat mulai 12:00 selama 60 menit, lembur minimal 30 dan step 30, `min_work_min` 0, mode `from_start`, `alpha_grace_minutes` 120, dedup 5 menit. “Sekarang” = hari berikutnya pukul 09:00 kecuali disebut lain.

| #   | Skenario                                                                   | Status                         | Late | Early | Kerja | Lembur |
| --- | -------------------------------------------------------------------------- | ------------------------------ | ---- | ----- | ----- | ------ |
| 1   | Tap 07:55, 16:05                                                           | HADIR                          | 0    | 0     | 420   | 0      |
| 2   | Tap 08:08, 16:00 (dalam toleransi)                                         | HADIR                          | 0    | 0     | 420   | 0      |
| 3   | Tap 08:25, 16:00                                                           | HADIR                          | 25   | 0     | 395   | 0      |
| 4   | Tap 08:00, 15:30                                                           | HADIR                          | 0    | 30    | 390   | 0      |
| 5   | Tap 08:30, 15:45                                                           | HADIR                          | 30   | 15    | 375   | 0      |
| 6   | Tap 07:50, 18:10                                                           | HADIR                          | 0    | 0     | 420   | 120    |
| 7   | Hanya tap 08:02                                                            | INCOMPLETE                     | 0    | 0     | 0     | 0      |
| 8   | Tanpa tap; sekarang = hari berikutnya                                      | ALPHA                          | 0    | 0     | 0     | 0      |
| 9   | Tanpa tap; sekarang = hari yang sama 17:00                                 | PENDING                        | 0    | 0     | 0     | 0      |
| 10  | Tanpa tap; Sakit disetujui seharian                                        | EXCEPTION (SAKIT)              | 0    | 0     | 0     | 0      |
| 11  | Minggu tanpa jadwal; tap 09:00 dan 13:00                                   | OFF                            | 0    | 0     | 240   | 240    |
| 12  | Tanggal merah, jadwal ada, tanpa tap                                       | LIBUR                          | 0    | 0     | 0     | 0      |
| 13  | Cuti Senin–Jumat melewati tanggal merah hari Rabu                          | Rabu = LIBUR (bukan EXCEPTION) | 0    | 0     | 0     | 0      |
| 14  | Mode `excess_only`; tap 08:25, 16:00                                       | HADIR                          | 15   | 0     | 395   | 0      |
| 15  | Tap 08:00, 08:03, 16:00 (tap 08:03 dibuang oleh dedup)                     | HADIR                          | 0    | 0     | 420   | 0      |
| 16  | Shift malam 22:00–06:00 (lintas hari); tap 21:50 (tgl 4) dan 06:10 (tgl 5) | HADIR pada tgl 4               | 0    | 0     | 480   | 0      |

### §7 Pemetaan ke Summary Report (payroll)

- `hadir` = jumlah baris status `HADIR`.
- `hari_terlambat` = jumlah baris dengan `late_minutes > 0`; `menit_terlambat` = `SUM(late_minutes)`.
- `sakit`, `izin`, `cuti`, `dinas` = jumlah baris `EXCEPTION` per jenis.
- `alpha` = jumlah baris `ALPHA`.
- `perlu koreksi` = `INCOMPLETE` + `PENDING`: dilaporkan terpisah, tidak dihitung hadir maupun alpha.
- `lembur_menit` = `SUM(overtime_minutes)` (termasuk lembur hari libur).
- Periode payroll tidak boleh dikunci selama masih ada baris `INCOMPLETE` atau `PENDING`, kecuali `admin` memaksa dengan catatan tertulis.

---
