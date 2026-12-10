<?php

namespace App\Modules\MK\Services;

use App\Modules\CPL\Models\CplMk;
use App\Modules\MK\Exceptions\PenunjukanKoordinatorDitolak;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use Illuminate\Support\Facades\DB;

/**
 * Penunjukan koordinator MK per penawaran. Koordinator tetap disimpan di
 * mk.koordinator_mk_id; bila prodi memilih koordinator sendiri untuk MK milik
 * unit lain (fakultas/universitas), penawarannya dialihkan ke salinan MK yang
 * tetap bercakupan unit asal: pemetaan CPL-MK diwariskan dari MK induk, sedangkan CPMK, Sub-CPMK, dan
 * asesmen mulai kosong untuk disusun prodi sendiri.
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
                $this->catatKeputusan($mkUnit);
            } else {
                if ($this->reset->adaData($mkUnit)) {
                    throw PenunjukanKoordinatorDitolak::adaKelas($mkUnit, $this->reset->ringkasan($mkUnit));
                }

                $mk = $this->buatSalinan($mk, $mkUnit, $koordinatorId);
                $mkUnit->update(['mk_id' => $mk->id]);
                $this->catatKeputusan($mkUnit);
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
            // Memilih koordinator bawaan pada MK unit lain adalah keputusan
            // juga: tarik data baru boleh berjalan setelahnya.
            $this->catatKeputusan($mkUnit);

            return;
        }

        DB::transaction(function () use ($mkUnit, $salinan): void {
            if ($this->reset->adaData($mkUnit)) {
                throw PenunjukanKoordinatorDitolak::adaKelas($mkUnit, $this->reset->ringkasan($mkUnit));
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
            $this->catatKeputusan($mkUnit);

            activity()
                ->performedOn($mkUnit)
                ->causedBy(auth()->user())
                ->withProperties(['mk_id' => $salinan->mk_induk_id])
                ->log('kembali ke koordinator MK bawaan');
        });
    }

    /**
     * Benar bila penawaran memakai MK unit lain (fakultas/universitas) dan Tim
     * Kurikulum belum memutuskan koordinatornya. Setelah kelas ada, keputusan
     * ini tidak bisa lagi diubah tanpa mereset kelas, jadi data kelas dari
     * Sintesys tidak boleh ditarik lebih dulu.
     */
    public function perluKeputusanKoordinator(MkUnit $mkUnit): bool
    {
        if ($mkUnit->koordinator_ditetapkan_pada !== null) {
            return false;
        }

        $mk = $mkUnit->mk()->first();

        return $mk !== null && ! $mk->adalahSalinan() && $mk->academic_unit_id !== $mkUnit->academic_unit_id;
    }

    /**
     * Pesan penolakan untuk jalur tarik data, atau null bila boleh jalan.
     */
    public function penghalangTarikData(MkUnit $mkUnit): ?string
    {
        if (! $this->perluKeputusanKoordinator($mkUnit)) {
            return null;
        }

        $mkUnit->loadMissing('mk');
        $namaMk = $mkUnit->mk->nama;

        return "Penawaran {$mkUnit->kode} ({$namaMk}) memakai MK milik unit lain dan koordinatornya belum ditetapkan Tim Kurikulum. "
            .'Tarik data kelas dari Sintesys ditunda: begitu kelas ada, koordinator sendiri tidak bisa lagi ditetapkan tanpa mereset kelas dan nilai. '
            .'Minta Tim Kurikulum membuka Penawaran MK (/mk-units) → Atur koordinator, lalu pilih koordinator sendiri atau "Koordinator bawaan".';
    }

    /**
     * Versi ringkas untuk jalur pembuatan kelas lain (set banyak, impor,
     * input manual): cukup satu kalimat per baris, atau null bila boleh.
     */
    public function penghalangBuatKelas(MkUnit $mkUnit): ?string
    {
        if (! $this->perluKeputusanKoordinator($mkUnit)) {
            return null;
        }

        return "Penawaran {$mkUnit->kode}: koordinator MK belum ditetapkan Tim Kurikulum (MK milik unit lain). "
            .'Tetapkan di Penawaran MK → Atur koordinator, lalu ulangi; setelah kelas ada, koordinator sendiri tidak bisa lagi ditetapkan tanpa mereset kelas dan nilai.';
    }

    private function catatKeputusan(MkUnit $mkUnit): void
    {
        if ($mkUnit->koordinator_ditetapkan_pada === null) {
            $mkUnit->forceFill(['koordinator_ditetapkan_pada' => now()])->save();
        }
    }

    /**
     * Salinan mengukur CPL yang sama dengan MK induk: baris CPL-MK ikut
     * disalin dengan bobot yang sama. Sebelumnya salinan memetakan nol CPL,
     * sehingga capaian CPL penawaran itu hilang sampai prodi memetakan ulang.
     */
    private function wariskanPemetaanCpl(Mk $induk, Mk $salinan): void
    {
        CplMk::query()->where('mk_id', $induk->id)->get()->each(
            fn (CplMk $cplMk) => CplMk::query()->create([
                'cpl_bok_id' => $cplMk->cpl_bok_id,
                'mk_id' => $salinan->id,
                'bobot' => $cplMk->bobot,
            ]),
        );
    }

    private function buatSalinan(Mk $induk, MkUnit $mkUnit, string $koordinatorId): Mk
    {
        // Cakupan salinan tetap unit asal (fakultas/universitas) beserta
        // kurikulumnya, sama seperti MK induk: pemetaan CPL-MK yang diwariskan
        // merujuk CPL milik unit itu. Yang berpindah ke prodi hanya keputusan
        // koordinator dan kebebasan menyusun CPMK, Sub-CPMK, dan asesmen.
        $salinan = Mk::query()->create([
            'academic_unit_id' => $induk->academic_unit_id,
            'kurikulum_id' => $induk->getAttribute('kurikulum_id'),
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

        $this->wariskanPemetaanCpl($induk, $salinan);

        return $salinan;
    }
}
