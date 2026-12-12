<?php

declare(strict_types=1);

namespace App\Controllers\Report;

use App\Controllers\BaseController;
use App\Libraries\CsvResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Pager;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Menampilkan laporan Raw Data seluruh tap mesin pada satu tanggal.
 *
 * Layer: Controller. Filter diteruskan ke `RawReportService`; halaman tidak
 * menerapkan aturan kehadiran apa pun sesuai UI_REPORTS bagian 7.4.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.1 dan 7.4.
 */
final class RawDataController extends BaseController
{
    /**
     * Menampilkan laporan Raw Data dengan filter tanggal, mesin, dan PIN.
     *
     * @return string HTML halaman laporan Raw Data
     */
    public function index(): string
    {
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::rawReportService()->report(
            $this->getString('date'),
            $this->getInt('device'),
            $this->getString('pin'),
            $page,
            $perPage,
            $this->now(),
        );

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('reports/raw/index', [
            'items'       => $result['items'],
            'total'       => $result['total'],
            'date'        => $result['date'],
            'dateInvalid' => $result['dateInvalid'],
            'deviceId'    => $result['deviceId'],
            'pin'         => $result['pin'],
            'devices'     => $result['devices'],
            'pager'       => $pager,
        ]);
    }

    /**
     * Mengunduh seluruh tap pada satu tanggal yang cocok filter sebagai CSV.
     *
     * Baris di-stream dari service sehingga tidak bergantung pada paginasi
     * halaman. Filename memuat tanggal laporan agar mudah dikenali.
     *
     * @return ResponseInterface respons unduhan CSV
     */
    public function export(): ResponseInterface
    {
        return CsvResponse::fromExport(Services::rawReportService()->export(
            $this->getString('date'),
            $this->getInt('device'),
            $this->getString('pin'),
            $this->now(),
        ));
    }

    /**
     * Mengambil satu parameter query string berupa string.
     *
     * @param string $name nama parameter query
     *
     * @return string|null nilai string, atau null bila tidak ada/bukan string
     */
    private function getString(string $name): ?string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : null;
    }

    /**
     * Mengambil satu parameter query string berupa bilangan bulat.
     *
     * @param string $name nama parameter query
     *
     * @return int|null nilai bilangan bulat, atau null bila tidak ada
     */
    private function getInt(string $name): ?int
    {
        $value = $this->getString($name);

        return $value === null || ! ctype_digit($value) ? null : (int) $value;
    }

    /**
     * Membuat waktu sekarang pada zona waktu aplikasi.
     *
     * @return DateTimeImmutable waktu aplikasi (`Asia/Jakarta`)
     */
    private function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
