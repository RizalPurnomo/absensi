### 7.1 Menu, route, dan hak akses

| Menu              | Route                         | Role                                       |
| ----------------- | ----------------------------- | ------------------------------------------ |
| Dashboard         | `/`                           | semua                                      |
| Device            | `/devices`, `/devices/(:num)` | admin                                      |
| Pegawai Mesin     | `/devices/users`              | admin                                      |
| Departemen        | `/departments`                | admin, hr                                  |
| Pegawai           | `/employees`                  | admin, hr                                  |
| Kalender Libur    | `/holidays`                   | admin, hr                                  |
| Shift Kerja       | `/shifts`                     | admin, hr                                  |
| Exception         | `/exceptions`                 | admin, hr, supervisor (departemen sendiri) |
| Schedule          | `/schedules`                  | admin, hr; supervisor (hanya lihat)        |
| Calculate         | `/calculate`                  | admin, hr                                  |
| Raw Data          | `/reports/raw`                | admin, hr                                  |
| Attendance Report | `/reports/attendance`         | admin, hr, supervisor (departemen sendiri) |
| Summary Report    | `/reports/summary`            | admin, hr, supervisor (departemen sendiri) |
| Pengaturan        | `/settings`                   | admin                                      |
| Pengguna          | `/users`                      | admin                                      |

### 7.2 Pola UI umum

- Semua daftar: pencarian, paginasi sisi server (25 baris/halaman), filter relevan.
- Form: validasi sisi server, pesan error per field, nilai input dipertahankan saat gagal.
- Hapus = konfirmasi, dan untuk data master berarti **nonaktifkan** (bukan hapus fisik).
- Bootstrap 5, tabel responsif, flash message untuk hasil aksi.
- Pembatasan data supervisor dipaksa di Repository berdasarkan `users.department_id`, bukan hanya disembunyikan di UI.

### 7.3 Halaman khusus

