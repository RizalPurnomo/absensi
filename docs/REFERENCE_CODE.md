Kode acuan untuk domain inti dan parser ADMS. Tujuannya dua: memberi agent logika yang sudah dirancang, sekaligus **contoh gaya penulisan** yang harus ditiru (docblock Indonesia di setiap class/method, type hint eksplisit, `readonly`, `enum`, `match`, early return). Kode ini belum dijalankan terhadap PHPStan atau PHPUnit; agent wajib memverifikasinya dengan tes pada BUSINESS_RULES §6 dan memperbaiki bila ada yang gagal. Bagian yang belum disertakan: `PolicyFactory`, `DayContextBuilder`, `AdmsService`, aturan klaim tap pada window tumpang tindih (dikerjakan di T-016, T-017, T-019, T-006).

### 9.1 `app/Domain/Attendance/Minutes.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Utilitas selisih waktu dalam menit untuk seluruh perhitungan absensi.
 *
 * Layer: Domain (PHP murni). Detik sengaja diabaikan: kedua waktu dipotong ke
 * batas menit sebelum dibandingkan (BUSINESS_RULES §1).
 */
final class Minutes
{
    private const SECONDS_PER_MINUTE = 60;

    /**
     * Menghitung selisih menit bertanda dari $from ke $to.
     *
     * @param DateTimeImmutable $from waktu awal
     * @param DateTimeImmutable $to   waktu akhir
     *
     * @return int positif bila $to setelah $from, negatif bila sebelumnya
     *
     * Contoh: 08:00:00 ke 08:10:59 = 10 (detik diabaikan); 16:05 ke 16:00 = -5.
     */
    public static function between(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return intdiv($to->getTimestamp(), self::SECONDS_PER_MINUTE)
            - intdiv($from->getTimestamp(), self::SECONDS_PER_MINUTE);
    }
}
```

### 9.2 Enum dan Policy (`app/Domain/Attendance/`)

```php
<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

/**
 * Status akhir satu hari kerja; nilainya disimpan di attendance_daily.status.
 *
 * Terlambat dan pulang cepat BUKAN status, melainkan angka menit (BUSINESS_RULES §3).
 */
enum AttendanceStatus: string
{
    case Present    = 'HADIR';       // hadir dengan tap masuk dan pulang
    case Absent     = 'ALPHA';       // tidak hadir tanpa keterangan
    case Incomplete = 'INCOMPLETE';  // hanya satu tap; perlu dikoreksi HR
    case Holiday    = 'LIBUR';       // tanggal merah
    case DayOff     = 'OFF';         // tidak ada jadwal shift
    case Exception  = 'EXCEPTION';   // sakit/izin/cuti/dinas seharian (jenis di exception_type_id)
    case Pending    = 'PENDING';     // belum lewat batas penetapan alpha
}

/**
 * Cara menghitung keterlambatan bila melewati toleransi (settings.late_mode).
 */
enum LateMode: string
{
    case FromStart  = 'from_start';   // seluruh menit sejak jam masuk dihitung
    case ExcessOnly = 'excess_only';  // hanya kelebihan di atas toleransi
}

/**
 * Kebijakan global yang memengaruhi kalkulasi; dibangun dari tabel settings
 * oleh PolicyFactory. Nilai default sama dengan PRD §2.6.
 */
final readonly class Policy
{
    public function __construct(
        public LateMode $lateMode = LateMode::FromStart,
        public int $alphaGraceMinutes = 120,
        public int $punchDedupeMinutes = 5,
        public bool $singlePunchAsAbsent = false,
        public int $offDayOvertimeMinMinutes = 30,
        public int $offDayOvertimeStepMinutes = 30,
    ) {
    }
}
```

Catatan: tiap enum/class berada di file sendiri (`AttendanceStatus.php`, `LateMode.php`, `Policy.php`); digabung di sini hanya agar ringkas.

### 9.3 `app/Domain/Attendance/ShiftSpec.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Salinan baca-saja aturan sebuah shift (dari tabel shifts) yang dipakai kalkulasi.
 *
 * Layer: Domain. Semua jam disimpan sebagai teks 'HH:MM:SS'; method *On() mengubahnya
 * menjadi waktu absolut pada tanggal kerja tertentu.
 */
