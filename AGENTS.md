### 1.1 Ringkasan proyek

Aplikasi web absensi yang menerima log dari mesin absensi via protokol ADMS (push), memetakan pegawai–jadwal–shift–libur–izin, menghitung status kehadiran harian (hadir, terlambat, pulang cepat, alpha, lembur), dan menyajikan laporan Raw Data, Attendance, dan Summary (payroll). Detail kebutuhan: `docs/PRD.md`.

### 1.2 Stack (wajib)

- PHP ≥ 8.2, `declare(strict_types=1);` di setiap file PHP.
- CodeIgniter 4 via Composer (`codeigniter4/appstarter`, versi stabil terbaru). Pastikan `composer.json` kompatibel dengan versi PHP di server; jika Composer menolak, **berhenti dan laporkan** — jangan menurunkan versi PHP/CI atau memakai `--ignore-platform-reqs`. CodeIgniter 3 sudah end-of-life, **jangan dipakai**.
- MySQL 8 (`utf8mb4`, InnoDB). Target deploy: Ubuntu 24.04 + Apache.
- Frontend: Bootstrap 5 + JavaScript vanilla (ES module). Tanpa framework JS berat dan tanpa build step wajib.
- Kualitas: PHPUnit (bawaan CI4), PHPStan level 6, PHP-CS-Fixer (PSR-12). Script Composer: `composer test`, `composer analyse`, `composer fix`.

### 1.3 Aturan emas

1. Kerjakan satu task per sesi; jangan memperluas scope.
2. Baca dokumen acuan task sebelum menulis kode. Jangan mengarang endpoint, kolom, atau aturan bisnis yang tidak ada di `docs/`.
3. Jika spesifikasi ambigu: pakai default di `docs/PRD.md` §2.6, catat asumsi di `docs/DECISIONS.md` (tanggal, task, keputusan), lalu lanjut. Jangan berhenti hanya karena ambigu kecil.
4. Logika bisnis hanya di `app/Domain` dan `app/Services`. Controller, View, dan Model dilarang berisi aturan bisnis.
5. Semua perubahan skema lewat migration; tidak boleh mengubah database secara manual.
6. Tes ditulis bersamaan dengan kode, bukan sesudahnya.

### 1.4 Aturan clean code

- Satu fungsi satu tanggung jawab, idealnya ≤ 30 baris; satu class satu alasan untuk berubah.
- Type hint eksplisit pada semua parameter, return, dan property (`: void` juga ditulis). Gunakan `readonly`, `enum`, dan `final` bila sesuai.
- Gunakan `match` (bukan `switch`) dan early return; hindari `else` bertingkat dan nesting > 2 level.
- Gunakan `array_map`/`array_filter` untuk transformasi koleksi bila lebih terbaca daripada `foreach`.
- Tanpa angka/string ajaib: gunakan konstanta class, enum, atau tabel `settings`.
- Nama deskriptif: `lateMinutes`, bukan `lm`. Boolean berawalan `is`/`has`/`can`.
- Waktu diinjeksikan (`DateTimeImmutable $now`) — jangan membuat `new DateTimeImmutable()` di dalam logika bisnis agar bisa dites.
- DRY: logika berulang (mis. CRUD master) dijadikan generik berbasis konfigurasi, bukan disalin.
- Tidak ada kode mati, `var_dump`, atau komentar berisi kode yang dinonaktifkan.

### 1.5 Standar dokumentasi kode (WAJIB)

Setiap file, class, method, dan fungsi **harus** punya docblock berbahasa Indonesia agar programmer yang melanjutkan proyek paham maksudnya tanpa membaca isi fungsi.

Isi docblock method/fungsi:

1. Ringkasan satu kalimat (apa yang dilakukan, bukan bagaimana).
2. Paragraf pendek bila ada konteks atau alasan penting.
3. `Aturan bisnis:` (jika ada) — rujuk bagian di `docs/BUSINESS_RULES.md`.
4. `@param` untuk tiap parameter (sebutkan satuan/format), `@return`, dan `@throws`.
5. `Contoh:` untuk fungsi non-trivial (input → output).

