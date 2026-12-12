<?php

declare(strict_types=1);

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Akses data jejak audit pada tabel `audit_logs`.
 *
 * Layer: Repository. Service menentukan aksi dan nilai lama/baru; repository
 * hanya menyimpan JSON dan identitas pelaku.
 *
 * Aturan bisnis: docs/PRD.md §2.5 dan docs/BUSINESS_RULES.md §5.
 */
final class AuditLogRepository
{
    /**
     * @param BaseConnection<mixed, mixed> $db koneksi database aplikasi
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Mencatat satu peristiwa audit.
     *
     * @param int|null             $userId    ID pengguna pelaku, atau null untuk proses sistem
     * @param string               $action    nama aksi, misalnya `attendance_override`
     * @param string               $entity    nama entitas, misalnya `attendance_daily`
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
        $this->db->table('audit_logs')->insert([
            'user_id'    => $userId,
            'action'     => $action,
            'entity'     => $entity,
            'entity_id'  => $entityId,
            'old_values' => $oldValues === null ? null : $this->encode($oldValues),
            'new_values' => $newValues === null ? null : $this->encode($newValues),
            'ip_address' => $ipAddress,
            'created_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Mengubah array menjadi JSON untuk kolom `old_values`/`new_values`.
     *
     * @param array<string, mixed> $values nilai yang akan disimpan
     *
     * @return string JSON tanpa escape unicode
     */
    private function encode(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
