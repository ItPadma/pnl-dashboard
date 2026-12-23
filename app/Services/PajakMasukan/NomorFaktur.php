<?php

namespace App\Services\PajakMasukan;

/**
 * A tax invoice number as typed by the user in Bosnet.
 *
 * Known formats, ignoring punctuation (KK = transaction code, S = status):
 * - CoreTax, 17 digits: KK SS YY + 11 digits
 * - old e-Faktur, 16 digits: KK S + 3 digits + YY + 8 digits. YY is 10 or later;
 *   a CoreTax number that misses a digit has 0x there.
 */
final readonly class NomorFaktur
{
    private const PATTERN = '/^(?:(?<kode17>0[1-9]|10)(?<status17>\d{2})(?<tahun17>\d{2})\d{11}'
        .'|(?<kode16>0[1-9]|10)(?<status16>\d)\d{3}(?<tahun16>[1-9]\d)\d{8})$/';

    private function __construct(
        public bool $valid,
        public string $nomor,
        public ?string $kodeTransaksi = null,
        public ?string $status = null,
        public ?int $tahun = null,
    ) {}

    /**
     * A recognised number is returned as digits only, anything else as typed.
     */
    public static function parse(?string $input): self
    {
        $asli = trim((string) $input);
        $digit = preg_replace("/[\s.\-'’]/u", '', $asli);

        if (! preg_match(self::PATTERN, (string) $digit, $cocok, PREG_UNMATCHED_AS_NULL)) {
            return new self(false, $asli);
        }

        return new self(
            true,
            $digit,
            $cocok['kode17'] ?? $cocok['kode16'],
            (string) (int) ($cocok['status17'] ?? $cocok['status16']),
            2000 + (int) ($cocok['tahun17'] ?? $cocok['tahun16']),
        );
    }
}
