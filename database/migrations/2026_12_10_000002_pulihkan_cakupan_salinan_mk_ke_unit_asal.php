<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Salinan MK sebelumnya dibuat bercakupan prodi penawar. Cakupan yang benar
     * adalah unit asal (sama dengan MK induk); hanya keputusan koordinator dan
     * penyusunan CPMK/Sub-CPMK/asesmen yang berpindah ke prodi.
     */
    public function up(): void
    {
        // Per baris (jumlah salinan kecil) agar portabel di MySQL maupun SQLite:
        // UPDATE ... JOIN tidak tersedia di SQLite, dan subquery pada tabel yang
        // sama ditolak MySQL.
        foreach (DB::table('mk')->whereNotNull('mk_induk_id')->get(['id', 'mk_induk_id']) as $salinan) {
            $induk = DB::table('mk')->where('id', $salinan->mk_induk_id)->first(['academic_unit_id', 'kurikulum_id']);

            if ($induk !== null) {
                DB::table('mk')->where('id', $salinan->id)->update([
                    'academic_unit_id' => $induk->academic_unit_id,
                    'kurikulum_id' => $induk->kurikulum_id,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Kembali ke prodi penawar: unit dan kurikulum penawaran yang memakai salinan.
        foreach (DB::table('mk')->whereNotNull('mk_induk_id')->pluck('id') as $salinanId) {
            $penawaran = DB::table('mk_units')->where('mk_id', $salinanId)->first(['academic_unit_id', 'kurikulum_id']);

            if ($penawaran !== null) {
                DB::table('mk')->where('id', $salinanId)->update([
                    'academic_unit_id' => $penawaran->academic_unit_id,
                    'kurikulum_id' => $penawaran->kurikulum_id,
                ]);
            }
        }
    }
};
