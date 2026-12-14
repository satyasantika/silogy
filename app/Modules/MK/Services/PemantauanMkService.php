<?php

namespace App\Modules\MK\Services;

use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\MK\Models\Mk;
use App\Modules\Penilaian\Services\PenilaianMatrixService;
use Illuminate\Support\Facades\DB;

/**
 * Pemantauan koordinator MK per semester: kesiapan isian (CPMK → asesmen),
 * penarikan mahasiswa dari Sintesys, dan kelengkapan nilai tiap kelas.
 *
 * Semester yang tampil bukan urutan tetap: hanya semester yang benar-benar
 * dipakai MK ini (punya kelas atau punya isian) sampai semester aktif, supaya
 * MK pilihan yang tidak ditawarkan di suatu semester tidak terbaca "kurang".
 */
class PemantauanMkService
{
    public function __construct(
        private readonly ResetIsianMkSemesterService $isian,
        private readonly PenilaianMatrixService $matriks,
    ) {}

    /**
     * @return list<array{
     *     semester_id: string, kode: string, aktif: bool,
     *     isian: array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int},
     *     kendala: string|null,
     *     penawaran: list<array{kode: string, kelas: int, mahasiswa: int, terakhir: string|null, status: 'belum_ditarik'|'tanpa_mahasiswa'|'sudah'}>,
     *     kelas: list<array{id: string, kode_kelas: string, penawaran: string, dosen_id: string|null, dosen: string, peserta: int, terisi: int, total: int, persen: int, status: string}>
     * }>
     */
    public function untukMk(Mk $mk): array
    {
        $aktif = Semester::query()->where('status_aktif', true)->first();
        $batasKode = $aktif->kode ?? null;

        $penawaranIds = DB::table('mk_units')->where('mk_id', $mk->id)->pluck('kode', 'id');

        $semesterIds = collect()
            ->merge(DB::table('kelas_mk')->whereIn('mk_unit_id', $penawaranIds->keys())->pluck('semester_id'))
            ->merge(DB::table('cpmk_semester')
                ->join('cpmk', 'cpmk.id', '=', 'cpmk_semester.cpmk_id')
                ->where('cpmk.mk_id', $mk->id)->pluck('cpmk_semester.semester_id'))
            ->merge(DB::table('komponen_penilaian_semester')
                ->join('komponen_penilaian', 'komponen_penilaian.id', '=', 'komponen_penilaian_semester.komponen_penilaian_id')
                ->where('komponen_penilaian.mk_id', $mk->id)->pluck('komponen_penilaian_semester.semester_id'))
            ->unique()
            ->values();

        $semesters = Semester::query()
            ->whereIn('id', $semesterIds)
            ->when($batasKode !== null, fn ($q) => $q->where('kode', '<=', $batasKode))
            ->orderByDesc('kode')
            ->get();

        return $semesters->map(fn (Semester $semester): array => $this->semester($mk, $semester, $penawaranIds->all(), $aktif?->id === $semester->id))
            ->all();
    }

    /**
     * @param  array<string, string>  $penawaranIds  id penawaran => kode
     * @return array<string, mixed>
     */
    private function semester(Mk $mk, Semester $semester, array $penawaranIds, bool $aktif): array
    {
        $kelasList = KelasMk::query()
            ->whereIn('mk_unit_id', array_keys($penawaranIds))
            ->where('semester_id', $semester->id)
            ->with(['dosenPengampu', 'semester', 'mkUnit.mk'])
            ->orderBy('mk_unit_id')
            ->orderBy('kode_kelas')
            ->get();

        $penawaran = [];

        foreach ($penawaranIds as $unitId => $kode) {
            $kelasUnit = $kelasList->where('mk_unit_id', $unitId);
            $mahasiswa = $kelasUnit->isEmpty() ? 0 : DB::table('kelas_mk_mahasiswa')
                ->whereIn('kelas_mk_id', $kelasUnit->pluck('id'))->count();
            $terakhir = $kelasUnit->isEmpty() ? null : DB::table('kelas_mk_mahasiswa')
                ->whereIn('kelas_mk_id', $kelasUnit->pluck('id'))->max('created_at');

            $penawaran[] = [
                'kode' => (string) $kode,
                'kelas' => $kelasUnit->count(),
                'mahasiswa' => $mahasiswa,
                'terakhir' => $terakhir !== null ? (string) $terakhir : null,
                'status' => match (true) {
                    $kelasUnit->isEmpty() => 'belum_ditarik',
                    $mahasiswa === 0 => 'tanpa_mahasiswa',
                    default => 'sudah',
                },
            ];
        }

        $kelas = $kelasList->map(function (KelasMk $k) use ($penawaranIds): array {
            $peserta = DB::table('kelas_mk_mahasiswa')->where('kelas_mk_id', $k->id)->count();
            $kendala = $k->kendalaPenugasan();

            if ($kendala !== null) {
                $ringkas = ['nilai_terisi' => 0, 'nilai_total' => 0, 'status_kelengkapan' => 'asesmen_belum_siap'];
            } elseif ($peserta === 0) {
                $ringkas = ['nilai_terisi' => 0, 'nilai_total' => 0, 'status_kelengkapan' => 'tanpa_mahasiswa'];
            } else {
                $ringkas = $this->matriks->kelengkapanKelas($k);
            }

            $total = (int) $ringkas['nilai_total'];
            $terisi = (int) $ringkas['nilai_terisi'];

            return [
                'id' => (string) $k->id,
                'kode_kelas' => (string) $k->kode_kelas,
                'penawaran' => (string) ($penawaranIds[$k->mk_unit_id] ?? ''),
                'dosen_id' => $k->dosen_pengampu_id !== null ? (string) $k->dosen_pengampu_id : null,
                'dosen' => (string) ($k->dosenPengampu->full_name ?? 'Belum ada dosen pengampu'),
                'peserta' => $peserta,
                'terisi' => $terisi,
                'total' => $total,
                'persen' => $total > 0 ? (int) floor($terisi / $total * 100) : 0,
                'status' => (string) $ringkas['status_kelengkapan'],
            ];
        })->values()->all();

        $kendalaSemester = $kelasList->isNotEmpty()
            ? $kelasList->first()->kendalaPenugasan()
            : $this->kendalaTanpaKelas($mk, $semester);

        return [
            'semester_id' => (string) $semester->id,
            'kode' => (string) $semester->kode,
            'aktif' => $aktif,
            'isian' => $this->isian->ringkasan($mk, (string) $semester->id),
            'kendala' => $kendalaSemester,
            'penawaran' => $penawaran,
            'kelas' => $kelas,
        ];
    }

