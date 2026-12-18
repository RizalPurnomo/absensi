### 5.1 Prinsip

Mesin berperan sebagai HTTP client; server tidak pernah menghubungi mesin. Format di bawah mengikuti protokol push ZKTeco yang umum, tetapi detailnya dapat berbeda antar firmware. Karena itu **semua request dicatat ke `adms_request_logs`** dan parser harus toleran: baris yang tidak dikenal dilewati, bukan menjadi error.

### 5.2 Routing

| Method | Path                 | Handler                        | Fungsi                                |
| ------ | -------------------- | ------------------------------ | ------------------------------------- |
| GET    | `/iclock/cdata`      | `IclockController::cdata`      | Handshake / inisialisasi              |
| POST   | `/iclock/cdata`      | `IclockController::cdata`      | Menerima data (ATTLOG, OPERLOG, dll.) |
| GET    | `/iclock/getrequest` | `IclockController::getRequest` | Polling perintah sekaligus heartbeat  |
| POST   | `/iclock/devicecmd`  | `IclockController::deviceCmd`  | Hasil eksekusi perintah               |

Semua respons memakai `Content-Type: text/plain`. Route `iclock/*` dikecualikan dari filter CSRF dan filter login, tetapi memakai `AdmsDeviceFilter`.

### 5.3 Endpoint

**1) Handshake** — `GET /iclock/cdata?SN=<serial>&options=all&pushver=<ver>`

Langkah server: (a) validasi SN (huruf/angka/`-`/`_`, maks. 50 karakter); (b) cari device; jika belum ada dan `settings.adms_auto_register = 1`, buat dengan status `pending`, jika tidak balas HTTP 403 `ERROR`; (c) perbarui `last_seen_at`, `ip_address`, `push_version`; (d) balas konfigurasi:

```text
GET OPTION FROM: <SN>
ATTLOGStamp=<devices.last_attlog_stamp atau None>
OPERLOGStamp=<devices.last_operlog_stamp atau None>
ATTPHOTOStamp=None
ErrorDelay=60
Delay=30
TransInterval=1
TransFlag=TransData AttLog OpLog
TimeZone=<offset jam dari devices.timezone, mis. 7>
Realtime=1
Encrypt=None
```

`Delay` (detik) adalah interval polling `getrequest`. Jika mesin mengirim ulang seluruh log pada tiap handshake, itu aman karena dedup dijamin kunci unik `raw_logs`.

**2) Kirim data** — `POST /iclock/cdata?SN=<serial>&table=ATTLOG&Stamp=<stamp>`

Body: satu baris per tap, kolom dipisah karakter TAB: `PIN`, `YYYY-MM-DD HH:MM:SS`, `Status`, `Verify`, `WorkCode`, dst. Contoh: `1001`, `2026-11-04 07:52:10`, `0`, `1`, `0`. Kolom setelah waktu bersifat opsional dan nilainya beragam antar firmware — simpan apa adanya dan **jangan dijadikan dasar logika bisnis**. Respons: `OK` (HTTP 200) setelah transaksi database berhasil. `table=USERINFO` diuraikan pada §5.5.1. Untuk `table` lain (OPERLOG, ATTPHOTO, dll.): catat di `adms_request_logs`, balas `OK`.

**3) Polling perintah** — `GET /iclock/getrequest?SN=<serial>`

Perbarui `last_seen_at`. Jika tidak ada perintah `pending`, balas `OK`. Jika ada, ambil yang tertua, ubah ke `sent`, balas `C:<id>:<command_text>` (contoh: `C:101:REBOOT`).

Perintah yang dikenal aplikasi: `REBOOT`, `DATA QUERY ATTLOG StartTime=<Y-m-d H:i:s> EndTime=<Y-m-d H:i:s>` (tarik ulang log), `DATA QUERY USERINFO` (tarik ulang daftar pengguna, diolah pada §5.5.1), dan `DATA UPDATE USERINFO PIN=<pin>\tName=<nama>` (kirim nama pegawai ke mesin). Perintah `DATA QUERY USERINFO` tidak ditumpuk: selama masih ada perintah serupa berstatus `pending`/`sent` untuk device yang sama, permintaan baru dilewati.

