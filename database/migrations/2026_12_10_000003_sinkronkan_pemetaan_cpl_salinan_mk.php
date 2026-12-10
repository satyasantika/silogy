<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Menyamakan pemetaan CPL-MK setiap salinan MK dengan MK induknya, sekali
     * saat deploy (setara `mk:sinkron-pemetaan-salinan --terapkan`). Setelah
     * ini, perubahan di induk diteruskan oleh CplMkObserver.
     *
     * Ditulis dengan query langsung, bukan model/service, supaya tetap jalan
     * walau kode aplikasi berubah kelak. Idempoten. Pemetaan lebih di salinan
     * yang sudah dipakai CPMK (mk_cpmk) dibiarkan, tidak dihapus.
     */
    public function up(): void
    {
        $salinans = DB::table('mk')->whereNotNull('mk_induk_id')->get(['id', 'mk_induk_id']);

        foreach ($salinans as $salinan) {
            $induk = DB::table('cpl_mk')->where('mk_id', $salinan->mk_induk_id)->get()->keyBy('cpl_bok_id');
            $ada = DB::table('cpl_mk')->where('mk_id', $salinan->id)->get()->keyBy('cpl_bok_id');

            foreach ($induk as $cplBokId => $baris) {
                $lama = $ada->get($cplBokId);

                if ($lama === null) {
                    DB::table('cpl_mk')->insert([
                        'id' => (string) Str::uuid(),
                        'cpl_bok_id' => $cplBokId,
                        'mk_id' => $salinan->id,
                        'bobot' => $baris->bobot,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } elseif ((float) $lama->bobot !== (float) $baris->bobot) {
                    DB::table('cpl_mk')->where('id', $lama->id)->update(['bobot' => $baris->bobot, 'updated_at' => now()]);
                }
            }

            foreach ($ada->diffKeys($induk) as $lebih) {
                if (! DB::table('mk_cpmk')->where('cpl_mk_id', $lebih->id)->exists()) {
                    DB::table('cpl_mk')->where('id', $lebih->id)->delete();
                }
            }
        }
    }

    public function down(): void
    {
        // Penyamaan data satu arah; tidak ada yang perlu dikembalikan.
    }
};