final readonly class ShiftSpec
{
    public function __construct(
        public int $id,
        public string $startTime,
        public string $endTime,
        public bool $isOvernight,
        public int $checkinOpenBeforeMinutes,
        public int $checkoutCloseAfterMinutes,
        public int $lateToleranceMinutes,
        public int $earlyLeaveToleranceMinutes,
        public ?string $breakStart,
        public int $breakMinutes,
        public int $minWorkMinutes,
        public int $overtimeMinMinutes,
        public int $overtimeStepMinutes,
    ) {
    }

    /**
     * Jam masuk resmi pada tanggal kerja tertentu.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     */
    public function startOn(DateTimeImmutable $workDate): DateTimeImmutable
    {
        return $workDate->modify($this->startTime);
    }

    /**
     * Jam pulang resmi; untuk shift lintas hari jatuh pada hari berikutnya.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     */
    public function endOn(DateTimeImmutable $workDate): DateTimeImmutable
    {
        $end = $workDate->modify($this->endTime);

        return $this->isOvernight ? $end->modify('+1 day') : $end;
    }

    /**
     * Window tempat tap dianggap milik tanggal kerja ini (BUSINESS_RULES §4.1).
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable} [awal, akhir] window
     */
    public function windowOn(DateTimeImmutable $workDate): array
    {
        return [
            $this->startOn($workDate)->modify(sprintf('-%d minutes', $this->checkinOpenBeforeMinutes)),
            $this->endOn($workDate)->modify(sprintf('+%d minutes', $this->checkoutCloseAfterMinutes)),
        ];
    }

    /**
     * Jendela istirahat pada tanggal kerja ini, atau null bila shift tanpa istirahat.
     *
     * @param DateTimeImmutable $workDate tanggal kerja (jam 00:00:00)
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null [mulai, selesai]
     */
    public function breakWindowOn(DateTimeImmutable $workDate): ?array
    {
        if ($this->breakStart === null || $this->breakMinutes <= 0) {
            return null;
        }

        $from = $workDate->modify($this->breakStart);
        if ($this->isOvernight && $from < $this->startOn($workDate)) {
            $from = $from->modify('+1 day'); // istirahat setelah tengah malam
        }

        return [$from, $from->modify(sprintf('+%d minutes', $this->breakMinutes))];
    }
}
```

### 9.4 `DayContext` dan `DayResult`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Seluruh masukan yang dibutuhkan untuk menghitung satu hari satu pegawai.
 *
 * Dirakit oleh DayContextBuilder (Service); Calculator tidak pernah membaca database.
 */
final readonly class DayContext
{
    /**
     * @param DateTimeImmutable       $workDate               tanggal kerja (jam 00:00:00)
     * @param ShiftSpec|null          $shift                  shift terjadwal; null = hari off
     * @param bool                    $isHoliday              true bila tanggal merah berlaku dan jadwal tidak bertanda override_holiday
     * @param int|null                $fullDayExceptionTypeId jenis exception seharian yang disetujui, bila ada
     * @param list<DateTimeImmutable> $punches                tap terurut, dalam window, sudah di-dedup (hasil PunchResolver)
     * @param DateTimeImmutable|null  $effectiveStart         jam masuk efektif akibat exception parsial; null = pakai jadwal shift
     * @param DateTimeImmutable|null  $effectiveEnd           jam pulang efektif akibat exception parsial; null = pakai jadwal shift
     */
    public function __construct(
        public DateTimeImmutable $workDate,
        public ?ShiftSpec $shift,
        public bool $isHoliday,
        public ?int $fullDayExceptionTypeId,
        public array $punches,
        public ?DateTimeImmutable $effectiveStart = null,
        public ?DateTimeImmutable $effectiveEnd = null,
    ) {
    }
}

/**
 * Hasil kalkulasi satu hari; dipetakan 1:1 ke kolom attendance_daily oleh CalculationService.
 */
final readonly class DayResult
{
    public function __construct(
        public AttendanceStatus $status,
        public ?DateTimeImmutable $firstIn = null,
        public ?DateTimeImmutable $lastOut = null,
        public int $punchCount = 0,
        public int $lateMinutes = 0,
        public int $earlyLeaveMinutes = 0,
        public int $workMinutes = 0,
        public int $overtimeMinutes = 0,
        public ?int $exceptionTypeId = null,
    ) {
    }
}
```

