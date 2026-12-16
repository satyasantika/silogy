<?php

namespace App\Modules\MK\Support;

/**
 * Format baku kode CPMK: CPMKNN (mis. CPMK01), sesuai mastersheet.
 *
 * Hanya kode berpola "CPMK" + angka yang diubah (CPMK1, CPMK-01, cpmk 1 jadi
 * CPMK01). Kode lain (mis. CPMK-MAT101-1) dibiarkan.
 */
class KodeCpmk
{
    public static function normalisasi(?string $kode): ?string
    {
        if ($kode === null) {
            return null;
        }

        if (preg_match('/^\s*CPMK[\s\-_]*(\d+)\s*$/i', $kode, $cocok) !== 1) {
            return $kode;
        }

        return 'CPMK'.str_pad((string) (int) $cocok[1], 2, '0', STR_PAD_LEFT);
    }
}
