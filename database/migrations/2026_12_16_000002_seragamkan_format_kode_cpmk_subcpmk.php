<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Menyeragamkan kode CPMK ke CPMKNN (CPMK-1 -> CPMK01) dan Sub-CPMK ke
     * SubCPMKNN.N (SUB-02 pada CPMK01 -> SubCPMK01.2), sesuai mastersheet.
     *
     * Hanya kode berpola baku yang berubah; kode lain (mis. CPMK-MAT101-1,
     * SUB-1A) dibiarkan. Baris yang kode barunya sudah dipakai baris lain pada
     * lingkup unik yang sama (cpmk: mk_id; subcpmk: mk_cpmk_id) dilewati agar
     * tidak melanggar indeks unik. Idempoten.
     */
    public function up(): void
    {
        DB::table('cpmk')->orderBy('id')->each(function (object $baris): void {
            $baru = self::kodeCpmk((string) $baris->kode);

            if ($baru === $baris->kode) {
                return;
            }

            $bentrok = DB::table('cpmk')
                ->where('mk_id', $baris->mk_id)
                ->where('kode', $baru)
                ->where('id', '!=', $baris->id)
                ->exists();

            if (! $bentrok) {
                DB::table('cpmk')->where('id', $baris->id)->update(['kode' => $baru]);
            }
        });

        DB::table('subcpmk')
            ->leftJoin('mk_cpmk', 'mk_cpmk.id', '=', 'subcpmk.mk_cpmk_id')
            ->leftJoin('cpmk', 'cpmk.id', '=', 'mk_cpmk.cpmk_id')
            ->orderBy('subcpmk.id')
            ->get(['subcpmk.id', 'subcpmk.kode', 'subcpmk.mk_cpmk_id', 'cpmk.kode as kode_cpmk'])
            ->each(function (object $baris): void {
                $baru = self::kodeSubcpmk((string) $baris->kode, $baris->kode_cpmk);

                if ($baru === $baris->kode) {
                    return;
                }

                $bentrok = DB::table('subcpmk')
                    ->where('mk_cpmk_id', $baris->mk_cpmk_id)
                    ->where('kode', $baru)
                    ->where('id', '!=', $baris->id)
                    ->exists();

                if (! $bentrok) {
                    DB::table('subcpmk')->where('id', $baris->id)->update(['kode' => $baru]);
                }
            });
    }

    public function down(): void
    {
        // Format lama tidak dapat dipulihkan secara pasti; sengaja kosong.
    }

    private static function kodeCpmk(string $kode): string
    {
        if (preg_match('/^\s*CPMK[\s\-_]*(\d+)\s*$/i', $kode, $cocok) !== 1) {
            return $kode;
        }

        return 'CPMK'.str_pad((string) (int) $cocok[1], 2, '0', STR_PAD_LEFT);
    }

    private static function kodeSubcpmk(string $kode, ?string $kodeCpmk): string
    {
        $awalan = 'SUB[\s\-_]*(?:CPMK)?[\s\-_]*';

        if (preg_match('/^\s*'.$awalan.'(\d+)\s*[.\-_]\s*(\d+)\s*$/i', $kode, $cocok) === 1) {
            return 'SubCPMK'.str_pad((string) (int) $cocok[1], 2, '0', STR_PAD_LEFT).'.'.(int) $cocok[2];
        }

        if ($kodeCpmk !== null
            && preg_match('/^\s*'.$awalan.'(\d+)\s*$/i', $kode, $urut) === 1
            && preg_match('/^CPMK(\d+)$/', self::kodeCpmk($kodeCpmk), $induk) === 1) {
            return 'SubCPMK'.str_pad((string) (int) $induk[1], 2, '0', STR_PAD_LEFT).'.'.(int) $urut[1];
        }

        return $kode;
    }
};
