<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditActor;
use App\Repositories\AuditLogRepository;
use DateTimeImmutable;

/**
 * Helper pencatatan jejak audit untuk seluruh perubahan data.
 *
 * Layer: Service. Service domain memanggil helper ini setelah perubahan
 * berhasil disimpan; repository hanya menuliskan baris `audit_logs`. Helper
 * menyediakan operasi create/update/delete yang hanya menuliskan field yang
 * benar-benar berubah, serta operasi generik untuk aksi khusus seperti
 * override kehadiran, kunci periode, dan perubahan settings.
 *
 * Aturan bisnis: docs/PRD.md §2.5 dan docs/BUSINESS_RULES.md §5.
 */
final class AuditService
{
    /** Akhiran aksi untuk penambahan data. */
    private const ACTION_CREATE = '_create';

    /** Akhiran aksi untuk perubahan data. */
    private const ACTION_UPDATE = '_update';

    /** Akhiran aksi untuk penghapusan data. */
    private const ACTION_DELETE = '_delete';

    /**
     * @param AuditLogRepository $repository akses tulis tabel `audit_logs`
     */
    public function __construct(private readonly AuditLogRepository $repository)
    {
    }

    /**
     * Mencatat satu peristiwa audit apa adanya tanpa perhitungan selisih.
     *
     * Dipakai untuk aksi yang memiliki bentuk nilai lama/baru khusus, seperti
     * override kehadiran, kunci periode payroll, dan perubahan settings.
     *
     * @param int|null             $userId    ID pengguna pelaku, atau null untuk proses sistem
     * @param string               $action    nama aksi, misalnya `attendance_override`
     * @param string               $entity    nama entitas/tabel, misalnya `attendance_daily`
     * @param string|null          $entityId  ID entitas dalam bentuk teks
     * @param array<string, mixed>|null $oldValues nilai sebelum perubahan
     * @param array<string, mixed>|null $newValues nilai sesudah perubahan
     * @param string|null          $ipAddress alamat IP pelaku
     * @param DateTimeImmutable    $now       waktu pencatatan
     */
    public function record(
        ?int $userId,
        string $action,
        string $entity,
        ?string $entityId,
        ?array $oldValues,
        ?array $newValues,
        ?string $ipAddress,
        DateTimeImmutable $now,
    ): void {
        $this->repository->record(
            $userId,
            $action,
            $entity,
            $entityId,
            $oldValues,
            $newValues,
            $ipAddress,
            $now,
        );
    }

    /**
     * Mencatat penambahan satu baris master.
     *
     * @param string               $entity   nama entitas/tabel
     * @param int|string           $entityId ID baris yang dibuat
     * @param array<string, mixed> $newValues nilai baris baru
     * @param AuditActor           $actor    pelaku perubahan
     * @param DateTimeImmutable    $now      waktu pencatatan
     *
     * Contoh: `created('departments', 7, ['code' => 'IT'], $actor, $now)`.
     */
    public function created(
        string $entity,
        int|string $entityId,
        array $newValues,
        AuditActor $actor,
        DateTimeImmutable $now,
    ): void {
        $this->record(
            $actor->userId,
            $entity . self::ACTION_CREATE,
            $entity,
            (string) $entityId,
            null,
            $newValues,
            $actor->ipAddress,
            $now,
        );
    }

    /**
     * Mencatat perubahan master dengan hanya field yang berubah.
     *
     * Bila tidak ada nilai yang berubah, tidak ada baris audit yang ditulis
     * karena tidak ada perubahan data yang perlu dipertanggungjawabkan.
     *
     * @param string               $entity    nama entitas/tabel
     * @param int|string           $entityId  ID baris yang diubah
     * @param array<string, mixed> $oldValues nilai sebelum perubahan
     * @param array<string, mixed> $newValues nilai sesudah perubahan
     * @param AuditActor           $actor     pelaku perubahan
     * @param DateTimeImmutable    $now       waktu pencatatan
     *
     * Contoh: nama berubah dari `SDM` menjadi `HRD` => old `['name' => 'SDM']`,
     * new `['name' => 'HRD']`.
     */
    public function updated(
        string $entity,
        int|string $entityId,
        array $oldValues,
        array $newValues,
        AuditActor $actor,
        DateTimeImmutable $now,
    ): void {
        $changes = $this->diff($oldValues, $newValues);

        if ($changes['old'] === [] && $changes['new'] === []) {
            return;
        }

        $this->record(
            $actor->userId,
            $entity . self::ACTION_UPDATE,
            $entity,
            (string) $entityId,
            $changes['old'],
            $changes['new'],
            $actor->ipAddress,
            $now,
        );
    }

    /**
     * Mencatat penghapusan satu baris master.
     *
     * @param string               $entity    nama entitas/tabel
     * @param int|string           $entityId  ID baris yang dihapus
     * @param array<string, mixed> $oldValues nilai baris sebelum dihapus
     * @param AuditActor           $actor     pelaku perubahan
     * @param DateTimeImmutable    $now       waktu pencatatan
     */
    public function deleted(
        string $entity,
        int|string $entityId,
        array $oldValues,
        AuditActor $actor,
        DateTimeImmutable $now,
    ): void {
        $this->record(
            $actor->userId,
            $entity . self::ACTION_DELETE,
            $entity,
            (string) $entityId,
            $oldValues,
            null,
            $actor->ipAddress,
            $now,
        );
    }

    /**
     * Menghitung field yang berubah antara nilai lama dan nilai baru.
     *
     * Perbandingan menormalkan skalar menjadi teks agar nilai database
     * (`"1"`, `"0"`) dan nilai form (`1`, `false`) tidak dianggap berubah.
     * Array seperti komposisi hari pola dibandingkan lewat JSON.
     *
     * @param array<string, mixed> $oldValues nilai sebelum perubahan
     * @param array<string, mixed> $newValues nilai sesudah perubahan
     *
     * @return array{old: array<string, mixed>, new: array<string, mixed>}
     *         pasangan nilai lama/baru untuk field yang berubah saja
     */
    public function diff(array $oldValues, array $newValues): array
    {
        $changedOld = [];
        $changedNew = [];

        foreach ($newValues as $field => $newValue) {
            $oldValue = $oldValues[$field] ?? null;

            if ($this->normalize($oldValue) === $this->normalize($newValue)) {
                continue;
            }

            $changedOld[$field] = $oldValue;
            $changedNew[$field] = $newValue;
        }

        return ['old' => $changedOld, 'new' => $changedNew];
    }

    /**
     * Menormalkan nilai agar perbandingan selisih tidak bergantung tipe data.
     *
     * @param mixed $value nilai mentah dari database atau form
     *
     * @return string representasi teks yang stabil untuk perbandingan
     */
    private function normalize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            return (string) json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        $text = (string) $value;

        // Kolom TIME MySQL mengembalikan `HH:MM:SS`, sedangkan form memakai
        // `HH:MM`; keduanya harus dianggap nilai yang sama.
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $text) === 1) {
            return substr($text, 0, 5);
        }

        return $text;
    }
}
