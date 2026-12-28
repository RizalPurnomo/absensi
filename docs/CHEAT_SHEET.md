### Cheat Sheet Alur, Menu, Schedule, dan Calculate

Ringkasan satu halaman untuk pemakaian harian. Acuan lengkap: `docs/BUSINESS_RULES.md`, `docs/UI_REPORTS.md`, dan `docs/ARCHITECTURE.md`.

**Alur inti (hafalan):**

```text
Mesin → raw_logs → jadwal → calculation_queue → worker → attendance_daily → laporan
```

Perubahan data hanya **mengantrikan** hitung ulang, bukan langsung mengubah hasil.

#### 1. Peta menu

| Menu | Fungsi singkat | Role | Tabel yang berubah |
| --- | --- | --- | --- |
| Dashboard | Ringkasan device, antrian, status hari ini | semua | — (baca saja) |
| Device | Mesin + 50 request terakhir + perintah | admin | `devices`, `device_commands` |
| Pegawai Mesin | Petakan PIN ke pegawai, kirim nama | admin | `device_users`, `raw_logs`, `calculation_queue` |
| Departemen | Master departemen | admin, HR | `departments` |
| Pegawai | Master pegawai + nama di mesin | admin, HR | `employees` |
| Kalender Libur | Tanggal merah (global/per departemen) | admin, HR | `holidays` + antrean |
| Shift Kerja | Jam masuk/pulang, istirahat, toleransi, lembur | admin, HR | `shifts` + antrean |
| Exception | Sakit/izin/cuti/dinas (penuh atau parsial) | admin, HR, supervisor | `employee_exceptions` + antrean |
| Schedule | Grid jadwal pegawai × tanggal | admin, HR; supervisor lihat saja | `schedules` + antrean |
| Calculate | Antrekan hitung, koreksi, kunci periode | admin, HR | `attendance_daily`, `calculation_queue`, `payroll_periods`, `audit_logs` |
| Raw Data | Log tap mentah, tanpa aturan bisnis | admin, HR | — (baca `raw_logs`) |
| Attendance Report | Detail harian per pegawai | admin, HR, supervisor | — (baca `attendance_daily`) |
| Summary Report | Rekap payroll bulanan | admin, HR, supervisor | — (baca dan agregat) |
| Pengaturan | Kebijakan dan sinkronisasi nama | admin | `settings` |
| Pengguna | Tambah/ubah/aktifkan akun | admin | `users`, `audit_logs` |

Supervisor hanya melihat data departemennya sendiri; pembatasan dipaksa di repository, bukan hanya disembunyikan di UI.

#### 2. Schedule — tombol dan efek

| Aksi | Efek |
| --- | --- |
| Pilih kuas shift lalu klik sel | Simpan 1 sel (pegawai x tanggal) via AJAX + antrean `schedule` |
| Klik sel pada tanggal merah/libur | Minta konfirmasi `override_holiday` (default Batal) |
| Penugasan massal | Isi rentang/departemen, maksimal 366 hari |
| Header merah | Sabtu/Minggu atau tanggal libur yang berlaku |
| Indikator kecil di sel | Hadir/terlambat/pulang cepat/exception dari `attendance_daily` |
| **Terapkan Default Hari** | Isi massal hanya sel kosong sesuai `default_days` shift (konfirmasi dulu); tanggal libur dilewati |
| **Unduh Template** (admin/HR) | Pilih bulan + divisi wajib; unduh `.xlsx` berisi daftar pegawai aktif divisi itu, prefill jadwal tersimpan, dan sheet referensi kode shift |
| **Import Excel** (admin/HR) | Pilih file `.xlsx` (maks. 5 MB) + bulan + divisi tujuan; sel terisi mengganti jadwal, sel kosong tidak diubah; kode `OFF` mengosongkan shift |

Catatan: UI Pola jadwal/Generate disembunyikan (route tetap ada). Penugasan manual (`source = manual`) menang atas pola. Perubahan jadwal dari impor mengantrekan perhitungan alasan `schedule` dan **tidak langsung mengubah** `attendance_daily`.

#### 3. Calculate — tombol dan efek