    /**
     * Ringkasan kelas satu MK pada satu semester: sudah ditarik atau belum,
     * dan sejauh mana nilainya terisi (ketat, semua kelas digabung).
     *
     * @return array{kelas: int, mahasiswa: int, terisi: int, total: int, persen: int, penarikan: 'belum_ditarik'|'tanpa_mahasiswa'|'sudah', penilaian: 'belum_ditarik'|'tanpa_mahasiswa'|'asesmen_belum_siap'|'belum'|'sebagian'|'lengkap'}
     */
    public function ringkasanKelas(Mk $mk, string $semesterId): array
    {
        $kelasList = KelasMk::query()
            ->where('semester_id', $semesterId)
            ->whereHas('mkUnit', fn ($q) => $q->where('mk_id', $mk->id))
            ->with(['semester', 'mkUnit.mk'])
            ->get();

        $mahasiswa = 0;
        $terisi = 0;
        $total = 0;
        $siap = true;

        foreach ($kelasList as $kelas) {
            $peserta = DB::table('kelas_mk_mahasiswa')->where('kelas_mk_id', $kelas->id)->count();
            $mahasiswa += $peserta;

            if ($kelas->kendalaPenugasan() !== null) {
                $siap = false;

                continue;
            }

            if ($peserta > 0) {
                $ringkas = $this->matriks->kelengkapanKelas($kelas);
                $terisi += (int) $ringkas['nilai_terisi'];
                $total += (int) $ringkas['nilai_total'];
            }
        }

        $penarikan = match (true) {
            $kelasList->isEmpty() => 'belum_ditarik',
            $mahasiswa === 0 => 'tanpa_mahasiswa',
            default => 'sudah',
        };

        $penilaian = match (true) {
            $penarikan !== 'sudah' => $penarikan,
            ! $siap => 'asesmen_belum_siap',
            $total === 0 || $terisi === 0 => 'belum',
            $terisi < $total => 'sebagian',
            default => 'lengkap',
        };

        return [
            'kelas' => $kelasList->count(),
            'mahasiswa' => $mahasiswa,
            'terisi' => $terisi,
            'total' => $total,
            'persen' => $total > 0 ? (int) floor($terisi / $total * 100) : 0,
            'penarikan' => $penarikan,
            'penilaian' => $penilaian,
        ];
    }

    /**
     * Alasan isian MK belum siap pada satu semester, atau null bila siap.
     * Bila sudah ada kelas, dipakai aturan penugasan kelas (termasuk total
     * bobot 100%); bila belum, cukup keberadaan CPMK hingga pemetaan.
     */
    public function kendalaIsian(Mk $mk, string $semesterId): ?string
    {
        $kelas = KelasMk::query()
            ->where('semester_id', $semesterId)
            ->whereHas('mkUnit', fn ($q) => $q->where('mk_id', $mk->id))
            ->first();

        if ($kelas instanceof KelasMk) {
            return $kelas->kendalaPenugasan();
        }

        $semester = Semester::query()->find($semesterId);

        return $semester instanceof Semester ? $this->kendalaTanpaKelas($mk, $semester) : 'Semester tidak ditemukan.';
    }

    /**
     * Semester tanpa kelas: kesiapan dinilai dari isian saja.
     */
    private function kendalaTanpaKelas(Mk $mk, Semester $semester): ?string
    {
        $r = $this->isian->ringkasan($mk, (string) $semester->id);

        return match (true) {
            $r['cpmk'] === 0 => "Belum ada CPMK pada semester {$semester->kode}.",
            $r['subcpmk'] === 0 => "Belum ada Sub-CPMK pada semester {$semester->kode}.",
            $r['asesmen'] === 0 => "Belum ada asesmen pada semester {$semester->kode}.",
            $r['pemetaan'] === 0 => "Asesmen belum dipetakan ke Sub-CPMK pada semester {$semester->kode}.",
            default => null,
        };
    }
}
