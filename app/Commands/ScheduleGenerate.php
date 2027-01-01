<?php

declare(strict_types=1);

namespace App\Commands;

use App\Domain\Schedule\PatternGenerationSummary;
use App\Services\ScheduleGenerator;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\App;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Command `schedule:generate` untuk membuat jadwal dari pola mingguan/rotasi.
 *
 * Layer: Command. Seluruh aturan pemetaan siklus dan perlindungan jadwal
 * manual berada di `ScheduleGenerator`; command hanya membaca opsi,
 * memvalidasi format tanggal/bulan, lalu menampilkan ringkasan.
 *
 * Aturan bisnis: docs/PRD.md FR-PRC-2 dan docs/TASKS.md T-015.
 */
final class ScheduleGenerate extends BaseCommand
{
    /** Format masukan tanggal yang ketat. */
    private const DATE_INPUT_FORMAT = '!Y-m-d';

    /** Format tanggal yang disimpan/ditampilkan. */
    private const DATE_FORMAT = 'Y-m-d';

    /**
     * Grup command pada daftar `php spark list`.
     *
     * @var string
     */
    protected $group = 'Attendance';

    /**
     * Nama command.
     *
     * @var string
     */
    protected $name = 'schedule:generate';

    /**
     * Deskripsi singkat command.
     *
     * @var string
     */
    protected $description = 'Membuat jadwal harian dari pola mingguan/rotasi tanpa menimpa jadwal manual.';

    /**
     * Contoh pemakaian.
     *
     * @var string
     */
    protected $usage = 'schedule:generate [--month=YYYY-MM] [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--pattern=ID] [--department=ID] [--employee=ID]';

    /**
     * Daftar opsi command.
     *
     * @var array<string, string>
     */
    protected $options = [
        '--month'      => 'Bulan yang digenerate (YYYY-MM), bawaan bulan berjalan.',
        '--from'       => 'Tanggal awal rentang (YYYY-MM-DD), wajib bersama --to.',
        '--to'         => 'Tanggal akhir rentang (YYYY-MM-DD), wajib bersama --from.',
        '--pattern'    => 'Batasi ke satu ID pola.',
        '--department' => 'Batasi ke satu ID departemen.',
        '--employee'   => 'Batasi ke satu ID pegawai.',
    ];

    /**
     * Menjalankan generate jadwal dan menampilkan ringkasannya.
     *
     * Contoh: `php spark schedule:generate --month=2026-12 --department=1`
     * membuat jadwal Desember 2026 untuk pegawai aktif departemen 1.
     *
     * @param array<array-key, string|null> $params opsi dari CLI/command helper
     *
     * @return int|null kode keluar 1 bila input tidak sah, null bila berhasil
     */
    public function run(array $params)
    {
        $from = $this->option($params, 'from');
        $to   = $this->option($params, 'to');

        if (($from === null) !== ($to === null)) {
            CLI::error('Opsi --from dan --to wajib dipakai bersama.');

            return 1;
        }

        $patternId    = $this->positiveOption($params, 'pattern');
        $departmentId = $this->positiveOption($params, 'department');
        $employeeId   = $this->positiveOption($params, 'employee');

        if ($patternId === false || $departmentId === false || $employeeId === false) {
            CLI::error('Opsi --pattern, --department, dan --employee harus berupa ID positif.');

            return 1;
        }

        $generator = Services::scheduleGenerator();
        $now       = $this->now();

        $summary = $from === null
            ? $this->generateMonth($generator, $params, $now, $patternId, $departmentId, $employeeId)
            : $this->generateRange($generator, $from, $to, $now, $patternId, $departmentId, $employeeId);

        if ($summary === null) {
            return 1;
        }

        CLI::write($summary->describe(), 'green');

        return null;
    }