| Aksi | Efek |
| --- | --- |
| Filter periode + departemen | Tampilkan sisa antrean, koreksi, pegawai tanpa jadwal, status kunci |
| **Hitung Ulang** | Mengantrikan pegawai × tanggal (alasan `manual`) lalu memproses antrian otomatis di UI (tanpa terminal) |
| **Proses Antrian Sekarang** | Memproses antrian global per batch via AJAX; menampilkan progress bar, sisa antrian, diproses/ditulis/dilewati; berhenti bila error (bisa dilanjutkan) |
| Worker `attendance:calculate` (opsional/cron) | Alternatif CLI: ambil antrean, hitung, tulis `attendance_daily`, hapus antrean, catat `calculation_runs` |
| **Koreksi** | Ubah status/minit; catatan wajib; `is_manual_override = 1`; tercatat di audit |
| **Kunci periode** | Mengunci semua baris; ditolak jika masih ada `INCOMPLETE`/`PENDING` |
| **Paksa kunci** (admin) | Boleh mengunci walau ada koreksi, wajib catatan tertulis |
| **Buka kunci** | Khusus admin dan tercatat di audit |

#### 4. Status kehadiran

| Status | Arti | Pemicu |
| --- | --- | --- |
| `HADIR` | Masuk dan pulang sah | minimal 2 tap dan durasi kerja minimal `min_work_min` |
| `ALPHA` | Tidak hadir tanpa keterangan | 0 tap setelah batas, 1 tap sesuai kebijakan, atau durasi di bawah minimum |
| `INCOMPLETE` | Baru 1 tap, perlu koreksi HR | 1 tap |
| `PENDING` | Belum lewat batas penetapan alpha | 0 tap sebelum jam pulang + `alpha_grace_minutes` |
| `OFF` | Tidak ada jadwal | Tidak ada baris `schedules` |
| `LIBUR` | Tanggal merah berlaku | Ada `holidays` dan tidak `override_holiday` |
| `EXCEPTION` | Sakit/izin/cuti/dinas seharian | Exception disetujui; kalah oleh OFF/LIBUR |

Terlambat dan pulang cepat bukan status, melainkan menit pada baris `HADIR`.

#### 5. Rumus cepat

| Hitungan | Aturan |
| --- | --- |
| Terlambat | `raw = first_in − jam masuk efektif`; `raw ≤ toleransi` menjadi 0; mode `from_start` memakai `raw`, mode `excess_only` memakai `raw − toleransi` |
| Pulang cepat | `raw = jam pulang efektif − last_out`; dihitung hanya jika `raw > toleransi` |
| Kerja efektif | `max(first_in, jam masuk)` s.d. `min(last_out, jam pulang)`, dikurangi irisan istirahat |
| Lembur kerja | `max(0, last_out − jam pulang)`; jika di bawah minimum menjadi 0, selain itu dibulatkan ke bawah per step |
| Lembur libur | Minimal 2 tap; `last_out − first_in` tanpa potongan istirahat; status tetap `LIBUR`/`OFF` |
| Dedup | Tap berjarak kurang dari `punch_dedupe_minutes` dari tap terakhir dibuang |
| Batas alpha | Jam pulang efektif + `alpha_grace_minutes`; tepat pada batas masih `PENDING` |

#### 6. Aturan emas

1. `raw_logs` bersifat immutable, tidak diedit dan tidak dihapus.
2. Baris dengan `is_locked = 1` atau `is_manual_override = 1` tidak pernah ditimpa kalkulasi.
3. Hapus data master berarti menonaktifkan; pengecualian departemen dihapus fisik setelah lolos validasi relasi.
4. Override wajib mengisi `manual_note` dan tercatat di `audit_logs`.
5. Password disimpan dengan `password_hash()`; password maupun hash tidak ditulis ke audit.
6. Untuk shift lintas hari, tap setelah tengah malam tetap milik tanggal kerja sebelumnya.

#### 7. Urutan kerja harian

1. Pastikan jadwal ada di Schedule, atau jalankan Generate dari Pola.
2. Biarkan worker berjalan dan cek sisa antrean di Calculate.
3. Selesaikan seluruh baris `INCOMPLETE`/`PENDING` lewat Koreksi.
4. Periksa Attendance Report lalu Summary Report.
5. Kunci periode setelah hasil final.

#### 8. Perintah worker

```bash
php spark attendance:calculate     # memproses satu batch antrean kalkulasi
php spark attendance:nightly       # mengantrikan H-1 dan hari ini (PENDING menjadi ALPHA)
php spark schedule:generate        # membuat jadwal harian dari pola
php spark device:pull-users        # mengantrikan tarikan daftar pegawai mesin
php spark adms:prune               # membersihkan log request ADMS lama
```