### 9.5 `app/Domain/Attendance/PunchResolver.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Memilih tap yang sah untuk satu tanggal kerja: dalam window, terurut, tanpa duplikat.
 *
 * Layer: Domain. Aturan klaim tap pada window yang tumpang tindih antar-hari
 * (BUSINESS_RULES §4.1) ditambahkan pada task T-017.
 */
final class PunchResolver
{
    public function __construct(private readonly Policy $policy)
    {
    }

    /**
     * Menyaring tap ke window, mengurutkan, lalu membuang tap ganda.
     *
     * @param list<DateTimeImmutable> $punches     semua tap pegawai di sekitar tanggal kerja (boleh tak terurut)
     * @param DateTimeImmutable       $windowStart awal window (inklusif)
     * @param DateTimeImmutable       $windowEnd   akhir window (inklusif)
     *
     * @return list<DateTimeImmutable> tap sah, terurut naik
     */
    public function resolve(array $punches, DateTimeImmutable $windowStart, DateTimeImmutable $windowEnd): array
    {
        $inWindow = array_values(array_filter(
            $punches,
            static fn (DateTimeImmutable $punch): bool => $punch >= $windowStart && $punch <= $windowEnd,
        ));
        usort($inWindow, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);

        return $this->dedupe($inWindow);
    }

    /**
     * Membuang tap yang berjarak kurang dari punchDedupeMinutes dari tap terakhir yang dipertahankan.
     *
     * Contoh (dedup 5 menit): 08:00, 08:03, 16:00 => 08:00, 16:00.
     *
     * @param list<DateTimeImmutable> $sortedPunches tap terurut naik
     *
     * @return list<DateTimeImmutable>
     */
    private function dedupe(array $sortedPunches): array
    {
        $kept = [];
        $lastKept = null;

        foreach ($sortedPunches as $punch) {
            $isFarEnough = $lastKept === null
                || Minutes::between($lastKept, $punch) >= $this->policy->punchDedupeMinutes;

            if ($isFarEnough) {
                $kept[] = $punch;
                $lastKept = $punch;
            }
        }

        return $kept;
    }
}
```

### 9.6 `app/Domain/Attendance/AttendanceCalculator.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Mesin kalkulasi kehadiran satu hari: menentukan status, menit terlambat, pulang cepat,
 * durasi kerja efektif, dan lembur.
 *
 * Layer: Domain (PHP murni, tanpa database). Aturan lengkap: BUSINESS_RULES §3–§4.
 * Waktu "sekarang" selalu disuntikkan agar perilaku dapat dites.
 */
final class AttendanceCalculator
{
    public function __construct(private readonly Policy $policy)
    {
    }

    /**
     * Menghitung hasil satu hari berdasarkan urutan prioritas BUSINESS_RULES §3.
     *
     * Libur/off berada di atas exception supaya cuti yang melewati tanggal merah
     * tidak memotong jatah cuti.
     *
     * @param DayContext        $context konteks hari (jadwal, libur, exception, tap)
     * @param DateTimeImmutable $now     waktu sekarang, untuk membedakan PENDING dan ALPHA
     */
    public function calculate(DayContext $context, DateTimeImmutable $now): DayResult
    {
        $shift = $context->shift;

        if ($shift === null || $context->isHoliday) {
            return $this->calculateNonWorkDay($context);
        }

        if ($context->fullDayExceptionTypeId !== null) {
            return new DayResult(
                AttendanceStatus::Exception,
                punchCount: count($context->punches),
                exceptionTypeId: $context->fullDayExceptionTypeId,
            );
        }

        return $this->calculateWorkday($context, $shift, $now);
    }