Teks perintah update nama memakai satu TAB sebagai pemisah dan diantrikan satu kali per device aktif yang memiliki PIN tersebut. `AdmsResponseBuilder` mempertahankan TAB tetapi membuang CR/LF serta TAB di dalam nama sebelum perintah dibungkus menjadi `C:<id>:<perintah>`, sehingga teks tidak pernah memecah baris respons. Nama yang dikirim adalah `employees.device_name` bila diisi, jika tidak `employees.name`.

**4) Hasil perintah** — `POST /iclock/devicecmd?SN=<serial>`

Body: satu atau lebih baris `ID=<id>&Return=<kode>&CMD=<nama>`. `Return=0` → status `done`; selain itu → `failed`. Isi `acked_at` dan `return_code`. Untuk perintah `DATA UPDATE USERINFO`, status tersebut juga ditulis ke `device_users.push_status` pada baris yang menyimpan `last_command_id` perintah itu. Balas `OK`.

### 5.4 Aturan parsing ATTLOG (`AdmsParser`)

- Pisahkan baris dengan pola `\R`; abaikan baris kosong.
- Kolom dipisah TAB; minimal 2 kolom (PIN dan waktu).
- PIN harus cocok `^[A-Za-z0-9_-]{1,20}$`; waktu harus format ketat `Y-m-d H:i:s` dengan tanggal valid (mis. 2026-02-31 ditolak).
- Baris tidak valid masuk daftar `rejectedLines` (dicatat ke log), proses berlanjut. Satu baris rusak tidak boleh menggagalkan batch.
- Kolom Status/Verify/WorkCode dikonversi ke angka/teks bila valid, selain itu NULL.

### 5.5 Alur `AdmsService::handlePush` (ATTLOG)

1. Cari device dari SN. Status `disabled` → balas `OK` tanpa menyimpan.
2. Parse body menjadi `records` dan `rejectedLines`.
3. Dalam satu transaksi: `INSERT IGNORE` semua record ke `raw_logs` (isi `employee_id` dari `employees.pin` bila ketemu) dan set `devices.last_attlog_stamp` dengan nilai `Stamp` dari request.
4. Jika device `active`: enqueue (`employee_id`, tanggal tap) dan (`employee_id`, tanggal tap − 1 hari) untuk tiap record yang berpemilik (tanggal sebelumnya untuk shift lintas hari). Tandai `processed_at` saat pasangan itu selesai dihitung.
5. Catat jumlah diterima/ditolak/duplikat ke log aplikasi; balas `OK`.
6. Saat admin mengaktifkan device `pending`, seluruh `raw_logs` device tersebut yang belum diproses di-enqueue.

### 5.5.1 Data pengguna mesin (`table=USERINFO`)

Mesin dapat mengirim daftar penggunanya (`POST /iclock/cdata?SN=<serial>&table=USERINFO`, atau `table=OPERLOG` berisi baris `USER PIN=...` pada beberapa firmware ZKTeco) sebagai respons perintah `DATA QUERY USERINFO`. Parser `DeviceUserParser` menerima dua bentuk baris:

- **Posisional TAB**: `PIN`, `Name`, `Pri`, `Passwd`, `Card`, `Grp`, `TZ`. Hanya kolom 1–3 yang dibaca.
- **Pasangan `key=value`**: `PIN=1001`, `Name=Budi`, `Pri=0`, `Passwd=...`, `Card=...` (termasuk awalan `USER ` pada `OPERLOG`); pemisah TAB (cadangan `&`). Baris `OPERLOG` non-user (`FP PIN=...`, `USERPIC PIN=...`, `OPLOG ...`) dilewati.

Aturan:

- PIN wajib cocok `^[A-Za-z0-9_-]{1,20}$`. Nama dipangkas, karakter kendali dibuang, dan dipotong 150 karakter; nama kosong menjadi `NULL`. Privilege hanya diterima bila bilangan 0–32767.
- **Password dan card tidak pernah disimpan** dan tidak pernah dicatat. Body USERINFO tidak ditulis ke `adms_request_logs`; log aplikasi hanya memuat jumlah valid/ditolak/baru/diperbarui.
- Baris rusak dilewati tanpa menggagalkan batch dan dibalas `OK`.
- Penyimpanan idempoten per `(device_id, pin)`: kiriman ulang memperbarui nama, privilege, dan `last_seen_at`, tidak menggandakan baris, dan tidak menghapus `employee_id` hasil pemetaan yang sudah ada.
- PIN yang cocok dengan `employees.pin` langsung diisi `device_users.employee_id`; PIN lain dibiarkan `NULL` untuk dipetakan admin.
- Device `disabled` tidak menyimpan apa pun; device `pending` tetap menyimpan snapshot.
- Nama pegawai dapat dikirim balik ke mesin lewat `DATA UPDATE USERINFO`. Perubahan `employees.name` memicu pengiriman otomatis bila `settings.employee_name_sync = 1`; field `employees.device_name` bila diisi menggantikan nama lengkap. Aksi manual tersedia per baris dan untuk seluruh pegawai pada device aktif. Baris pada device `pending`/`disabled` dan baris tanpa pegawai dilewati.

### 5.6 Keamanan dan ketahanan

- Validasi SN dengan regex; jangan memercayai header lain.
- `AdmsDeviceFilter`: pembatasan IP (konfigurasi) dan rate limit (default 120 request/menit per SN).
- Ukuran body maksimum 2 MB; lebih dari itu balas HTTP 413.
- Jangan pernah mengembalikan stack trace atau pesan internal. Error tak terduga → HTTP 500 dengan teks `ERROR` dan detail hanya di log server. Kegagalan parsing satu baris **bukan** error.
- Endpoint idempoten: request yang sama boleh datang berkali-kali tanpa efek samping.

### 5.7 Pengujian

- Fixture di `tests/_support/adms/`: `attlog_valid.txt`, `attlog_with_bad_lines.txt`, `attlog_duplicate.txt`, `devicecmd_result.txt`, `userinfo_valid.txt`, `userinfo_key_value.txt`, `userinfo_with_bad_lines.txt`.
- Feature test: handshake device baru → `pending`; push 3 tap → 3 baris; push ulang → tetap 3 baris; ada baris rusak → baris valid tetap tersimpan; device `disabled` → tidak ada yang tersimpan; push USERINFO → snapshot tersimpan, body log `NULL`, password tidak tersimpan.
- Unit test: `DeviceUserParserTest` memverifikasi format posisional, `key=value`, baris rusak, dan penyaringan password/card; `AdmsResponseBuilderTest` memverifikasi TAB dipertahankan dan CR/LF dibuang.
- Feature test: `EmployeeControllerTest` memastikan perubahan nama mengantrikan satu perintah per device aktif bermodel PIN sama, nama mesin menggantikan nama lengkap, dan pengaturan `employee_name_sync = 0` mematikan pemicu otomatis; `DeviceUserControllerTest` menguji aksi kirim per baris/kirim semua; `IclockControllerTest` menguji ack `devicecmd` mengubah `push_status` menjadi `done`/`failed` dan respons `getrequest` mempertahankan TAB.
- Uji manual (Linux/Git Bash):

```text
curl 'http://localhost:8080/iclock/cdata?SN=TEST001&options=all&pushver=2.4.1'
printf '1001\t2026-11-04 07:52:10\t0\t1\t0\n' | curl -X POST --data-binary @- 'http://localhost:8080/iclock/cdata?SN=TEST001&table=ATTLOG&Stamp=1'
```

---