- **Dashboard**: kartu jumlah device online/offline; jumlah PIN belum terdaftar; hari ini (hadir, terlambat, alpha, pending); jumlah antrian kalkulasi tertunda.
- **Detail Device**: info mesin, status online, 50 request terakhir (dari `adms_request_logs`), tombol perintah (reboot, tarik ulang log tanggal X-Y, tarik daftar pegawai mesin), tombol aktifkan/nonaktifkan.
- **Pegawai Mesin**: daftar `device_users` dengan filter mesin, status pemetaan (belum/sudah terhubung), dan pencarian PIN/nama mesin/nama pegawai. Baris belum terhubung dapat dipetakan ke pegawai yang ada atau dibuatkan pegawai baru dengan PIN dari mesin; keduanya mengisi `raw_logs` lama dan mengantrikan tanggalnya ke kalkulasi. Kolom **Sinkron** menampilkan `Belum dikirim`/`Terkirim`/`Berhasil`/`Gagal` dari `device_users.push_status`. Baris yang sudah terhubung pada device aktif memiliki tombol **Kirim nama**; tombol **Kirim semua nama** mengantrikan update untuk seluruh pegawai terhubung pada device aktif. Tautan ke halaman PIN belum terdaftar dan detail device tersedia di bagian aksi halaman.
- **Form Pegawai**: field opsional **Nama di mesin** (`employees.device_name`, maks. 150 karakter). Kosongkan untuk memakai nama lengkap; bila diisi, nilai inilah yang dikirim lewat `DATA UPDATE USERINFO`. Perubahan nama yang efektif otomatis mengantrikan perintah bila `settings.employee_name_sync = 1` (bawaan aktif; dapat dimatikan di **Pengaturan** grup Device).
- **Pengaturan**: grup Device memuat toggle **Sinkron nama pegawai ke mesin** (`employee_name_sync`). Menonaktifkannya hanya menghentikan pemicu otomatis; aksi manual di halaman Pegawai Mesin tetap tersedia.
- **Pengguna**: daftar akun admin/HR/supervisor dengan pencarian username/nama dan paginasi; form tambah/ubah username, nama, peran, departemen, serta password dan konfirmasinya. Password boleh dikosongkan saat mengubah akun. Status diubah lewat tombol **Nonaktifkan**/**Aktifkan**, bukan dihapus fisik; admin tidak dapat menonaktifkan atau menurunkan peran akunnya sendiri.
- **Shift Kerja**: form memuat color picker **Warna** (`#RRGGBB`, bawaan `#0d6efd`) dan tujuh checkbox **Hari default** (Sen–Min). Satu hari hanya boleh menjadi default satu shift aktif. Daftar menampilkan swatch warna dan nama hari default.
- **Schedule**: grid bulanan; baris = pegawai (filter departemen), kolom = tanggal, sel = kode shift atau OFF. Pilih kuas shift lalu klik sel untuk menyimpan jadwal (AJAX). Header tanggal merah menandai akhir pekan/libur berlaku (global maupun departemen yang ditampilkan). Indikator kecil di bawah kode shift menampilkan hasil dari `attendance_daily` (hanya muncul setelah kalkulasi diproses): hadir (centang hijau), alpha (`A`), perlu koreksi (`!`), pending (titik abu), terlambat (segitiga oranye + tooltip menit), pulang cepat (segitiga biru + tooltip menit), exception (amplop ungu). Penugasan massal tetap tersedia. Tombol **Terapkan Default Hari** mengisi hanya sel kosong berdasarkan hari default shift (konfirmasi sebelum menerapkan). Saat mencat shift non-OFF pada tanggal merah/libur, sistem meminta konfirmasi `override_holiday` (default Batal). UI Pola jadwal/Generate disembunyikan (route tetap ada).
- **Calculate**: pilih periode dan departemen → tombol **Hitung Ulang** mengantrikan pasangan pegawai × tanggal (alasan `manual`) lalu memulai pemrosesan antrian otomatis dari UI (tanpa terminal, redirect `autoprocess=1`). Tombol **Proses Antrian Sekarang** memproses antrian global per batch via AJAX (`POST /calculate/process`, khusus admin/HR) dan menampilkan progress bar (`role="progressbar"`), sisa antrian, serta ringkasan diproses/ditulis/dilewati. Setiap respons JSON memuat `csrf_hash` terbaru yang langsung dipakai ulang oleh JavaScript karena token CSRF diregenerasi setiap POST. Hasil eksekusi tercatat di `calculation_runs` (termasuk `triggered_by` username pemicu). Baris yang perlu koreksi (`INCOMPLETE`/`PENDING`) ditampilkan dengan form override manual; **peringatan** untuk pegawai aktif yang sama sekali tidak punya jadwal pada periode itu (agar tidak diam-diam terbaca `OFF`). Pemrosesan berjalan selama halaman terbuka; bila halaman ditutup, lanjutkan dengan tombol Proses Antrian Sekarang (batch yang sudah selesai tetap tersimpan).

### 7.4 Spesifikasi laporan

**Raw Data** — filter: periode mulai dan selesai (wajib, maksimum 31 hari), mesin, pegawai multi-pilih (diambil dari tarikan mesin `device_users`, filter berdasarkan `PIN`). Kolom: waktu tap, mesin, PIN, nama pegawai (jika terpetakan ke master pegawai; jika tidak, fallback ke nama tarikan mesin `device_users.name`; jika belum ada keduanya: belum terdaftar), status mesin, verify, diterima pada. Urut waktu menurun. Tanpa aturan bisnis apa pun.

**Attendance Report** — filter: periode (wajib, maksimum 31 hari), departemen, pegawai multi-pilih, status. Kolom: Tanggal, No. Pegawai, Nama, Departemen, Shift, Jam Masuk (`first_in`), Jam Pulang (`last_out`), Status, Keterangan, Terlambat (menit), Pulang Cepat (menit), Durasi Kerja (jam:menit), Lembur (jam:menit). Kolom Keterangan diturunkan: “Terlambat n mnt”, “Pulang cepat n mnt”, nama jenis exception, atau nama hari libur.

**Summary Report** — filter: bulan atau rentang periode payroll, departemen. Kolom: No. Pegawai, Nama, Departemen, Hari Kerja Terjadwal, Hadir, Terlambat (hari), Total Menit Terlambat, Sakit, Izin, Cuti, Dinas Luar, Alpha, Perlu Koreksi, Total Jam Kerja, Total Lembur (jam). Ada baris subtotal per departemen. “Hari Kerja Terjadwal” = jumlah baris yang memiliki shift (status bukan `LIBUR`/`OFF`). Dihitung dengan agregasi SQL di Repository, bukan loop PHP.

**Export** — tombol CSV pada semua laporan: UTF-8 dengan BOM (agar Excel membaca benar), pemisah koma, baris pertama header, di-stream (tidak memuat seluruh hasil ke memori). Format tampilan: tanggal `d-m-Y`, jam `H:i`, durasi `H:MM`.

---
