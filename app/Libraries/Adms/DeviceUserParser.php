<?php

declare(strict_types=1);

namespace App\Libraries\Adms;

/**
 * Parser payload USERINFO dari mesin absensi.
 *
 * Layer: Library (PHP murni, tanpa database). Parser menerima dua bentuk yang
 * umum dipakai firmware: kolom posisional dipisah TAB (`PIN`, `Name`, `Pri`,
 * `Passwd`, `Card`, `Grp`, `TZ`) dan pasangan `key=value`. Hanya PIN, nama, dan
 * privilege yang dibawa keluar; password dan card dibuang.
 *
 * Aturan bisnis: docs/ADMS_PROTOCOL.md §5.4. Baris rusak ditolak satu per satu
 * dan tidak pernah menggagalkan seluruh batch.
 */
final class DeviceUserParser
{
    /** Pemisah kolom USERINFO dari mesin. */
    private const FIELD_SEPARATOR = "\t";

    /** Pemisah pasangan key=value cadangan bila firmware tidak memakai TAB. */
    private const PAIR_SEPARATOR = '&';

    /** PIN hanya boleh huruf, angka, garis bawah, dan tanda hubung. */
    private const PIN_PATTERN = '/^[A-Za-z0-9_-]{1,20}$/';

    /** Pola nilai numerik privilege. */
    private const INTEGER_PATTERN = '/^\d+$/';

    /** Batas panjang nama yang disimpan pada `device_users.name`. */
    private const NAME_MAX_LENGTH = 150;

    /** Batas atas kolom SMALLINT untuk privilege. */
    private const PRIVILEGE_MAX = 32767;

    /**
     * Pengenal pasangan key=value yang dikenali parser.
     *
     * @var list<string>
     */
    private const KNOWN_KEYS = ['pin', 'name', 'pri', 'privilege', 'passwd', 'password', 'card', 'grp', 'tz'];

    /**
     * Mengurai body POST `table=USERINFO` menjadi daftar pengguna mesin.
     *
     * Baris kosong diabaikan. Baris tanpa PIN valid atau memakai format yang
     * tidak dikenal dimasukkan ke `rejectedLines` tanpa menghentikan proses.
     *
     * @param string $body isi request; satu pengguna per baris
     *
     * @return DeviceUserParseResult record valid beserta baris yang ditolak
     *
     * Contoh: "1001\tBudi\t0\t1234\t\t1\t1" => satu record PIN 1001, nama Budi.
     */
    public function parse(string $body): DeviceUserParseResult
    {
        return $this->parseLines($this->splitLines($body));
    }

