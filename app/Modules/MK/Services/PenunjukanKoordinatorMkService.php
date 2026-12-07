<?php

namespace App\Modules\MK\Services;

use App\Modules\MK\Exceptions\PenunjukanKoordinatorDitolak;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use Illuminate\Support\Facades\DB;

/**
 * Penunjukan koordinator MK per penawaran. Koordinator tetap disimpan di
 * mk.koordinator_mk_id; bila prodi memilih koordinator sendiri untuk MK milik
 * unit lain (fakultas/universitas), penawarannya dialihkan ke salinan MK milik
 * prodi dengan CPMK, pemetaan, dan asesmen kosong.
 */
class PenunjukanKoordinatorMkService
{
    public function __construct(private readonly MkUnitResetService $reset) {}

    /**
     * Benar bila tunjukSendiri() akan membuat salinan: MK-nya milik unit lain
     * dan penawaran belum memakai salinan.
     */
    public function akanMembuatSalinan(MkUnit $mkUnit): bool
    {
        $mk = $mkUnit->mk()->firstOrFail();

        return ! $mk->adalahSalinan() && $mk->academic_unit_id !== $mkUnit->academic_unit_id;
    }

    /**
     * @return Mk MK yang kini dipakai penawaran
     */
    public function tunjukSendiri(MkUnit $mkUnit, string $koordinatorId): Mk
    {
        return DB::transaction(function () use ($mkUnit, $koordinatorId): Mk {
            $mk = $mkUnit->mk()->firstOrFail();

            if (! $this->akanMembuatSalinan($mkUnit)) {
                $mk->update(['koordinator_mk_id' => $koordinatorId]);
            } else {
                if ($this->reset->adaData($mkUnit)) {
                    throw PenunjukanKoordinatorDitolak::adaKelas($mkUnit);
                }

                $mk = $this->buatSalinan($mk, $mkUnit, $koordinatorId);
                $mkUnit->update(['mk_id' => $mk->id]);
            }

            activity()
                ->performedOn($mkUnit)
                ->causedBy(auth()->user())
                ->withProperties(['mk_id' => $mk->id, 'koordinator_mk_id' => $koordinatorId])
                ->log('tunjuk koordinator MK sendiri');

            return $mk;
        });
    }

    public function pakaiBawaan(MkUnit $mkUnit): void
    {
        $salinan = $mkUnit->mk()->firstOrFail();

        if (! $salinan->adalahSalinan()) {
            return;
        }

        DB::transaction(function () use ($mkUnit, $salinan): void {
            if ($this->reset->adaData($mkUnit)) {
                throw PenunjukanKoordinatorDitolak::adaKelas($mkUnit);
            }

            // Menghapus salinan men-cascade semua penawaran yang masih menunjuknya.
            if ($salinan->mkUnits()->whereKeyNot($mkUnit->id)->exists()) {
                throw PenunjukanKoordinatorDitolak::salinanDipakaiPenawaranLain($mkUnit);
            }

            // Aturan unik penawaran: satu MK per kurikulum (uq_mu_kur_mk).
            $bentrok = MkUnit::query()
                ->where('kurikulum_id', $mkUnit->getAttribute('kurikulum_id'))
                ->where('mk_id', $salinan->mk_induk_id)
                ->whereKeyNot($mkUnit->id)
                ->exists();

            if ($bentrok) {
                throw PenunjukanKoordinatorDitolak::bentrokPenawaranInduk($mkUnit);
            }

            // Urutan penting: alihkan penawaran dulu, baru hapus salinan —
            // menghapus salinan lebih dulu akan menghapus penawaran lewat cascade.
            $mkUnit->update(['mk_id' => $salinan->mk_induk_id]);
            $salinan->delete();

            activity()
                ->performedOn($mkUnit)
                ->causedBy(auth()->user())
                ->withProperties(['mk_id' => $salinan->mk_induk_id])
                ->log('kembali ke koordinator MK bawaan');
        });
    }

    private function buatSalinan(Mk $induk, MkUnit $mkUnit, string $koordinatorId): Mk
    {
        return Mk::query()->create([
            'academic_unit_id' => $mkUnit->academic_unit_id,
            'kurikulum_id' => $mkUnit->getAttribute('kurikulum_id'),
            'mk_induk_id' => $induk->id,
            'koordinator_mk_id' => $koordinatorId,
            'state' => 'draft',
            'nama' => $induk->nama,
            'sks' => $induk->sks,
            'sks_teori' => $induk->sks_teori,
            'sks_praktik' => $induk->sks_praktik,
            'sks_lapangan' => $induk->sks_lapangan,
            'jenis' => $induk->jenis,
            'is_active' => true,
        ]);
    }
}
