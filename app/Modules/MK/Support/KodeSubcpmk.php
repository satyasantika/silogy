<?php

namespace App\Modules\MK\Support;

/**
 * Format baku kode Sub-CPMK: SubCPMKNN.N (mis. SubCPMK01.1) — nomor CPMK
 * dua digit, titik, lalu nomor urut Sub-CPMK pada CPMK itu.
 *
 * Bentuk bertitik (SubCPMK1.2, SUB-01.2, Sub-CPMK 01.2) selalu dinormalkan.
 * Bentuk tanpa titik (SUB-02) hanya bisa dinormalkan bila kode CPMK induknya
 * diketahui (CPMK01 + SUB-02 jadi SubCPMK01.2). Bentuk lain (mis. SUB-1A)
 * dibiarkan.
 */
class KodeSubcpmk
{
    private const AWALAN = 'SUB[\s\-_]*(?:CPMK)?[\s\-_]*';

    public static function normalisasi(?string $kode, ?string $kodeCpmk = null): ?string
    {
        if ($kode === null) {
            return null;
        }

        if (preg_match('/^\s*'.self::AWALAN.'(\d+)\s*[.\-_]\s*(\d+)\s*$/i', $kode, $cocok) === 1) {
            return self::susun((int) $cocok[1], (int) $cocok[2]);
        }

        if ($kodeCpmk !== null
            && preg_match('/^\s*'.self::AWALAN.'(\d+)\s*$/i', $kode, $urut) === 1
            && preg_match('/^CPMK(\d+)$/', (string) KodeCpmk::normalisasi($kodeCpmk), $induk) === 1) {
            return self::susun((int) $induk[1], (int) $urut[1]);
        }

        return $kode;
    }

    private static function susun(int $nomorCpmk, int $urut): string
    {
        return 'SubCPMK'.str_pad((string) $nomorCpmk, 2, '0', STR_PAD_LEFT).'.'.$urut;
    }
}
