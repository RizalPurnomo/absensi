# Contoh Integrasi API Absensi dari CodeIgniter 3.11

Dokumen ini berisi contoh kode untuk **aplikasi klien** (aplikasi kepegawaian / ecuti) yang memakai **CodeIgniter 3.11** agar dapat memanggil API absensi aplikasi ini.

Kontrak API lengkap (endpoint, parameter, respons, error) ada di [`docs/API.md`](./API.md). Dokumen ini fokus pada **cara pakai di sisi klien CI3**.

## 1. Prasyarat

- Base URL API absensi: `http://localhost:9999/api/v1` (lokal) atau `https://<domain-absensi>/api/v1` (produksi, wajib HTTPS).
- Token Bearer per aplikasi klien, dibuat sekali di server absensi:
  ```bash
  php spark api:create-client kepegawaian "Aplikasi Kepegawaian" attendance:read
  php spark api:create-client ecuti "Aplikasi Ecuti" leaves:write
  ```
- Token hanya ditampilkan sekali; simpan di environment variable / config server klien. **Jangan di-commit**.
- Ekstensi PHP `curl` aktif di server aplikasi klien.

Pemetaan scope:

| Aplikasi klien | Scope | Endpoint yang boleh dipanggil |
| --- | --- | --- |
| Kepegawaian | `attendance:read` | `GET /me`, `GET /employees`, `GET /attendance/report`, `GET /raw-data` |
| Ecuti | `leaves:write` | `GET /me`, `POST /leaves`, `POST /leaves/cancel` |

## 2. Penempatan file di project CI3

Taruh file berikut di **project CodeIgniter 3 aplikasi klien** (bukan di repo absensi ini):

```text
application/
  config/
    absensi_api.php          <- base URL + token (JANGAN commit token asli)
  libraries/
    Absensi_api.php          <- HTTP client reusable (cURL)
  controllers/
    Contoh_absensi.php       <- contoh pemanggilan (opsional; bisa dipindah ke controller/model Anda)
```

Cara load:

```php
$this->load->library('absensi_api');
// atau daftarkan di application/config/autoload.php:
// $autoload['libraries'] = array('absensi_api');
```

## 3. Konfigurasi (`application/config/absensi_api.php`)

```php
<?php
defined('BASEPATH') or exit('No direct script access allowed');

/*
| Konfigurasi koneksi ke API Absensi.
| - base_url : URL dasar API absensi (akhiri tanpa slash).
| - token    : token Bearer dari `php spark api:create-client` (tampil sekali).
|              Ambil dari environment variable; jangan hardcode token produksi.
| - timeout  : batas waktu request (detik).
*/
$config['base_url'] = rtrim(getenv('ABSENSI_API_BASE_URL') ?: 'http://localhost:9999/api/v1', '/');

// Gunakan token sesuai aplikasi ini:
// - aplikasi kepegawaian : token scope attendance:read
// - aplikasi ecuti       : token scope leaves:write
$config['token']   = (string) (getenv('ABSENSI_API_TOKEN') ?: '');
$config['timeout'] = 30;
```

Contoh environment variable di server klien:

```bash
# Aplikasi kepegawaian
ABSENSI_API_BASE_URL=https://absensi.example.id/api/v1
ABSENSI_API_TOKEN=<token-64-hex-kepegawaian>

# Aplikasi ecuti (di server/project ecuti)
ABSENSI_API_BASE_URL=https://absensi.example.id/api/v1
ABSENSI_API_TOKEN=<token-64-hex-ecuti>
```

## 4. Library client (`application/libraries/Absensi_api.php`)

