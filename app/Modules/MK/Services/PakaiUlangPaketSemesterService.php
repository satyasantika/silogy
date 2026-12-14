<?php

namespace App\Modules\MK\Services;

use App\Modules\Kalender\Models\Semester;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\CpmkSemester;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\Subcpmk;
use App\Modules\MK\Models\SubcpmkSemester;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Models\KomponenPenilaianSemester;
use App\Modules\Penilaian\Models\SubcpmkKomponenPenilaian;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Tarik paket semester lain": melampirkan SELURUH isian MK dari satu semester
 * sumber ke semester tujuan dalam satu langkah — CPMK, Sub-CPMK, asesmen
 * beserta bobotnya, dan pemetaan Sub-CPMK ↔ asesmen — supaya dosen pengampu
 * tinggal mengisi nilai.
 *
 * Sepaket, bukan per komponen: semuanya atau tidak sama sekali (satu
 * transaksi). Hanya boleh bila semester tujuan masih kosong, sehingga tidak
 * ada isian baru yang tercampur dengan isian lama. Baris tidak disalin;
 * baris yang sama dilampirkan ke semester tujuan (ID tetap), sama seperti
 * pakai-ulang per bagian. Nilai mahasiswa tidak ikut.
 */
class PakaiUlangPaketSemesterService
{
    public function __construct(private readonly ResetIsianMkSemesterService $reset) {}

    /**
     * Semester (selain tujuan) yang punya CPMK untuk MK ini.
     *
     * @return list<string>
     */
    public function semesterSumber(Mk $mk, string $targetSemesterId): array
    {
        $ids = app(CpmkPakaiUlangSemesterService::class)->semesterIdsDenganData((string) $mk->id);

        return array_values(array_filter($ids, fn (string $id): bool => $id !== $targetSemesterId));
    }

    /**
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}
     */
    public function ringkasanSumber(Mk $mk, string $sumberSemesterId): array
    {
        return $this->reset->ringkasan($mk, $sumberSemesterId);
    }

    /**
     * Alasan paket tidak boleh ditarik, atau null bila boleh.
     */
    public function penghalang(Mk $mk, string $sumberSemesterId, string $targetSemesterId): ?string
    {
        if ($sumberSemesterId === $targetSemesterId) {
            return 'Semester sumber harus berbeda dari semester tujuan.';
        }

        if (! $this->reset->kosong($mk, $targetSemesterId)) {
            $kode = Semester::query()->find($targetSemesterId)->kode ?? '—';

            return "Semester {$kode} sudah punya isian. Kosongkan dulu lewat menu Reset Isian MK, atau pakai data semester lain per bagian.";
        }

        $sumber = $this->reset->ringkasan($mk, $sumberSemesterId);

        if ($sumber['cpmk'] === 0) {
            return 'Semester sumber belum punya CPMK.';
        }

        return null;
    }

    /**
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int}
     */
    public function jalankan(Mk $mk, string $sumberSemesterId, string $targetSemesterId): array
    {
        $alasan = $this->penghalang($mk, $sumberSemesterId, $targetSemesterId);

        if ($alasan !== null) {
            throw new DomainException($alasan);
        }

        return DB::transaction(function () use ($mk, $sumberSemesterId, $targetSemesterId): array {
            $hasil = ['cpmk' => 0, 'subcpmk' => 0, 'asesmen' => 0, 'pemetaan' => 0];

            Cpmk::query()->where('mk_id', $mk->id)->untukSemester($sumberSemesterId)->get()
                ->each(function (Cpmk $cpmk) use ($targetSemesterId, &$hasil): void {
                    CpmkSemester::query()->firstOrCreate(['cpmk_id' => $cpmk->id, 'semester_id' => $targetSemesterId]);
                    $hasil['cpmk']++;
                });

            Subcpmk::query()
                ->untukSemester($sumberSemesterId)
                ->whereHas('mkCpmk.cpmk', fn ($q) => $q->where('mk_id', $mk->id))
                ->get()
                ->each(function (Subcpmk $subcpmk) use ($sumberSemesterId, $targetSemesterId, &$hasil): void {
                    SubcpmkSemester::query()->firstOrCreate(
                        ['subcpmk_id' => $subcpmk->id, 'semester_id' => $targetSemesterId],
                        ['bobot' => $subcpmk->bobotUntukSemester($sumberSemesterId)],
                    );
                    $hasil['subcpmk']++;
                });

            KomponenPenilaian::query()->where('mk_id', $mk->id)->untukSemester($sumberSemesterId)->get()
                ->each(function (KomponenPenilaian $komponen) use ($sumberSemesterId, $targetSemesterId, &$hasil): void {
                    KomponenPenilaianSemester::query()->firstOrCreate(
                        ['komponen_penilaian_id' => $komponen->id, 'semester_id' => $targetSemesterId],
                        ['bobot' => $komponen->bobotUntukSemester($sumberSemesterId)],
                    );
                    $hasil['asesmen']++;

                    SubcpmkKomponenPenilaian::query()
                        ->where('komponen_penilaian_id', $komponen->id)
                        ->where('semester_id', $sumberSemesterId)
                        ->get()
                        ->each(function (SubcpmkKomponenPenilaian $pivot) use ($komponen, $targetSemesterId, &$hasil): void {
                            SubcpmkKomponenPenilaian::query()->firstOrCreate(
                                [
                                    'komponen_penilaian_id' => $komponen->id,
                                    'subcpmk_id' => $pivot->subcpmk_id,
                                    'semester_id' => $targetSemesterId,
                                ],
                                ['bobot' => $pivot->bobot],
                            );
                            $hasil['pemetaan']++;
                        });
                });

            activity()
                ->performedOn($mk)
                ->withProperties(['sumber' => $sumberSemesterId, 'target' => $targetSemesterId] + $hasil)
                ->log('tarik paket isian MK dari semester lain');

            return $hasil;
        });
    }
}