    /**
     * Menggenerate satu bulan penuh.
     *
     * @param ScheduleGenerator $generator    generator jadwal
     * @param array<array-key, string|null> $params opsi command
     * @param DateTimeImmutable $now          waktu penulisan
     * @param int|null          $patternId    ID pola, atau null
     * @param int|null          $departmentId ID departemen, atau null
     * @param int|null          $employeeId   ID pegawai, atau null
     *
     * @return PatternGenerationSummary|null ringkasan, atau null bila bulan tidak sah
     */
    private function generateMonth(
        ScheduleGenerator $generator,
        array $params,
        DateTimeImmutable $now,
        ?int $patternId,
        ?int $departmentId,
        ?int $employeeId,
    ): ?PatternGenerationSummary {
        $month = $this->option($params, 'month') ?? '';

        try {
            return $generator->generateMonth($month, $now, $patternId, $departmentId, $employeeId);
        } catch (InvalidArgumentException $exception) {
            CLI::error($exception->getMessage());

            return null;
        }
    }

    /**
     * Menggenerate rentang tanggal tertentu.
     *
     * @param ScheduleGenerator $generator    generator jadwal
     * @param string            $from         tanggal awal `Y-m-d`
     * @param string            $to           tanggal akhir `Y-m-d`
     * @param DateTimeImmutable $now          waktu penulisan
     * @param int|null          $patternId    ID pola, atau null
     * @param int|null          $departmentId ID departemen, atau null
     * @param int|null          $employeeId   ID pegawai, atau null
     *
     * @return PatternGenerationSummary|null ringkasan, atau null bila tanggal tidak sah
     */
    private function generateRange(
        ScheduleGenerator $generator,
        string $from,
        string $to,
        DateTimeImmutable $now,
        ?int $patternId,
        ?int $departmentId,
        ?int $employeeId,
    ): ?PatternGenerationSummary {
        $start = $this->parseDate($from);
        $end   = $this->parseDate($to);

        if ($start === null || $end === null) {
            CLI::error('Opsi --from dan --to harus berformat YYYY-MM-DD dan valid.');

            return null;
        }

        if ($start > $end) {
            CLI::error('Tanggal --to tidak boleh lebih awal dari --from.');

            return null;
        }

        return $generator->generateRange($start, $end, $now, $patternId, $departmentId, $employeeId);
    }

    /**
     * Mengambil nilai opsi dari parameter command.
     *
     * Mendukung bentuk `--name value` (dipakai parser `command()`) dan
     * `--name=value` (dipakai beberapa pemanggil CLI) agar hasil keduanya sama.
     *
     * @param array<array-key, string|null> $params opsi command
     * @param string                        $name   nama opsi tanpa tanda hubung
     *
     * @return string|null nilai opsi, atau null bila tidak diisi
     */
    private function option(array $params, string $name): ?string
    {
        $value = $params[$name] ?? CLI::getOption($name);

        if (! is_string($value)) {
            $prefix = $name . '=';

            foreach ($params as $key => $candidate) {
                if (is_string($key) && str_starts_with($key, $prefix)) {
                    $value = substr($key, strlen($prefix));
                    break;
                }
            }
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Mengubah opsi ID menjadi bilangan positif.
     *
     * @param array<array-key, string|null> $params opsi command
     * @param string                        $name   nama opsi
     *
     * @return int|null|false ID positif, null bila kosong, atau false bila tidak valid
     */
    private function positiveOption(array $params, string $name): int|null|false
    {
        $value = $this->option($params, $name);

        if ($value === null) {
            return null;
        }

        if (! ctype_digit($value) || (int) $value <= 0) {
            return false;
        }

        return (int) $value;
    }

    /**
     * Mengurai tanggal secara ketat.
     *
     * @param string $value tanggal `Y-m-d`
     *
     * @return DateTimeImmutable|null tanggal, atau null bila tidak valid
     */
    private function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(self::DATE_INPUT_FORMAT, $value);

        if (! $date instanceof DateTimeImmutable || $date->format(self::DATE_FORMAT) !== $value) {
            return null;
        }

        return $date;
    }

    /**
     * Membuat waktu sekarang pada zona aplikasi.
     *
     * @return DateTimeImmutable waktu aplikasi (`Asia/Jakarta`)
     */
    private function now(): DateTimeImmutable
    {
        $app = config(App::class);

        return new DateTimeImmutable('now', new DateTimeZone($app->appTimezone));
    }
}