```php
<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Client API Absensi untuk CodeIgniter 3.
 *
 * Menangani header Bearer, request GET/POST JSON, dan normalisasi respons/error.
 * Letakkan di: application/libraries/Absensi_api.php
 */
class Absensi_api
{
    /** @var CI_Controller */
    protected $CI;

    /** @var string Base URL API, tanpa slash di akhir. */
    protected $baseUrl;

    /** @var string Token Bearer klien API. */
    protected $token;

    /** @var int Timeout request dalam detik. */
    protected $timeout;

    public function __construct()
    {
        $this->CI =& get_instance();
        $this->CI->config->load('absensi_api', true);
        $cfg = $this->CI->config->item('absensi_api');

        $this->baseUrl = rtrim((string) ($cfg['base_url'] ?? ''), '/');
        $this->token   = (string) ($cfg['token'] ?? '');
        $this->timeout = (int) ($cfg['timeout'] ?? 30);
    }

    /**
     * GET request (untuk /me, /employees, /attendance/report, /raw-data).
     *
     * @param string $path  path endpoint, mis. '/raw-data'
     * @param array  $query parameter query (mendukung array, mis. 'employee_nos' => array('E001'))
     * @return array{ok:bool,status:int,data:mixed,meta:mixed,error:mixed,raw:string}
     */
    public function get($path, array $query = array())
    {
        return $this->request('GET', $path, $query, null);
    }

    /**
     * POST JSON (untuk /leaves, /leaves/cancel).
     *
     * @param string $path    path endpoint
     * @param array  $payload body JSON
     * @return array{ok:bool,status:int,data:mixed,meta:mixed,error:mixed,raw:string}
     */
    public function post($path, array $payload = array())
    {
        return $this->request('POST', $path, array(), $payload);
    }

    /**
     * Eksekusi HTTP request ke API absensi.
     *
     * @param string     $method  HTTP method
     * @param string     $path    path endpoint
     * @param array      $query   query string
     * @param array|null $payload body JSON (null untuk GET)
     * @return array{ok:bool,status:int,data:mixed,meta:mixed,error:mixed,raw:string}
     */
    protected function request($method, $path, array $query = array(), $payload = null)
    {
        $url = $this->baseUrl . '/' . ltrim((string) $path, '/');
        if (! empty($query)) {
            // http_build_query mengubah employee_nos => ['E001'] menjadi employee_nos[0]=E001,
            // yang diparse PHP sebagai array (sesuai format employee_nos[]).
            $url .= '?' . http_build_query($query);
        }

        $headers = array(
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
        );

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);

        // Produksi: verifikasi SSL harus aktif. Untuk HTTP lokal tidak berpengaruh.
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        if ($payload !== null) {
            $json      = json_encode($payload);
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $body   = curl_exec($ch);
        $errno  = curl_errno($ch);
        $err    = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            return array(
                'ok'     => false,
                'status' => 0,
                'data'   => null,
                'meta'   => null,
                'error'  => array('code' => 'CURL_ERROR', 'message' => $err),
                'raw'    => '',
            );
        }

        $decoded = json_decode((string) $body, true);
        if (! is_array($decoded)) {
            $decoded = array();
        }

        return array(
            'ok'     => $status >= 200 && $status < 300,
            'status' => $status,
            'data'   => isset($decoded['data']) ? $decoded['data'] : null,
            'meta'   => isset($decoded['meta']) ? $decoded['meta'] : null,
            'error'  => isset($decoded['error']) ? $decoded['error'] : null, // {code,message,details?}
            'raw'    => (string) $body,
        );
    }
}
```

## 5. Contoh pemakaian di aplikasi kepegawaian (`attendance:read`)

Contoh controller: `application/controllers/Absensi_report.php` (sesuaikan dengan struktur aplikasi Anda; logika bisa dipindah ke model/service).

```php
<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Absensi_report extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library('absensi_api');
        // pastikan user sudah login dan berhak
    }

    // Tes koneksi/token.
    public function ping()
    {
        $res = $this->absensi_api->get('/me');
        return $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode($res));
    }

    // Ambil master pegawai (pemetaan employee_no -> id/pin/nama) bila diperlukan.
    public function pegawai($employee_no)
    {
        $res = $this->absensi_api->get('/employees', array(
            'employee_nos' => array($employee_no), // kunci bisnis; disarankan
            'status'       => 'active',
            'per_page'     => 100,
        ));

        if (! $res['ok']) {
            return show_error(json_encode($res['error']), $res['status'] ?: 500);
        }

        // $res['data'][0] => {id, employee_no, pin, name, ...}
        return $this->output->set_content_type('application/json')
            ->set_output(json_encode($res['data']));
    }

    // Ambil Attendance Report harian berdasarkan employee_no (tanpa perlu id internal absensi).
    public function attendance($employee_no)
    {
        $res = $this->absensi_api->get('/attendance/report', array(
            'start_date'   => '2026-12-01', // Y-m-d, maks rentang 31 hari
            'end_date'     => '2026-12-31',
            'employee_nos' => array($employee_no),
            'per_page'     => 500,
            'page'         => 1,
        ));

        if (! $res['ok']) {
            log_message('error', 'Absensi API attendance: ' . $res['raw']);
            return show_error(json_encode($res['error']), $res['status'] ?: 500);
        }

        // $res['data'] = baris kehadiran; $res['meta'] = {page,per_page,total,total_pages}
        $this->load->view('absensi/attendance', array(
            'rows' => $res['data'],
            'meta' => $res['meta'],
        ));
    }

    // Ambil Raw Data tap mesin berdasarkan employee_no (tanpa perlu PIN).
    public function raw_data($employee_no)
    {
        $res = $this->absensi_api->get('/raw-data', array(
            'start_date'   => '2026-12-01',
            'end_date'     => '2026-12-31',
            'employee_nos' => array($employee_no), // server me-resolve ke PIN internal
            'per_page'     => 500,
            'page'         => 1,
        ));

        if (! $res['ok']) {
            log_message('error', 'Absensi API raw-data: ' . $res['raw']);
            return show_error(json_encode($res['error']), $res['status'] ?: 500);
        }

        $this->load->view('absensi/raw_data', array(
            'rows' => $res['data'],
            'meta' => $res['meta'],
        ));
    }
}
```

