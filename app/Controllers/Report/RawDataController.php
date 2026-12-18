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
 * Menampilkan laporan Raw Data seluruh tap mesin pada satu rentang tanggal.
 *
 * Layer: Controller. Filter diteruskan ke `RawReportService`; halaman tidak
 * menerapkan aturan kehadiran apa pun sesuai UI_REPORTS bagian 7.4.
 *
 * Aturan bisnis: docs/UI_REPORTS.md bagian 7.1 dan 7.4.
 */
final class RawDataController extends BaseController
{
    /**
     * Menampilkan laporan Raw Data dengan filter rentang tanggal, mesin, dan pegawai.
     *
     * @return string HTML halaman laporan Raw Data
     */
    public function index(): string
    {
        [$periodStart, $periodEnd] = $this->selectedPeriod();
        $page    = max(1, (int) $this->request->getGet('page'));
        $perPage = (int) config(Pager::class)->perPage;
        $result  = Services::rawReportService()->report(
            $periodStart,
            $periodEnd,
            $this->getInt('device'),
            $this->selectedPins(),
            $page,
            $perPage,
            $this->now(),
        );

        $pager = Services::pager();
        $pager->makeLinks($result['page'], $result['perPage'], $result['total'], 'bootstrap_full');

        return view('reports/raw/index', [
            'items'         => $result['items'],
            'total'         => $result['total'],
            'periodStart'   => $result['periodStart'],
            'periodEnd'     => $result['periodEnd'],
            'periodInvalid' => $result['periodInvalid'],
            'deviceId'      => $result['deviceId'],
            'pins'          => $result['pins'],
            'devices'       => $result['devices'],
            'deviceUsers'   => $result['deviceUsers'],
            'pager'         => $pager,
        ]);
    }

    /**
     * Mengunduh seluruh tap pada rentang tanggal yang cocok filter sebagai CSV.
     *
     * Baris di-stream dari service sehingga tidak bergantung pada paginasi
     * halaman. Filename memuat rentang tanggal laporan agar mudah dikenali.
     *
     * @return ResponseInterface respons unduhan CSV
     */
    public function export(): ResponseInterface
    {
        [$periodStart, $periodEnd] = $this->selectedPeriod();

        return CsvResponse::fromExport(Services::rawReportService()->export(
            $periodStart,
            $periodEnd,
            $this->getInt('device'),
            $this->selectedPins(),
            $this->now(),
        ));
    }

    /**
     * Membaca rentang periode dari `period_start`/`period_end` atau fallback `date`.
     *
     * @return array{0: string|null, 1: string|null} pasangan tanggal mulai dan selesai
     */
    private function selectedPeriod(): array
    {
        $start = $this->getString('period_start');
        $end   = $this->getString('period_end');

        if ($start === null && $end === null) {
            $singleDate = $this->getString('date');

            return [$singleDate, $singleDate];
        }

        return [$start, $end];
    }

    /**
     * Membaca daftar PIN terpilih dari `pins[]` atau fallback `pin`.
     *
     * @return list<string> daftar PIN yang dipilih pengguna
     */
    private function selectedPins(): array
    {
        $pins = $this->request->getGet('pins');

        if (is_array($pins)) {
            return array_values(array_filter(
                $pins,
                static fn (mixed $item): bool => is_string($item) && trim($item) !== '',
            ));
        }

        $singlePin = $this->getString('pin');

        return $singlePin !== null && trim($singlePin) !== '' ? [$singlePin] : [];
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
