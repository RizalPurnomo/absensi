<?php

declare(strict_types=1);

namespace App\Domain\Attendance;

use DateTimeImmutable;

/**
 * Memilih tap yang sah untuk satu atau beberapa tanggal kerja.
 *
 * Layer: Domain. Tap disaring ke window, diurutkan naik, lalu dideduplikasi.
 * Bila dua window saling tumpang tindih, setiap tap hanya diklaim oleh satu
 * tanggal: tanggal yang batas jadwalnya (jam masuk atau pulang) paling dekat
 * dengan tap, dan tanggal yang lebih awal bila jaraknya sama (BUSINESS_RULES
 * bagian 4.1).
 *
 * Aturan bisnis: docs/BUSINESS_RULES.md bagian 4.1.
 */
final class PunchResolver
{
    /**
     * @param Policy $policy kebijakan deduplikasi tap
     */
    public function __construct(private readonly Policy $policy)
    {
    }

    /**
     * Menyaring tap ke satu window, mengurutkan, lalu membuang tap ganda.
     *
     * Dipakai bila pemanggil sudah mengetahui window satu tanggal dan tidak
     * perlu membagi tap antar-window yang tumpang tindih.
     *
     * @param list<DateTimeImmutable> $punches     semua tap pegawai di sekitar tanggal kerja (boleh tak terurut)
     * @param DateTimeImmutable       $windowStart awal window (inklusif)
     * @param DateTimeImmutable       $windowEnd   akhir window (inklusif)
     *
     * @return list<DateTimeImmutable> tap sah, terurut naik
     *
     * Contoh: dedup 5 menit dengan tap 08:00, 08:03, 16:00 => 08:00, 16:00.
     */
    public function resolve(
        array $punches,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
    ): array {
        $inWindow = array_values(array_filter(
            $punches,
            static fn (DateTimeImmutable $punch): bool => $punch >= $windowStart && $punch <= $windowEnd,
        ));

        return $this->sortedAndDeduped($inWindow);
    }

    /**
     * Membagi tap ke beberapa window yang mungkin saling tumpang tindih.
     *
     * Tap di luar seluruh window dibuang. Tap yang berada di beberapa window
     * diklaim satu tanggal saja sesuai aturan jarak batas jadwal; deduplikasi
     * dilakukan per tanggal setelah klaim.
     *
     * @param list<DateTimeImmutable> $punches semua tap pegawai (boleh tak terurut)
     * @param list<PunchWindow>       $windows window tanggal kerja yang sedang dihitung
     *
     * @return array<string, list<DateTimeImmutable>> peta tanggal kerja `Y-m-d` ke tap sah terurut
     *
     * Contoh: tap 23:00 tanggal 7 dengan dua window bertumpuk lebih dekat ke
     * jadwal tanggal 7, sedangkan tap 00:30 tanggal 8 lebih dekat ke tanggal 8.
     */
    public function resolveAcross(array $punches, array $windows): array
    {
        /** @var array<string, list<DateTimeImmutable>> $groups */
        $groups = [];

        foreach ($windows as $window) {
            $groups[$window->key()] = [];
        }

        foreach ($punches as $punch) {
            $owner = $this->ownerWindow($punch, $windows);

            if ($owner === null) {
                continue;
            }

            $groups[$owner->key()][] = $punch;
        }

        return array_map(
            fn (array $group): array => $this->sortedAndDeduped($group),
            $groups,
        );
    }

    /**
     * Memilih window pemilik sebuah tap.
     *
     * @param DateTimeImmutable $punch   waktu tap
     * @param list<PunchWindow> $windows seluruh window yang sedang dihitung
     *
     * @return PunchWindow|null window terdekat, atau null bila tap di luar semua window
     */
    private function ownerWindow(DateTimeImmutable $punch, array $windows): ?PunchWindow
    {
        $owner    = null;
        $distance = PHP_INT_MAX;

        foreach ($windows as $window) {
            if (! $window->contains($punch)) {
                continue;
            }

            $candidateDistance = $window->boundaryDistanceMinutes($punch);
            $isCloser          = $candidateDistance < $distance;
            $isEarlierOnTie    = $candidateDistance === $distance
                && $owner !== null
                && $window->workDate < $owner->workDate;

            if ($isCloser || $isEarlierOnTie) {
                $owner    = $window;
                $distance = $candidateDistance;
            }
        }

        return $owner;
    }

    /**
     * Mengurutkan tap naik lalu membuang tap yang terlalu berdekatan.
     *
     * @param list<DateTimeImmutable> $punches tap yang sudah masuk window
     *
     * @return list<DateTimeImmutable> tap sah terurut
     */
    private function sortedAndDeduped(array $punches): array
    {
        usort($punches, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);

        $kept     = [];
        $lastKept = null;

        foreach ($punches as $punch) {
            $isFarEnough = $lastKept === null
                || Minutes::between($lastKept, $punch) >= $this->policy->punchDedupeMinutes;

            if (! $isFarEnough) {
                continue;
            }

            $kept[]   = $punch;
            $lastKept = $punch;
        }

        return $kept;
    }
}