## 6. Contoh pemakaian di aplikasi ecuti (`leaves:write`)

Panggil saat cuti **disetujui** / **dibatalkan** di ecuti. Contoh: `application/controllers/Cuti_absensi.php` (atau panggil dari model/service approval Anda).

```php
<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Cuti_absensi extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library('absensi_api');
    }

    /**
     * Kirim cuti yang sudah disetujui ke API absensi.
     * Panggil saat status cuti di ecuti menjadi approved.
     */
    public function kirim($id_cuti)
    {
        // Contoh data; ganti dengan query model Anda.
        $cuti = $this->db->get_where('cuti', array('id' => $id_cuti))->row();
        if ($cuti === null) {
            show_404();
            return;
        }

        $res = $this->absensi_api->post('/leaves', array(
            'external_id' => 'ECUTI-' . $cuti->id,      // KUNCI IDEMPOTENSI: stabil & unik dari ecuti
            'employee_no' => $cuti->employee_no,          // harus sama dengan employee_no di absensi
            'start_date'  => $cuti->tanggal_mulai,        // Y-m-d
            'end_date'    => $cuti->tanggal_selesai,      // Y-m-d
            'reason'      => $cuti->alasan,
            // Opsional:
            // 'leave_type' => 'CUTI',                    // default CUTI
            // 'start_time' => '13:00',                   // izin parsial, hanya jika start_date == end_date
            // 'end_time'   => '15:00',
        ));

        // 201 = baru dibuat, 200 = pembaruan idempoten (aman dikirim ulang).
        if (! $res['ok']) {
            log_message('error', 'Gagal kirim cuti ke absensi: ' . $res['raw']);
            // Untuk 422 perbaiki data; untuk 429/5xx jadwalkan retry.
            return false;
        }

        // $res['data'] => {id, external_id, employee_id, status:"approved", source:"ecuti", ...}
        return $res['data'];
    }

    /**
     * Batalkan cuti di absensi (idempoten).
     * Panggil saat cuti dibatalkan di ecuti.
     */
    public function batal($id_cuti)
    {
        $res = $this->absensi_api->post('/leaves/cancel', array(
            'external_id' => 'ECUTI-' . $id_cuti,
        ));

        // 200 = dibatalkan / sudah dibatalkan (idempoten).
        // 404 = external_id tidak pernah ada di absensi.
        if (! $res['ok']) {
            log_message('error', 'Gagal batal cuti di absensi: ' . $res['raw']);
            return false;
        }

        return true; // $res['data']['status'] === 'rejected'
    }
}
```

## 7. Catatan penting

- **Kunci pegawai lintas aplikasi:** gunakan `employee_no`. Endpoint baca menerima `employee_nos[]` (disarankan). Jangan menggabungkan `employee_nos[]` dengan `employee_ids[]` atau `pins[]` dalam request yang sama (akan `422`).
- **Paginasi:** `per_page` maksimal 500. Jika `meta.total_pages > meta.page`, ambil halaman berikutnya (`page + 1`).
- **Rentang tanggal:** `start_date`/`end_date` format `Y-m-d`, `start_date <= end_date`, rentang maksimal 31 hari per request.
- **Idempotensi cuti:** `external_id` harus ID unik yang stabil dari ecuti (contoh: `ECUTI-{id}`). Kirim ulang payload yang sama aman (`200`); kirim ulang setelah batal akan mengaktifkan kembali (`200`).
- **Efek cuti tidak instan sesaat:** setelah `POST /leaves` atau `/leaves/cancel` berhasil, absensi mengantrekan hitung ulang; status `attendance_daily` berubah setelah worker/cron absensi memproses (`php spark attendance:calculate`).
- **Error handling:**
  - `401 INVALID_API_TOKEN`: token kosong/salah/klien nonaktif.
  - `403 INSUFFICIENT_SCOPE` / `IP_NOT_ALLOWED`: token tidak punya scope atau IP tidak diizinkan.
  - `404 NOT_FOUND`: resource tidak ada (mis. `external_id` saat cancel).
  - `422 VALIDATION_ERROR`: cek `error.details` per field.
  - `429 RATE_LIMIT_EXCEEDED`: tunggu (maks. 60 detik) lalu retry.
  - `5xx`: retry dengan backoff; jangan retry buta untuk 4xx selain 429.
- **Keamanan:** jangan log token; pakai HTTPS di produksi; simpan token di secret manager/env server, bukan di source control.
- **Raw log immutable:** endpoint baca tidak pernah mengubah `raw_logs`; cuti hanya memengaruhi hasil perhitungan `attendance_daily` (bukan log mentah).