    /**
     * Hari off/libur: status tetap OFF/LIBUR; bila ada >= 2 tap, hitung lembur hari libur.
     *
     * Aturan bisnis: BUSINESS_RULES §4.6 (tanpa potongan istirahat).
     */
    private function calculateNonWorkDay(DayContext $context): DayResult
    {
        $status = $context->isHoliday ? AttendanceStatus::Holiday : AttendanceStatus::DayOff;
        $count = count($context->punches);

        if ($count < 2) {
            return new DayResult($status, firstIn: $context->punches[0] ?? null, punchCount: $count);
        }

        $in = $context->punches[0];
        $out = $context->punches[$count - 1];
        $worked = Minutes::between($in, $out);

        return new DayResult(
            $status,
            $in,
            $out,
            $count,
            workMinutes: $worked,
            overtimeMinutes: $this->floorToStep(
                $worked,
                $this->policy->offDayOvertimeMinMinutes,
                $this->policy->offDayOvertimeStepMinutes,
            ),
        );
    }

    /**
     * Hari kerja terjadwal tanpa exception seharian.
     *
     * Aturan bisnis: BUSINESS_RULES §3 butir 4 dan §4.2–§4.5.
     */
    private function calculateWorkday(DayContext $context, ShiftSpec $shift, DateTimeImmutable $now): DayResult
    {
        $start = $context->effectiveStart ?? $shift->startOn($context->workDate);
        $end = $context->effectiveEnd ?? $shift->endOn($context->workDate);
        $count = count($context->punches);

        if ($count === 0) {
            return new DayResult($this->statusWithoutPunch($end, $now));
        }

        if ($count === 1) {
            return new DayResult(
                $this->policy->singlePunchAsAbsent ? AttendanceStatus::Absent : AttendanceStatus::Incomplete,
                firstIn: $context->punches[0],
                punchCount: 1,
            );
        }

        $in = $context->punches[0];
        $out = $context->punches[$count - 1];
        $workMinutes = $this->workMinutes($shift, $context->workDate, $start, $end, $in, $out);

        return new DayResult(
            status: $workMinutes < $shift->minWorkMinutes ? AttendanceStatus::Absent : AttendanceStatus::Present,
            firstIn: $in,
            lastOut: $out,
            punchCount: $count,
            lateMinutes: $this->lateMinutes($start, $in, $shift),
            earlyLeaveMinutes: $this->earlyLeaveMinutes($end, $out, $shift),
            workMinutes: $workMinutes,
            overtimeMinutes: $this->floorToStep(
                max(0, Minutes::between($end, $out)),
                $shift->overtimeMinMinutes,
                $shift->overtimeStepMinutes,
            ),
        );
    }

    /**
     * Menentukan status hari tanpa tap sama sekali: PENDING atau ALPHA.
     *
     * Aturan bisnis: BUSINESS_RULES §3 butir 4 (batas = jam pulang + alphaGraceMinutes).
     *
     * @param DateTimeImmutable $shiftEnd jam pulang efektif
     * @param DateTimeImmutable $now      waktu sekarang
     */
    private function statusWithoutPunch(DateTimeImmutable $shiftEnd, DateTimeImmutable $now): AttendanceStatus
    {
        $cutoff = $shiftEnd->modify(sprintf('+%d minutes', $this->policy->alphaGraceMinutes));

        return $now > $cutoff ? AttendanceStatus::Absent : AttendanceStatus::Pending;
    }

    /**
     * Menghitung menit keterlambatan pegawai pada satu hari kerja.
     *
     * Aturan bisnis: BUSINESS_RULES §4.2 (toleransi dan mode hitung terlambat).
     *
     * @param DateTimeImmutable $start jam masuk efektif
     * @param DateTimeImmutable $in    tap masuk pertama
     * @param ShiftSpec         $shift shift yang berlaku
     *
     * @return int menit terlambat (0 jika tepat waktu atau dalam toleransi)
     *
     * Contoh: masuk 08:25, jam masuk 08:00, toleransi 10, mode from_start => 25.
     */
    private function lateMinutes(DateTimeImmutable $start, DateTimeImmutable $in, ShiftSpec $shift): int
    {
        $raw = max(0, Minutes::between($start, $in));

        return match (true) {
            $raw <= $shift->lateToleranceMinutes => 0,
            $this->policy->lateMode === LateMode::ExcessOnly => $raw - $shift->lateToleranceMinutes,
            default => $raw,
        };
    }

