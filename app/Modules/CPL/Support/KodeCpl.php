<?php

namespace App\Modules\CPL\Support;

/**
 * Format baku kode CPL: CPL-NN (mis. CPL-01), sesuai mastersheet.
 *
 * Hanya kode berpola "CPL" + angka yang diubah (CPL1, CPL01, cpl-1, "CPL 01"
 * jadi CPL-01). Kode lain (mis. CPL-SIM-01, CPL-ADAPT-UNIV) dibiarkan.
 */
class KodeCpl
{
    public static function normalisasi(?string $kode): ?string
    {
        if ($kode === null) {
            return null;
        }

        if (preg_match('/^\s*CPL[\s\-_]*(\d+)\s*$/i', $kode, $cocok) !== 1) {
            return $kode;
        }

        return 'CPL-'.str_pad((string) (int) $cocok[1], 2, '0', STR_PAD_LEFT);
    }
}
