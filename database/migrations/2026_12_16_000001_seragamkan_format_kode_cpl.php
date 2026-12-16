<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Menyeragamkan kode CPL ke format mastersheet CPL-NN (CPL01 -> CPL-01).
     * Mencakup tabel cpl dan alias per unit (cpl_kode_overrides). Hanya kode
     * berpola CPL+angka yang berubah; kode lain dibiarkan. Idempoten.
     */
    public function up(): void
    {
        foreach (['cpl', 'cpl_kode_overrides'] as $tabel) {
            DB::table($tabel)->orderBy('id')->each(function (object $baris) use ($tabel): void {
                if (preg_match('/^\s*CPL[\s\-_]*(\d+)\s*$/i', (string) $baris->kode, $cocok) !== 1) {
                    return;
                }

                $baru = 'CPL-'.str_pad((string) (int) $cocok[1], 2, '0', STR_PAD_LEFT);

                if ($baru !== $baris->kode) {
                    DB::table($tabel)->where('id', $baris->id)->update(['kode' => $baru]);
                }
            });
        }
    }

    public function down(): void
    {
        // Format lama tidak dapat dipulihkan secara pasti; sengaja kosong.
    }
};