    /**
     * Menghitung menit pulang lebih awal dari jam pulang efektif.
     *
     * Aturan bisnis: BUSINESS_RULES §4.3.
     *
     * @return int menit pulang cepat (0 jika masih dalam toleransi)
     *
     * Contoh: pulang 15:30, jam pulang 16:00, toleransi 0 => 30.
     */
    private function earlyLeaveMinutes(DateTimeImmutable $end, DateTimeImmutable $out, ShiftSpec $shift): int
    {
        $raw = max(0, Minutes::between($out, $end));

        return $raw > $shift->earlyLeaveToleranceMinutes ? $raw : 0;
    }

    /**
     * Menghitung durasi kerja efektif: dipotong ke jam jadwal, dikurangi irisan istirahat.
     *
     * Aturan bisnis: BUSINESS_RULES §4.4. Datang lebih awal / pulang lebih lambat
     * tidak menambah durasi reguler.
     *
     * @return int menit kerja efektif (tidak pernah negatif)
     *
     * Contoh: 07:55–16:05, jadwal 08:00–16:00, istirahat 60 menit => 420.
     */
    private function workMinutes(
        ShiftSpec $shift,
        DateTimeImmutable $workDate,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        DateTimeImmutable $in,
        DateTimeImmutable $out,
    ): int {
        $from = max($in, $start);
        $to = min($out, $end);
        $gross = max(0, Minutes::between($from, $to));

        return max(0, $gross - $this->breakOverlapMinutes($shift, $workDate, $from, $to));
    }

    /**
     * Menghitung irisan menit antara rentang kerja [$from, $to] dan jendela istirahat shift.
     *
     * @return int menit istirahat yang berada di dalam rentang kerja (0 bila tanpa istirahat)
     */
    private function breakOverlapMinutes(
        ShiftSpec $shift,
        DateTimeImmutable $workDate,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): int {
        $break = $shift->breakWindowOn($workDate);
        if ($break === null) {
            return 0;
        }

        [$breakStart, $breakEnd] = $break;

        return max(0, Minutes::between(max($from, $breakStart), min($to, $breakEnd)));
    }

    /**
     * Membulatkan menit ke bawah ke kelipatan step, dengan ambang minimum.
     *
     * Aturan bisnis: BUSINESS_RULES §4.5 dan §4.6.
     *
     * @param int $minutes menit mentah
     * @param int $minimum di bawah nilai ini hasilnya 0
     * @param int $step    kelipatan pembulatan; 0 = tanpa pembulatan
     *
     * Contoh: 130 menit, minimum 30, step 30 => 120; 20 menit => 0.
     */
    private function floorToStep(int $minutes, int $minimum, int $step): int
    {
        if ($minutes < $minimum) {
            return 0;
        }

        return $step > 0 ? intdiv($minutes, $step) * $step : $minutes;
    }
}
```

### 9.7 `app/Libraries/Adms/AdmsParser.php`

```php
<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

use DateTimeImmutable;

/**
 * Satu tap hasil parsing baris ATTLOG.
 */
final readonly class AttlogRecord
{
    public function __construct(
        public string $pin,
        public DateTimeImmutable $punchTime,
        public ?int $statusCode,
        public ?int $verifyType,
        public ?string $workCode,
        public string $rawLine,
    ) {
    }
}

/**
 * Hasil parsing satu body ATTLOG: baris valid dan baris yang ditolak.
 */
final readonly class AttlogParseResult
{
    /**
     * @param list<AttlogRecord> $records       baris valid
     * @param list<string>       $rejectedLines baris tidak valid (untuk dicatat ke log)
     */
    public function __construct(public array $records, public array $rejectedLines)
    {
    }
}

/**
 * Parser payload ADMS dari mesin absensi (ATTLOG dan hasil perintah).
 *
 * Layer: Library (PHP murni, tanpa database). Toleran: baris rusak ditolak satu per satu
 * dan tidak pernah menggagalkan seluruh batch (ADMS_PROTOCOL §5.4).
 */
