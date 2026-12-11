<?php

namespace App\Modules\Kurikulum\Services;

use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Models\Mk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class KurikulumResetService
{
    /**
     * Kosongkan kurikulum kembali ke kondisi baru dibuat: hapus seluruh
     * Profil Lulusan, CPL, BoK, MK, dan Penawaran (MkUnit) beserta
     * relasinya. Baris kurikulum sendiri TIDAK dihapus.
     */
    public function reset(Kurikulum $kurikulum): void
    {
        DB::transaction(function () use ($kurikulum): void {
            // Salinan prodi atas MK kurikulum ini ikut dihapus lebih dulu:
            // mk.mk_induk_id berstatus RESTRICT, jadi menghapus MK induk
            // sebelum salinannya gagal di DB. Penawaran prodi yang memakai
            // salinan itu ikut terhapus lewat cascade.
            $this->salinanDariKurikulum($kurikulum)->get()->each->delete();

            // Dihapus TERPISAH dari mks(): Adaptasi MK massal bisa membuat
            // MkUnit.mk_id menunjuk Mk milik kurikulum ANCESTOR lain, jadi
            // cascade dari mks() di bawah tidak selalu menyapu semua
            // mkUnits() milik kurikulum ini.
            //
            // HANYA mkUnits yang MK-nya milik kurikulum INI SENDIRI yang
            // dihapus. mkUnits hasil Adaptasi MK Massal (mk.kurikulum_id
            // menunjuk kurikulum universitas/fakultas ancestor) SENGAJA
            // dipertahankan: baris itu satu-satunya jalur yang membuat
            // CPL/BoK unit induk terlihat di prodi (lihat
            // CplBokAdaptasiScope). CPL/BoK asli tidak pernah diduplikasi
            // ke kurikulum prodi, jadi menghapus mkUnits adaptasi hanya
            // memutus visibilitasnya tanpa benar-benar membersihkan apa
            // pun — kerugian tanpa manfaat.
            $kurikulum->mkUnits()
                ->whereHas('mk', fn ($query) => $query->where('mk.kurikulum_id', $kurikulum->id))
                ->get()
                ->each->delete();

            // Satu per satu (BUKAN bulk query delete) — MkObserver::deleted()
            // yang mencabut role Koordinator Mata Kuliah hanya terpicu delete
            // per-model. Cascade DB di bawahnya (cpmk, mk_cpmk, subcpmk,
            // komponen_penilaian, subcpmk_komponenpenilaian, nilai_mahasiswas,
            // cpl_mk sisi mk) berjalan otomatis.
            $kurikulum->mks()->get()->each->delete();

            // Tanpa Observer terdaftar pada model-model ini — aman lewat
            // bulk delete (cascade cpl_bok, cpl_mk sisi bok, cpl_profil_lulusan,
            // profil_indikators via FK).
            $kurikulum->cpls()->delete();
            $kurikulum->boks()->delete();
            $kurikulum->profilLulusan()->delete();
        });
    }

    /**
     * Salinan prodi atas MK milik kurikulum ini (cakupannya prodi lain).
     *
     * @return Builder<Mk>
     */
    public function salinanDariKurikulum(Kurikulum $kurikulum): Builder
    {
        return Mk::query()->whereIn(
            'mk_induk_id',
            Mk::query()->where('kurikulum_id', $kurikulum->id)->select('id'),
        );
    }
}
