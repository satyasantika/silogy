<?php

namespace App\Modules\MK\Services;

use App\Modules\CPL\Models\CplMk;
use App\Modules\MK\Exceptions\PemetaanSalinanDipakai;
use App\Modules\MK\Models\Mk;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pemetaan CPL-MK MK induk adalah sumber kebenaran; salinan prodi mengikutinya
 * supaya semua prodi mengukur CPL yang sama. Perubahan di induk (tambah, ubah
 * bobot, lepas) diteruskan ke setiap salinan. Melepas pemetaan yang sudah
 * dipakai salinan untuk memetakan CPMK ditolak, agar pekerjaan prodi tidak
 * hilang lewat cascade.
 */
class SinkronPemetaanSalinanService
{
    /**
     * @return Collection<int, Mk>
     */
    public function salinanDari(Mk $mk): Collection
    {
        if ($mk->adalahSalinan()) {
            return collect();
        }

        return $mk->salinans()->with('mkUnits.academicUnit')->get();
    }

    /** Teruskan penambahan atau perubahan bobot pemetaan induk ke semua salinan. */
    public function terapkan(CplMk $cplMk): void
    {
        $induk = $cplMk->mk()->first();

        if (! $induk instanceof Mk) {
            return;
        }

        foreach ($this->salinanDari($induk) as $salinan) {
            CplMk::query()->updateOrCreate(
                ['mk_id' => $salinan->id, 'cpl_bok_id' => $cplMk->cpl_bok_id],
                ['bobot' => $cplMk->bobot],
            );
        }
    }

    /**
     * @throws PemetaanSalinanDipakai bila ada salinan yang sudah memetakan CPMK pada pemetaan ini
     */
    public function pastikanBolehDilepas(CplMk $cplMk): void
    {
        $induk = $cplMk->mk()->first();

        if (! $induk instanceof Mk) {
            return;
        }

        $prodi = [];

        foreach ($this->salinanDari($induk) as $salinan) {
            $dipakai = CplMk::query()
                ->where('mk_id', $salinan->id)
                ->where('cpl_bok_id', $cplMk->cpl_bok_id)
                ->whereHas('mkCpmks')
                ->exists();

            if (! $dipakai) {
                continue;
            }

            $namaPenawar = $salinan->mkUnits->map(fn ($penawaran): string => $penawaran->academicUnit->nama_lengkap)->all();
            $prodi = [...$prodi, ...($namaPenawar !== [] ? $namaPenawar : ['prodi penawar'])];
        }

        if ($prodi !== []) {
            throw PemetaanSalinanDipakai::untuk($cplMk, $prodi);
        }
    }

    /** Teruskan pelepasan pemetaan induk ke semua salinan (sudah lolos pastikanBolehDilepas). */
    public function lepas(CplMk $cplMk): void
    {
        $induk = $cplMk->mk()->first();

        if (! $induk instanceof Mk) {
            return;
        }

        CplMk::query()
            ->whereIn('mk_id', $this->salinanDari($induk)->pluck('id'))
            ->where('cpl_bok_id', $cplMk->cpl_bok_id)
            ->get()
            ->each->delete();
    }

    /**
     * Samakan seluruh pemetaan satu induk dengan salinannya (untuk data lama
     * yang sudah menyimpang). Bila $terapkan false hanya melaporkan selisihnya.
     * Pemetaan lebih di salinan yang sudah dipakai CPMK tidak dihapus.
     *
     * @return array{tambah: int, ubah: int, hapus: int, tertahan: int}
     */
    public function sinkronkan(Mk $induk, bool $terapkan): array
    {
        $hasil = ['tambah' => 0, 'ubah' => 0, 'hapus' => 0, 'tertahan' => 0];
        $target = CplMk::query()->where('mk_id', $induk->id)->get()->keyBy('cpl_bok_id');

        DB::transaction(function () use ($induk, $target, $terapkan, &$hasil): void {
            foreach ($this->salinanDari($induk) as $salinan) {
                $ada = CplMk::query()->where('mk_id', $salinan->id)->get()->keyBy('cpl_bok_id');

                foreach ($target as $cplBokId => $baris) {
                    $lama = $ada->get($cplBokId);

                    if ($lama === null) {
                        $hasil['tambah']++;
                        $terapkan && CplMk::query()->create(['mk_id' => $salinan->id, 'cpl_bok_id' => $cplBokId, 'bobot' => $baris->bobot]);
                    } elseif (CplMk::keSepersepuluh($lama->bobot) !== CplMk::keSepersepuluh($baris->bobot)) {
                        $hasil['ubah']++;
                        $terapkan && $lama->update(['bobot' => $baris->bobot]);
                    }
                }

                foreach ($ada->diffKeys($target) as $lebih) {
                    if ($lebih->mkCpmks()->exists()) {
                        $hasil['tertahan']++;

                        continue;
                    }

                    $hasil['hapus']++;
                    $terapkan && $lebih->delete();
                }
            }
        });

        return $hasil;
    }
}