Template:

```php
/**
 * Menghitung menit keterlambatan pegawai pada satu hari kerja.
 *
 * Aturan bisnis: BUSINESS_RULES §4.2 (toleransi dan mode hitung terlambat).
 *
 * @param DateTimeImmutable $start jam masuk resmi (sudah memperhitungkan izin parsial)
 * @param DateTimeImmutable $in    tap masuk pertama
 * @param ShiftSpec         $shift shift yang berlaku pada hari tersebut
 *
 * @return int menit terlambat (0 jika tepat waktu atau dalam toleransi)
 *
 * Contoh: masuk 08:25, jam masuk 08:00, toleransi 10, mode from_start => 25.
 */
```

Header file: docblock singkat berisi tujuan file/class dan posisinya di layer arsitektur. Komentar inline hanya untuk menjelaskan **mengapa**, bukan **apa**.

### 1.6 Keamanan (wajib)

- Query hanya lewat Query Builder/Model (parameter ter-bind); dilarang menyusun SQL dari input.
- Output View selalu di-escape (`esc()`); form web memakai CSRF CI4. Endpoint `iclock/*` dikecualikan dari CSRF (mesin tidak punya token) dan dilindungi lewat validasi SN, pembatasan IP, dan rate limit (lihat `docs/ADMS_PROTOCOL.md`).
- Password dengan `password_hash()`. Rahasia hanya di `.env`; `.env` tidak boleh di-commit.
- Validasi semua input di sisi server (aturan validasi CI4). Upload (jika ada): whitelist ekstensi dan MIME, simpan di luar `public/`, nama file acak, tidak pernah dieksekusi.
- Hanya `writable/` yang boleh ditulis oleh user web server; `public/` adalah satu-satunya DocumentRoot.
- Hak akses per role di Filter; supervisor hanya melihat departemennya.
- Jangan mencatat password/token ke log.

### 1.7 Zona waktu

Aplikasi berjalan di `Asia/Jakarta`. `raw_logs.punch_time` disimpan sebagai `DATETIME` waktu lokal mesin (mengikuti `devices.timezone`), bukan UTC. Detik diabaikan saat menghitung menit. Hindari kolom `TIMESTAMP` untuk waktu bisnis.

### 1.8 Alur kerja per task dan Definition of Done

Alur: baca task → baca dokumen acuan → tulis tes → implementasi → jalankan `composer test && composer analyse && composer fix` → ringkas hasil.

Task dianggap selesai bila:

- [ ] Semua acceptance criteria task terpenuhi.
- [ ] Tes baru lulus dan seluruh tes lama tetap lulus.
- [ ] PHPStan dan PHP-CS-Fixer bersih.
- [ ] Setiap class/method baru punya docblock sesuai §1.5.
- [ ] Migration bisa naik-turun (`migrate` dan `migrate:rollback`) bila task menyentuh skema.
- [ ] Tidak ada rahasia atau data nyata di repo.
- [ ] Asumsi baru (jika ada) dicatat di `docs/DECISIONS.md`.

### 1.9 Larangan

- Jangan mengubah baris `attendance_daily` yang `is_locked = 1` atau `is_manual_override = 1` dari proses otomatis.
- Jangan mengedit atau menghapus baris `raw_logs` (immutable); koreksi dilakukan di `attendance_daily` lewat override manual + audit log.
- Jangan menambah dependency Composer baru tanpa alasan tertulis di `docs/DECISIONS.md`.
- Jangan menjalankan perintah destruktif (drop database, hapus tabel) di luar lingkungan tes.

### 1.10 Konvensi commit

Format: `T-0XX: ringkasan singkat` (imperatif, ≤ 72 karakter). Satu task = satu atau beberapa commit kecil.

---