final class AdmsParser
{
    private const FIELD_SEPARATOR = "\t";
    private const PIN_PATTERN = '/^[A-Za-z0-9_-]{1,20}$/';
    private const TIME_FORMAT = '!Y-m-d H:i:s';

    /**
     * Mengurai body POST table=ATTLOG menjadi daftar tap.
     *
     * @param string $body isi request; satu tap per baris, kolom dipisah TAB
     *
     * Contoh baris valid: 1001 TAB 2026-11-04 07:52:10 TAB 0 TAB 1 TAB 0
     */
    public function parseAttlog(string $body): AttlogParseResult
    {
        $records = [];
        $rejected = [];

        foreach ($this->splitLines($body) as $line) {
            $record = $this->parseAttlogLine($line);

            if ($record === null) {
                $rejected[] = $line;
                continue;
            }

            $records[] = $record;
        }

        return new AttlogParseResult($records, $rejected);
    }

    /**
     * Mengurai body POST /iclock/devicecmd menjadi daftar hasil perintah.
     *
     * @param string $body satu atau lebih baris berformat ID=<id>&Return=<kode>&CMD=<nama>
     *
     * @return list<array{id: int, returnCode: int}>
     */
    public function parseCommandResults(string $body): array
    {
        $results = [];

        foreach ($this->splitLines($body) as $line) {
            parse_str($line, $fields);

            if (isset($fields['ID'], $fields['Return'])) {
                $results[] = ['id' => (int) $fields['ID'], 'returnCode' => (int) $fields['Return']];
            }
        }

        return $results;
    }

    /**
     * Memecah teks menjadi baris (CRLF/LF), memangkas spasi, membuang baris kosong.
     *
     * @return list<string>
     */
    private function splitLines(string $body): array
    {
        $lines = preg_split('/\R/', $body) ?: [];

        return array_values(array_filter(
            array_map('trim', $lines),
            static fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * Mengurai satu baris ATTLOG; mengembalikan null bila PIN atau waktu tidak valid.
     */
    private function parseAttlogLine(string $line): ?AttlogRecord
    {
        $fields = explode(self::FIELD_SEPARATOR, $line);

        if (count($fields) < 2) {
            return null;
        }

        $pin = trim($fields[0]);
        $punchTime = $this->parseTime(trim($fields[1]));

        if (preg_match(self::PIN_PATTERN, $pin) !== 1 || $punchTime === null) {
            return null;
        }

        return new AttlogRecord(
            pin: $pin,
            punchTime: $punchTime,
            statusCode: $this->toNullableInt($fields[2] ?? null),
            verifyType: $this->toNullableInt($fields[3] ?? null),
            workCode: $this->toNullableString($fields[4] ?? null),
            rawLine: $line,
        );
    }

    /**
     * Mengurai waktu format ketat Y-m-d H:i:s; menolak tanggal tidak valid (mis. 2026-02-31).
     */
    private function parseTime(string $value): ?DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $value);
        $errors = DateTimeImmutable::getLastErrors();
        $hasProblem = $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);

        return ($time === false || $hasProblem) ? null : $time;
    }

    /** Mengubah teks numerik menjadi int; selain itu null. */
    private function toNullableInt(?string $value): ?int
    {
        $trimmed = trim((string) $value);

        return is_numeric($trimmed) ? (int) $trimmed : null;
    }

