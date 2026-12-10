<?php

namespace App\Modules\MK\Services;

use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\Subcpmk;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Models\NilaiMahasiswa;
use App\Modules\Penilaian\Models\SubcpmkKomponenPenilaian;
use App\Modules\Penilaian\Services\KomponenPenilaianResetService;
use App\Modules\Penilaian\Services\ValidasiNilaiService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mengosongkan isian satu MK (CPMK, Sub-CPMK, asesmen beserta pemetaan
 * Sub-CPMK ↔ asesmen) pada SATU semester, untuk dipakai Tim Kurikulum.
 *
 * Yang dilepas adalah lampiran semester, bukan baris yang mungkin dipakai
 * semester lain (lihat ketiga layanan reset per entitas). Pemetaan CPMK ke
 * CPL, CPL, BoK, dan pemetaan CPL-MK tidak disentuh.
 *
 * Ditolak bila semester itu sudah punya nilai mahasiswa: menghapus pemetaan
 * Sub-CPMK ↔ asesmen akan ikut menghapus nilainya lewat cascade, dan itu
 * urusan reset data kelas, bukan reset isian.
 */
class ResetIsianMkSemesterService
{
    public function __construct(
        private readonly CpmkResetService $cpmk,
        private readonly SubcpmkResetService $subcpmk,
        private readonly KomponenPenilaianResetService $asesmen,
        private readonly ValidasiNilaiService $validasi,
    ) {}

    /**
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}
     */
    public function ringkasan(Mk $mk, string $semesterId): array
    {
        return [
            'cpmk' => Cpmk::query()->where('mk_id', $mk->id)->untukSemester($semesterId)->count(),
            'subcpmk' => Subcpmk::query()
                ->untukSemester($semesterId)
                ->whereHas('mkCpmk.cpmk', fn ($query) => $query->where('mk_id', $mk->id))
                ->count(),
            'asesmen' => KomponenPenilaian::query()->where('mk_id', $mk->id)->untukSemester($semesterId)->count(),
            'pemetaan' => $this->pemetaanQuery($mk, $semesterId)->count(),
            'nilai' => NilaiMahasiswa::query()
                ->whereHas('subcpmkKomponen', fn ($query) => $query
                    ->where('semester_id', $semesterId)
                    ->whereHas('komponenPenilaian', fn ($komponen) => $komponen->where('mk_id', $mk->id)))
                ->count(),
        ];
    }

    public function kosong(Mk $mk, string $semesterId): bool
    {
        $ringkasan = $this->ringkasan($mk, $semesterId);

        return $ringkasan['cpmk'] + $ringkasan['subcpmk'] + $ringkasan['asesmen'] + $ringkasan['pemetaan'] === 0;
    }

    /**
     * Alasan reset ditolak, atau null bila boleh.
     */
    public function penghalang(Mk $mk, string $semesterId): ?string
    {
        $ringkasan = $this->ringkasan($mk, $semesterId);

        if ($ringkasan['nilai'] > 0) {
            $semester = Semester::query()->find($semesterId)->kode ?? '—';

            return "Sudah ada {$ringkasan['nilai']} nilai mahasiswa pada semester {$semester}. "
                .'Menghapus pemetaan Sub-CPMK ↔ asesmen akan ikut menghapus nilai itu. '
                .'Reset data kelas dan nilainya lebih dulu di menu Penawaran MK.';
        }

        if ($ringkasan['cpmk'] + $ringkasan['subcpmk'] + $ringkasan['asesmen'] + $ringkasan['pemetaan'] === 0) {
            return 'Tidak ada isian pada semester ini.';
        }

        return null;
    }

    /**
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int} yang dihapus/dilepas
     */
    public function reset(Mk $mk, string $semesterId): array
    {
        $alasan = $this->penghalang($mk, $semesterId);

        if ($alasan !== null) {
            throw new \DomainException($alasan);
        }

        $ringkasan = $this->ringkasan($mk, $semesterId);

        DB::transaction(function () use ($mk, $semesterId): void {
            // Per model (bukan bulk) agar jejak aktivitas tetap tercatat.
            $this->pemetaanQuery($mk, $semesterId)->get()->each->delete();

            // Urutan penting: pemetaan → Sub-CPMK → asesmen → CPMK. Tiap
            // layanan menolak melepas yang masih dipetakan.
            $this->subcpmk->reset($mk, $semesterId);
            $this->asesmen->reset($mk, $semesterId);
            $this->cpmk->reset($mk, $semesterId);

            activity()
                ->performedOn($mk)
                ->causedBy(auth()->user())
                ->withProperties(['semester_id' => $semesterId])
                ->log('reset isian MK per semester');
        });

        return $ringkasan;
    }

    /**
     * Reset paksa: seperti reset() tetapi TIDAK berhenti di nilai mahasiswa.
     * Nilai semester ini ikut dihapus, validasi kelas MK ini pada semester itu
     * digugurkan (perlu validasi ulang), dan CPMK yang tidak lagi dilampirkan
     * di semester mana pun ikut dihapus beserta pemetaan CPMK ↔ CPL dan
     * Sub-CPMK-nya. CPMK yang masih dipakai semester lain hanya dilepas dari
     * semester ini, pemetaannya tetap karena semester lain bergantung padanya.
     *
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}
     */
    public function paksa(Mk $mk, string $semesterId): array
    {
        $ringkasan = $this->ringkasan($mk, $semesterId);

        DB::transaction(function () use ($mk, $semesterId, $ringkasan): void {
            if ($ringkasan['nilai'] > 0) {
                NilaiMahasiswa::query()
                    ->whereHas('subcpmkKomponen', fn ($query) => $query
                        ->where('semester_id', $semesterId)
                        ->whereHas('komponenPenilaian', fn ($komponen) => $komponen->where('mk_id', $mk->id)))
                    ->get()
                    ->each->delete();

                KelasMk::query()
                    ->where('semester_id', $semesterId)
                    ->whereHas('mkUnit', fn ($unit) => $unit->where('mk_id', $mk->id))
                    ->get()
                    ->each(fn (KelasMk $kelas) => $this->validasi->gugurkan($kelas));
            }

            $this->pemetaanQuery($mk, $semesterId)->get()->each->delete();

            $this->subcpmk->reset($mk, $semesterId);
            $this->asesmen->reset($mk, $semesterId);
            $this->cpmk->reset($mk, $semesterId);

            // CPMK yang tidak lagi terlampir di semester mana pun: hapus walau
            // sudah dipetakan ke CPL, kecuali Sub-CPMK-nya masih dipakai
            // semester lain (itu menandakan CPMK-nya masih dibutuhkan).
            Cpmk::query()
                ->where('mk_id', $mk->id)
                ->whereDoesntHave('semesters')
                ->whereDoesntHave('mkCpmks.subcpmks.semesters')
                ->get()
                ->each->delete();

            activity()
                ->performedOn($mk)
                ->causedBy(auth()->user())
                ->withProperties(['semester_id' => $semesterId, 'ringkasan' => $ringkasan])
                ->log('reset paksa isian MK per semester');
        });

        return $ringkasan;
    }

    /**
     * @return Builder<SubcpmkKomponenPenilaian>
     */
    private function pemetaanQuery(Mk $mk, string $semesterId)
    {
        return SubcpmkKomponenPenilaian::query()
            ->where('semester_id', $semesterId)
            ->whereHas('komponenPenilaian', fn ($komponen) => $komponen->where('mk_id', $mk->id));
    }
}