    /**
     * Memeriksa apakah payload `table=OPERLOG` memuat baris pengguna `USER ...`.
     *
     * Beberapa firmware ZKTeco membalas `DATA QUERY USERINFO` melalui
     * `table=OPERLOG` dengan baris berawalan `USER PIN=...`.
     *
     * @param string $body isi request mentah dari mesin
     *
     * @return bool true bila minimal ada satu baris pengguna berawalan `USER`
     */
    public function hasOperlogUsers(string $body): bool
    {
        foreach ($this->splitLines($body) as $line) {
            if ($this->isOperlogUserLine($line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mengurai baris `USER ...` di dalam body `table=OPERLOG`.
     *
     * Baris OPERLOG lain seperti `FP PIN=...`, `USERPIC PIN=...`, dan `OPLOG`
     * dilewati tanpa dianggap baris rusak agar tidak mengotori log penolakan.
     *
     * @param string $body isi request `table=OPERLOG` dari mesin
     *
     * @return DeviceUserParseResult record valid beserta baris `USER` yang ditolak
     *
     * Contoh: "USER PIN=1001\tName=Budi\tPri=0" => PIN 1001, nama Budi.
     */
    public function parseOperlog(string $body): DeviceUserParseResult
    {
        $userLines = array_values(array_filter(
            $this->splitLines($body),
            fn (string $line): bool => $this->isOperlogUserLine($line),
        ));

        return $this->parseLines($userLines);
    }

    /**
     * Mengurai daftar baris yang sudah dibersihkan menjadi hasil parsing.
     *
     * @param list<string> $lines baris pengguna mesin yang siap diproses
     *
     * @return DeviceUserParseResult record valid beserta baris yang ditolak
     */
    private function parseLines(array $lines): DeviceUserParseResult
    {
        $records  = [];
        $rejected = [];

        foreach ($lines as $line) {
            $record = $this->parseLine($line);

            if (! $record instanceof DeviceUserRecord) {
                $rejected[] = $line;

                continue;
            }

            $records[] = $record;
        }

        return new DeviceUserParseResult($records, $rejected);
    }

    /**
     * Memecah teks menjadi baris, memangkas spasi, dan membuang baris kosong.
     *
     * @param string $body teks mentah dari mesin
     *
     * @return list<string> baris tidak kosong yang sudah dipangkas
     */
    private function splitLines(string $body): array
    {
        $lines = preg_split('/\R/', $body) ?: [];

        $trimmed = array_map(
            static fn (string $line): string => trim($line),
            $lines,
        );

        return array_values(array_filter(
            $trimmed,
            static fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * Mengurai satu baris USERINFO; mengembalikan null bila PIN tidak valid.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return DeviceUserRecord|null record valid, atau null bila harus ditolak
     */
    private function parseLine(string $line): ?DeviceUserRecord
    {
        $normalized = $this->stripOperlogUserPrefix($line);

        if ($this->isKeyValueLine($normalized)) {
            return $this->parseKeyValueLine($normalized);
        }

        return $this->parsePositionalLine($normalized);
    }

    /**
     * Memeriksa apakah baris merupakan entri pengguna pada payload OPERLOG.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return bool true bila baris diawali `USER` lalu pasangan key=value yang dikenal
     */
    private function isOperlogUserLine(string $line): bool
    {
        return preg_match($this->operlogUserPrefixPattern(), $line) === 1;
    }

    /**
     * Membuang awalan `USER ` di depan pasangan key=value bila ada.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return string baris tanpa awalan `USER `
     */
    private function stripOperlogUserPrefix(string $line): string
    {
        $stripped = preg_replace($this->operlogUserPrefixPattern(), '', $line, 1);

        return is_string($stripped) ? $stripped : $line;
    }

    /**
     * Membentuk pola awalan `USER ` yang diikuti kunci user yang dikenal.
     *
     * @return string pola regex PCRE
     */
    private function operlogUserPrefixPattern(): string
    {
        return '/^USER[\t ]+(?=(?:' . $this->knownKeysPattern() . ')\s*=)/i';
    }

    /**
     * Menggabungkan daftar kunci yang dikenal menjadi pola alternasi regex.
     *
     * @return string pola regex PCRE tanpa pembatas
     */
    private function knownKeysPattern(): string
    {
        return implode('|', array_map(static fn (string $key): string => preg_quote($key, '/'), self::KNOWN_KEYS));
    }

    /**
     * Memeriksa apakah baris memakai pasangan `key=value`.
     *
     * Hanya kunci yang dikenal yang memicu mode ini agar nama posisional yang
     * kebetulan memuat tanda sama dengan tidak salah dibaca.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return bool true bila baris berisi pasangan key=value yang dikenal
     */
    private function isKeyValueLine(string $line): bool
    {
        return preg_match('/(?:^|[\t&;])\s*(?:' . $this->knownKeysPattern() . ')\s*=/i', $line) === 1;
    }

    /**
     * Mengurai baris berformat `PIN=...` dan `Name=...`.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return DeviceUserRecord|null record valid, atau null bila PIN tidak ada/tidak valid
     */
    private function parseKeyValueLine(string $line): ?DeviceUserRecord
    {
        $pin       = null;
        $name      = null;
        $privilege = null;

        foreach ($this->splitPairs($line) as $token) {
            $position = strpos($token, '=');

            if ($position === false) {
                continue;
            }

            $key   = strtolower(trim(substr($token, 0, $position)));
            $value = trim(substr($token, $position + 1));

            if ($key === 'pin') {
                $pin = $value;

                continue;
            }

            if ($key === 'name') {
                $name = $value;

                continue;
            }

            if ($key === 'pri' || $key === 'privilege') {
                $privilege = $this->toPrivilege($value);
            }
        }

        if ($pin === null || preg_match(self::PIN_PATTERN, $pin) !== 1) {
            return null;
        }

        return new DeviceUserRecord($pin, $this->normalizeName($name), $privilege);
    }

    /**
     * Mengurai baris posisional: PIN, nama, privilege, lalu kolom lain.
     *
     * Kolom setelah privilege (Passwd, Card, Grp, TZ) sengaja diabaikan.
     *
     * @param string $line satu baris yang sudah dipangkas
     *
     * @return DeviceUserRecord|null record valid, atau null bila PIN tidak valid
     */
    private function parsePositionalLine(string $line): ?DeviceUserRecord
    {
        $fields = explode(self::FIELD_SEPARATOR, $line);
        $pin    = trim($fields[0]);

        if (preg_match(self::PIN_PATTERN, $pin) !== 1) {
            return null;
        }

        return new DeviceUserRecord(
            pin: $pin,
            name: $this->normalizeName($fields[1] ?? null),
            privilege: $this->toPrivilege($fields[2] ?? null),
        );
    }

    /**
     * Memecah baris menjadi pasangan; TAB dipakai lebih dulu, `&` sebagai cadangan.
     *
     * @param string $line satu baris key=value
     *
     * @return list<string> potongan pasangan tanpa spasi pinggir
     */
    private function splitPairs(string $line): array
    {
        $separator = str_contains($line, self::FIELD_SEPARATOR) ? self::FIELD_SEPARATOR : self::PAIR_SEPARATOR;
        $tokens    = explode($separator, $line);

        return array_values(array_filter(
            array_map(static fn (string $token): string => trim($token), $tokens),
            static fn (string $token): bool => $token !== '',
        ));
    }

    /**
     * Membersihkan nama dari karakter kendali dan memotong sesuai batas kolom.
     *
     * @param string|null $value nilai nama dari mesin
     *
     * @return string|null nama bersih, atau null bila kosong
     */
    private function normalizeName(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        if ($trimmed === '') {
            return null;
        }

        $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $trimmed);

        if (! is_string($cleaned)) {
            $cleaned = $trimmed;
        }

        $cleaned = trim($cleaned);

        return $cleaned === '' ? null : mb_substr($cleaned, 0, self::NAME_MAX_LENGTH);
    }

    /**
     * Mengubah teks privilege menjadi int dalam batas kolom `SMALLINT`.
     *
     * @param string|null $value nilai kolom Pri dari mesin
     *
     * @return int|null angka valid, atau null bila kosong/tidak masuk akal
     */
    private function toPrivilege(?string $value): ?int
    {
        $trimmed = trim((string) $value);

        if (preg_match(self::INTEGER_PATTERN, $trimmed) !== 1) {
            return null;
        }

        $privilege = (int) $trimmed;

        return $privilege > self::PRIVILEGE_MAX ? null : $privilege;
    }
}