    /** Memangkas teks; string kosong menjadi null. */
    private function toNullableString(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
```

### 9.8 `app/Controllers/Adms/IclockController.php` (contoh controller tipis)

```php
<?php

declare(strict_types=1);

namespace App\Controllers\Adms;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Endpoint ADMS (/iclock/*) yang dipanggil langsung oleh mesin absensi.
 *
 * Layer: Controller. Hanya membaca parameter request lalu meneruskannya ke AdmsService;
 * seluruh logika (registrasi device, penyimpanan log, antrian) ada di service.
 * Semua respons berupa teks polos sesuai protokol (ADMS_PROTOCOL §5.2).
 */
final class IclockController extends BaseController
{
    /** Batas ukuran body yang diterima, dalam byte (2 MB). */
    private const MAX_BODY_BYTES = 2_097_152;

    /**
     * GET = handshake awal mesin; POST = pengiriman data (ATTLOG dll.).
     */
    public function cdata(): ResponseInterface
    {
        $serial = (string) $this->request->getGet('SN');

        if ($serial === '') {
            return $this->plain('ERROR', 400);
        }

        $service = service('admsService');

        if ($this->request->is('get')) {
            return $this->plain($service->handleHandshake(
                $serial,
                $this->request->getIPAddress(),
                (string) $this->request->getGet('pushver'),
            ));
        }

        $body = (string) $this->request->getBody();

        if (strlen($body) > self::MAX_BODY_BYTES) {
            return $this->plain('ERROR', 413);
        }

        return $this->plain($service->handlePush(
            $serial,
            (string) $this->request->getGet('table'),
            (string) $this->request->getGet('Stamp'),
            $body,
        ));
    }

    /**
     * Polling berkala mesin: sekaligus heartbeat dan pengambilan perintah tertunda.
     */
    public function getRequest(): ResponseInterface
    {
        return $this->plain(service('admsService')->handlePoll((string) $this->request->getGet('SN')));
    }

    /**
     * Laporan hasil eksekusi perintah dari mesin.
     */
    public function deviceCmd(): ResponseInterface
    {
        return $this->plain(service('admsService')->handleCommandResult(
            (string) $this->request->getGet('SN'),
            (string) $this->request->getBody(),
        ));
    }

    /**
     * Membuat respons teks polos dengan kode status tertentu.
     *
     * @param string $body   isi respons (mis. 'OK')
     * @param int    $status kode HTTP
     */
    private function plain(string $body, int $status = 200): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setContentType('text/plain')->setBody($body);
    }
}
```

Catatan implementasi: `AdmsService` didaftarkan di `Config\Services::admsService()`; filter `AdmsDeviceFilter` dipasang pada grup route `iclock` dan CSRF dikecualikan untuk `iclock/*` (task T-006). Bila `getRequest` bentrok dengan method bawaan CI4 pada versi terpasang, ubah namanya dan perbarui §5.2.

### 9.9 `tests/unit/Domain/AttendanceCalculatorTest.php`

```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Attendance\AttendanceCalculator;
use App\Domain\Attendance\DayContext;
use App\Domain\Attendance\DayResult;
use App\Domain\Attendance\LateMode;
use App\Domain\Attendance\Policy;
use App\Domain\Attendance\ShiftSpec;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Menguji AttendanceCalculator terhadap kasus uji BUSINESS_RULES §6.
 *
 * Shift acuan: Pagi 08:00–16:00, toleransi terlambat 10 menit, istirahat 12:00 selama 60 menit,
 * lembur minimal 30 menit dengan step 30. Tanggal kerja 2026-11-04.
 */
final class AttendanceCalculatorTest extends TestCase
{
    /**
     * Kasus hari kerja nomor 1–8: status dan seluruh angka harus persis sama dengan tabel §6.
     *
     * @param list<string> $taps jam tap (H:i) pada 2026-11-04
     */
    #[DataProvider('workdayCases')]
    public function testWorkday(array $taps, string $status, int $late, int $early, int $work, int $overtime): void
    {
        $result = $this->calculate($taps, '2026-11-05 09:00');

        self::assertSame($status, $result->status->value);
        self::assertSame($late, $result->lateMinutes);
        self::assertSame($early, $result->earlyLeaveMinutes);
        self::assertSame($work, $result->workMinutes);
        self::assertSame($overtime, $result->overtimeMinutes);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string, 2: int, 3: int, 4: int, 5: int}>
     */
    public static function workdayCases(): iterable
    {
        yield '1 tepat waktu, lembur di bawah minimum' => [['07:55', '16:05'], 'HADIR', 0, 0, 420, 0];
        yield '2 dalam toleransi' => [['08:08', '16:00'], 'HADIR', 0, 0, 420, 0];
        yield '3 terlambat' => [['08:25', '16:00'], 'HADIR', 25, 0, 395, 0];
        yield '4 pulang cepat' => [['08:00', '15:30'], 'HADIR', 0, 30, 390, 0];
        yield '5 terlambat dan pulang cepat' => [['08:30', '15:45'], 'HADIR', 30, 15, 375, 0];
        yield '6 lembur dibulatkan ke bawah' => [['07:50', '18:10'], 'HADIR', 0, 0, 420, 120];
        yield '7 hanya satu tap' => [['08:02'], 'INCOMPLETE', 0, 0, 0, 0];
        yield '8 tanpa tap, hari berikutnya' => [[], 'ALPHA', 0, 0, 0, 0];
    }

    /** Kasus 9: tanpa tap sebelum batas jam pulang + grace masih PENDING. */
    public function testNoPunchBeforeCutoffIsPending(): void
    {
        $result = $this->calculate([], '2026-11-04 17:00');

        self::assertSame('PENDING', $result->status->value);
    }

    /** Kasus 10: exception seharian mengalahkan hari kerja biasa. */
    public function testFullDayExceptionOverridesWorkday(): void
    {
        $result = $this->calculate([], '2026-11-05 09:00', exceptionTypeId: 1);

        self::assertSame('EXCEPTION', $result->status->value);
        self::assertSame(1, $result->exceptionTypeId);
    }

    /** Kasus 13 (inti): tanggal merah menang atas exception, sehingga cuti tidak terpotong. */
    public function testHolidayWinsOverException(): void
    {
        $result = $this->calculate([], '2026-11-05 09:00', isHoliday: true, exceptionTypeId: 1);

        self::assertSame('LIBUR', $result->status->value);
    }

    /** Kasus 14: mode excess_only hanya menghitung kelebihan di atas toleransi. */
    public function testExcessOnlyLateMode(): void
    {
        $policy = new Policy(lateMode: LateMode::ExcessOnly);
        $result = $this->calculate(['08:25', '16:00'], '2026-11-05 09:00', policy: $policy);

        self::assertSame(15, $result->lateMinutes);
    }

    /** Kasus 11: bekerja di hari off dihitung sebagai lembur penuh tanpa potongan istirahat. */
    public function testOffDayWorkCountsAsOvertime(): void
    {
        $punches = [new DateTimeImmutable('2026-11-08 09:00'), new DateTimeImmutable('2026-11-08 13:00')];
        $context = new DayContext(new DateTimeImmutable('2026-11-08'), null, false, null, $punches);

        $result = (new AttendanceCalculator(new Policy()))->calculate($context, new DateTimeImmutable('2026-11-09 09:00'));

        self::assertSame('OFF', $result->status->value);
        self::assertSame(240, $result->workMinutes);
        self::assertSame(240, $result->overtimeMinutes);
    }

    /**
     * Membangun DayContext hari kerja 2026-11-04 lalu menghitungnya.
     *
     * @param list<string> $taps jam tap (H:i)
     * @param string       $now  waktu sekarang (format Y-m-d H:i)
     */
    private function calculate(
        array $taps,
        string $now,
        ?Policy $policy = null,
        bool $isHoliday = false,
        ?int $exceptionTypeId = null,
    ): DayResult {
        $punches = array_map(
            static fn (string $time): DateTimeImmutable => new DateTimeImmutable('2026-11-04 ' . $time),
            $taps,
        );
        $context = new DayContext(
            new DateTimeImmutable('2026-11-04'),
            self::morningShift(),
            $isHoliday,
            $exceptionTypeId,
            $punches,
        );

        return (new AttendanceCalculator($policy ?? new Policy()))->calculate($context, new DateTimeImmutable($now));
    }

    /** Shift acuan untuk seluruh tes pada kelas ini. */
    private static function morningShift(): ShiftSpec
    {
        return new ShiftSpec(
            id: 1,
            startTime: '08:00:00',
            endTime: '16:00:00',
            isOvernight: false,
            checkinOpenBeforeMinutes: 180,
            checkoutCloseAfterMinutes: 360,
            lateToleranceMinutes: 10,
            earlyLeaveToleranceMinutes: 0,
            breakStart: '12:00:00',
            breakMinutes: 60,
            minWorkMinutes: 0,
            overtimeMinMinutes: 30,
            overtimeStepMinutes: 30,
        );
    }
}
```
