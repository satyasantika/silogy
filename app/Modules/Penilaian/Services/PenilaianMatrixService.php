<?php

namespace App\Modules\Penilaian\Services;

use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kelas\Models\KelasMkMahasiswa;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Models\NilaiMahasiswa;
use App\Modules\Penilaian\Models\SubcpmkKomponenPenilaian;
use Illuminate\Support\Collection;

/**
 * Membangun matriks nilai (kolom asesmen x baris mahasiswa) untuk satu
 * kelas MK — dipakai bersama oleh halaman Input Nilai (bisa diedit) dan
 * Portofolio (laporan, hanya baca), agar keduanya konsisten mengikuti
 * banyaknya asesmen (KomponenPenilaian) pada MK, bukan banyaknya interaksi
 * Sub-CPMK × asesmen.
 */
class PenilaianMatrixService
{
    /**
     * @return Collection<int, KomponenPenilaian>
     */
    public function komponenUntukKelas(KelasMk $kelasMk): Collection
    {
        $mkId = $kelasMk->mkUnit?->mk_id;

        // Pemetaan Sub-CPMK dibatasi ke semester kelas ini. Satu Asesmen kini
        // bisa berlaku di beberapa semester, jadi tanpa batas ini matriks
        // nilai akan memuat kolom milik semester lain — dan penyimpanan nilai
        // (InputNilai) memvalidasi kolomnya lewat daftar yang sama.
        $semesterId = (string) $kelasMk->semester_id;

        return KomponenPenilaian::query()
            ->where('mk_id', $mkId)
            ->untukSemester($semesterId)
            ->with([
                'evaluasi',
                'subcpmkKomponens' => fn ($query) => $query->where('semester_id', $semesterId),
                'subcpmkKomponens.subcpmk.mkCpmk.cplMk.cplBok.cpl',
            ])
            ->orderBy('kode')
            ->get();
    }

    /**
     * @param  Collection<int, KomponenPenilaian>  $komponens
     * @return list<array{id: string, label: string, asesmen: string, subcpmk: string, evaluasi_kode: string|null, cpl: string|null, bobot: float}>
     */
    public function kolomDariKomponens(Collection $komponens, string $semesterId): array
    {
        return $komponens
            ->map(fn (KomponenPenilaian $komponen): array => $this->kolomDariKomponen($komponen, $semesterId))
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: string, nim: string, nama: string, nilai_angka: float|null, nilai_huruf: string|null}>
     */
    public function barisUntukKelas(KelasMk $kelasMk, string $urutkanKolom = 'mahasiswas.nama'): array
    {
        $query = KelasMkMahasiswa::query()
            ->where('kelas_mk_id', $kelasMk->id)
            ->with('mahasiswa')
            ->join('mahasiswas', 'mahasiswas.id', '=', 'kelas_mk_mahasiswa.mahasiswa_id');

        // Urutan bawaan mengikuti daftar Sintesys; yang tanpa urutan
        // (ditambah manual) menyusul, diurutkan menurut nama.
        if ($urutkanKolom === 'mahasiswas.nama') {
            $query->orderByRaw('kelas_mk_mahasiswa.urutan IS NULL')
                ->orderBy('kelas_mk_mahasiswa.urutan');
        }

        return $query
            ->orderBy($urutkanKolom)
            ->select('kelas_mk_mahasiswa.*')
            ->get()
            ->map(fn (KelasMkMahasiswa $kmm): array => [
                'id' => $kmm->id,
                'nim' => $kmm->mahasiswa?->nim ?? '—',
                'nama' => $kmm->mahasiswa?->nama ?? '—',
                'nilai_angka' => $kmm->nilai_angka !== null ? (float) $kmm->nilai_angka : null,
                'nilai_huruf' => $kmm->nilai_huruf,
            ])
            ->values()
            ->all();
    }

    /**
     * Kolom matriks mengikuti banyaknya asesmen (KomponenPenilaian) pada MK,
     * bukan banyaknya interaksi Sub-CPMK × asesmen — satu asesmen bisa
     * dipetakan ke beberapa Sub-CPMK sekaligus, jadi nilai untuk satu kolom
     * asesmen disebar (fan-out) ke seluruh pivot Sub-CPMK di baliknya.
     *
     * @param  Collection<int, KomponenPenilaian>  $komponens
     * @return array<string, list<string>>
     */
    public function pivotIdsByKomponen(Collection $komponens): array
    {
        return $komponens
            ->mapWithKeys(fn (KomponenPenilaian $komponen): array => [
                $komponen->id => array_column($this->pivotTerurut($komponen), 'pivot_id'),
            ])
            ->all();
    }

    /**
     * Pivot Sub-CPMK satu asesmen, terurut menurut kode Sub-CPMK lalu id.
     * Satu aturan urutan untuk pembacaan nilai tak-dirinci (pivot pertama
     * yang dibaca) maupun rincian nilai per Sub-CPMK, supaya keduanya
     * selalu menunjuk pivot yang sama.
     *
     * @return list<array{pivot_id: string, subcpmk_kode: string, bobot: float}>
     */
    public function pivotTerurut(KomponenPenilaian $komponen): array
    {
        $pivots = $komponen->subcpmkKomponens
            ->map(fn ($pivot): array => [
                'pivot_id' => (string) $pivot->id,
                'subcpmk_kode' => (string) ($pivot->subcpmk->kode ?? ''),
                'bobot' => (float) $pivot->bobot,
            ])
            ->all();

        usort($pivots, fn (array $a, array $b): int => [$a['subcpmk_kode'], $a['pivot_id']] <=> [$b['subcpmk_kode'], $b['pivot_id']]);

        return $pivots;
    }

    /**
     * @param  list<array{id: string}>  $rows
     * @param  array<string, list<string>>  $pivotIdsByKomponen
     * @return array<string, array<string, string|null>>
     */
    public function nilaiUntukMatrix(array $rows, array $pivotIdsByKomponen): array
    {
        $nilai = [];

        foreach ($rows as $row) {
            $nilai[$row['id']] = [];

            foreach (array_keys($pivotIdsByKomponen) as $komponenId) {
                $nilai[$row['id']][$komponenId] = null;
            }
        }

        $allPivotIds = collect($pivotIdsByKomponen)->flatten()->values();
        $kmmIds = collect($rows)->pluck('id');

        if ($allPivotIds->isEmpty() || $kmmIds->isEmpty()) {
            return $nilai;
        }

        $existing = NilaiMahasiswa::query()
            ->whereIn('kelas_mk_mahasiswa_id', $kmmIds)
            ->whereIn('subcpmk_komponenpenilaian_id', $allPivotIds)
            ->get()
            ->groupBy('kelas_mk_mahasiswa_id');

        foreach ($rows as $row) {
            $milikRow = ($existing->get($row['id']) ?? collect())->keyBy('subcpmk_komponenpenilaian_id');

            foreach ($pivotIdsByKomponen as $komponenId => $pivotIds) {
                // Pivot pertama menurut urutan yang punya baris nilai.
                $nilaiRow = null;
                foreach ($pivotIds as $pivotId) {
                    $nilaiRow = $milikRow->get($pivotId);
                    if ($nilaiRow !== null) {
                        break;
                    }
                }

                $nilai[$row['id']][$komponenId] = $nilaiRow?->nilai !== null
                    ? (string) $nilaiRow->nilai
                    : null;
            }
        }

        return $nilai;
    }

    /**
     * Skor tiap pivot untuk asesmen yang dirinci.
     *
     * @param  list<array{id: string}>  $rows
     * @param  array<string, list<array{pivot_id: string, subcpmk_kode: string, bobot: float}>>  $rincian
     * @return array<string, array<string, string|null>> kmmId => pivotId => skor
     */
    public function nilaiRinciUntukMatrix(array $rows, array $rincian): array
    {
        if ($rincian === []) {
            return [];
        }

        $hasil = [];
        $pivotIds = collect($rincian)->flatten(1)->pluck('pivot_id')->all();

        foreach ($rows as $row) {
            $hasil[$row['id']] = [];
            foreach ($pivotIds as $pivotId) {
                $hasil[$row['id']][$pivotId] = null;
            }
        }

        if ($pivotIds === [] || $rows === []) {
            return $hasil;
        }

        $ada = NilaiMahasiswa::query()
            ->whereIn('kelas_mk_mahasiswa_id', array_column($rows, 'id'))
            ->whereIn('subcpmk_komponenpenilaian_id', $pivotIds)
            ->get();

        foreach ($ada as $baris) {
            if ($baris->nilai !== null) {
                $hasil[$baris->kelas_mk_mahasiswa_id][$baris->subcpmk_komponenpenilaian_id] = (string) $baris->nilai;
            }
        }

        return $hasil;
    }

    /**
     * Ganti sel asesmen yang dirinci dengan rata-rata tertimbang skor
     * pivotnya (string 2 desimal, null bila tak ada yang terisi).
     *
     * @param  array<string, array<string, string|null>>  $nilai
     * @param  array<string, array<string, string|null>>  $nilaiRinci
     * @param  array<string, list<array{pivot_id: string, subcpmk_kode: string, bobot: float}>>  $rincian
     * @return array<string, array<string, string|null>>
     */
    public function terapkanRincian(array $nilai, array $nilaiRinci, array $rincian): array
    {
        if ($rincian === []) {
            return $nilai;
        }

        $layanan = app(RincianNilaiService::class);

        foreach ($nilai as $kmmId => $nilaiBaris) {
            foreach ($rincian as $komponenId => $pivots) {
                $bobot = array_column($pivots, 'bobot', 'pivot_id');
                $agregat = $layanan->nilaiAsesmen($nilaiRinci[$kmmId] ?? [], $bobot);

                $nilai[$kmmId][$komponenId] = $agregat === null ? null : number_format($agregat, 2, '.', '');
            }
        }

        return $nilai;
    }

    /**
     * Kelengkapan nilai satu kelas: berapa sel (mahasiswa × asesmen yang
     * sudah dipetakan ke Sub-CPMK) yang semestinya diisi dan berapa yang
     * benar-benar terisi. Nilai 0 dihitung terisi; hanya null yang kosong —
     * supaya dosen diperingatkan bila ada nilai yang terlewat.
     *
     * @return array{nilai_total: int, nilai_terisi: int, mahasiswa_belum_lengkap: int, status_kelengkapan: 'belum'|'sebagian'|'lengkap'|'tanpa_asesmen'}
     */
    public function kelengkapanKelas(KelasMk $kelasMk): array
    {
        $pivotIdsByKomponen = array_filter(
            $this->pivotIdsByKomponen($this->komponenUntukKelas($kelasMk)),
            fn (array $pivotIds): bool => $pivotIds !== [],
        );
        $rows = $this->barisUntukKelas($kelasMk);
        $nilai = $this->nilaiUntukMatrix($rows, $pivotIdsByKomponen);

        // Asesmen dirinci: sel terisi hanya bila semua sub-kolomnya terisi.
        $rincian = array_intersect_key(app(RincianNilaiService::class)->rincianUntukKelas($kelasMk), $pivotIdsByKomponen);
        if ($rincian !== []) {
            $nilaiRinci = $this->nilaiRinciUntukMatrix($rows, $rincian);
            $nilai = $this->terapkanRincian($nilai, $nilaiRinci, $rincian);

            foreach ($nilai as $kmmId => $nilaiBaris) {
                foreach ($rincian as $komponenId => $pivots) {
                    foreach ($pivots as $pivot) {
                        if (($nilaiRinci[$kmmId][$pivot['pivot_id']] ?? null) === null) {
                            $nilai[$kmmId][$komponenId] = null;
                        }
                    }
                }
            }
        }

        $total = count($rows) * count($pivotIdsByKomponen);
        $terisi = 0;
        $mahasiswaBelumLengkap = 0;

        foreach ($nilai as $nilaiBaris) {
            $terisiBaris = count(array_filter($nilaiBaris, fn (?string $v): bool => $v !== null));
            $terisi += $terisiBaris;

            if ($terisiBaris < count($nilaiBaris)) {
                $mahasiswaBelumLengkap++;
            }
        }

        $status = match (true) {
            $total === 0 => 'tanpa_asesmen',
            $terisi === 0 => 'belum',
            $terisi < $total => 'sebagian',
            default => 'lengkap',
        };

        return [
            'nilai_total' => $total,
            'nilai_terisi' => $terisi,
            'mahasiswa_belum_lengkap' => $mahasiswaBelumLengkap,
            'status_kelengkapan' => $status,
        ];
    }

    /**
     * @param  list<array{id: string}>  $columns
     * @param  list<array{id: string}>  $rows
     * @param  array<string, array<string, string|null>>  $nilai
     * @return array<string, float|null>
     */
    public function rataRataKelas(array $columns, array $rows, array $nilai): array
    {
        $rataRata = [];

        foreach ($columns as $column) {
            $nilaiTerisi = [];

            foreach ($rows as $row) {
                $value = $nilai[$row['id']][$column['id']] ?? null;

                if ($value !== null && $value !== '') {
                    $nilaiTerisi[] = (float) $value;
                }
            }

            $rataRata[$column['id']] = $nilaiTerisi !== []
                ? round(array_sum($nilaiTerisi) / count($nilaiTerisi), 2)
                : null;
        }

        return $rataRata;
    }

    /**
     * Kolom tetap laporan Portofolio, berurutan. Pasangan Individu/Kelompok
     * SI-OBE sengaja dilebur menjadi satu kolom (permintaan pemilik produk
     * 11 Nov 2026); Tugas dan Quiz tetap terpisah. studi_kasus disertakan
     * untuk basis data yang belum menjalankan migrasi penyelarasan SI-OBE.
     *
     * @var array<string, array{label: string, kode: list<string>}>
     */
    public const KOLOM_PORTOFOLIO = [
        'partisipasi' => ['label' => 'Aktivitas Partisipatif', 'kode' => ['partisipasi_individu', 'partisipasi_kelompok']],
        'proyek' => ['label' => 'Hasil PjBL/PBL/IBL/CBL', 'kode' => ['proyek_individu', 'proyek_kelompok', 'studi_kasus']],
        'tugas' => ['label' => 'Tugas', 'kode' => ['tugas']],
        'quiz' => ['label' => 'Quiz', 'kode' => ['quiz']],
        'uts' => ['label' => 'UTS', 'kode' => ['uts']],
        'uas' => ['label' => 'UAS', 'kode' => ['uas']],
    ];

    /**
     * Kolom laporan Portofolio: enam jenis tetap (KOLOM_PORTOFOLIO), selalu
     * tampil walau bobotnya 0 supaya bentuk tabel seragam antarkelas. Satu
     * kolom bisa menampung beberapa asesmen (Tugas 1, Tugas 2, atau Individu
     * + Kelompok), jadi nilainya diakumulasi lewat nilaiEvaluasiUntukMatrix().
     * Jenis penilaian di luar daftar tetap tampil sebagai kolom tambahan di
     * belakang agar bobotnya tidak hilang dari laporan.
     *
     * @param  Collection<int, KomponenPenilaian>  $komponens
     * @return list<array{id: string, label: string, bobot: float, cpl: string|null, komponen_ids: list<string>}>
     */
    public function kolomEvaluasiDariKomponens(Collection $komponens, string $semesterId): array
    {
        $kunciUntukKode = [];

        foreach (self::KOLOM_PORTOFOLIO as $kunci => $definisi) {
            foreach ($definisi['kode'] as $kode) {
                $kunciUntukKode[$kode] = $kunci;
            }
        }

        $perKunci = $komponens->groupBy(
            fn (KomponenPenilaian $komponen): string => $kunciUntukKode[$komponen->evaluasi->kode ?? '']
                ?? 'lain:'.$komponen->evaluasi_id,
        );

        $susunKolom = function (string $kunci, string $label, Collection $group) use ($semesterId): array {
            $cplKodes = $group
                ->flatMap(fn (KomponenPenilaian $komponen) => $komponen->subcpmkKomponens)
                ->map(fn (SubcpmkKomponenPenilaian $skp): ?string => $skp->subcpmk?->mkCpmk?->cplMk?->cplBok?->cpl?->kode)
                ->filter()
                ->unique()
                ->sort()
                ->values();

            return [
                'id' => 'portofolio-'.$kunci,
                'label' => $label,
                'bobot' => round(
                    (float) $group->sum(fn (KomponenPenilaian $k): float => $k->bobotUntukSemester($semesterId)),
                    2,
                ),
                'cpl' => $cplKodes->isNotEmpty() ? $cplKodes->implode(', ') : null,
                'komponen_ids' => $group->pluck('id')->values()->all(),
            ];
        };

        $kolom = [];

        foreach (self::KOLOM_PORTOFOLIO as $kunci => $definisi) {
            $kolom[] = $susunKolom($kunci, $definisi['label'], $perKunci->get($kunci, collect()));
        }

        foreach ($perKunci as $kunci => $group) {
            if (! array_key_exists($kunci, self::KOLOM_PORTOFOLIO)) {
                $kolom[] = $susunKolom($kunci, $group->first()?->evaluasi?->nama ?? '—', $group);
            }
        }

        return $kolom;
    }

    /**
     * Akumulasi nilai per kelompok jenis penilaian (rata-rata berbobot bobot
     * KomponenPenilaian di baliknya) — sel yang belum dinilai dianggap 0,
     * konsisten dengan hitungNilaiAkhirMahasiswa(). Kolom tanpa asesmen
     * sama sekali bernilai null (ditampilkan "—"), bukan 0.
     *
     * @param  list<array{id: string, bobot: float}>  $columns  kolom asli per komponen (untuk lookup bobot)
     * @param  list<array{id: string, komponen_ids: list<string>}>  $kolomEvaluasi
     * @param  array<string, array<string, string|null>>  $nilai
     * @return array<string, array<string, float|null>>
     */
    public function nilaiEvaluasiUntukMatrix(array $columns, array $kolomEvaluasi, array $nilai): array
    {
        $bobotByKomponen = collect($columns)->pluck('bobot', 'id');

        $hasil = [];

        foreach ($nilai as $kmmId => $nilaiBaris) {
            $hasil[$kmmId] = [];

            foreach ($kolomEvaluasi as $kolom) {
                if ($kolom['komponen_ids'] === []) {
                    $hasil[$kmmId][$kolom['id']] = null;

                    continue;
                }

                $totalBobot = 0.0;
                $totalNilai = 0.0;

                foreach ($kolom['komponen_ids'] as $komponenId) {
                    $bobot = (float) ($bobotByKomponen[$komponenId] ?? 0);
                    $totalBobot += $bobot;

                    $nilaiSel = $nilaiBaris[$komponenId] ?? null;
                    $totalNilai += $bobot * ($nilaiSel !== null && $nilaiSel !== '' ? (float) $nilaiSel : 0.0);
                }

                $hasil[$kmmId][$kolom['id']] = $totalBobot > 0 ? round($totalNilai / $totalBobot, 2) : 0.0;
            }
        }

        return $hasil;
    }

    /**
     * Rata-rata kelas untuk kolom "Nilai Akhir" (nilai_angka tersimpan pada
     * KelasMkMahasiswa) — mahasiswa yang belum punya nilai akhir dikecualikan
     * dari rata-rata, konsisten dengan rataRataKelas() per kolom asesmen.
     *
     * @param  list<array{nilai_angka: float|null}>  $rows
     */
    public function rataRataNilaiAkhir(array $rows): ?float
    {
        $nilaiTerisi = collect($rows)
            ->pluck('nilai_angka')
            ->filter(fn (?float $nilai): bool => $nilai !== null)
            ->values();

        return $nilaiTerisi->isNotEmpty() ? round((float) $nilaiTerisi->avg(), 2) : null;
    }

    /**
     * Nilai akhir mahasiswa = jumlah berbobot seluruh kolom asesmen (bobot
     * komponen, bukan bobot per pivot Sub-CPMK); sel yang belum dinilai
     * dianggap 0 agar nilai akhir tetap bisa dihitung begitu minimal satu
     * asesmen tersimpan.
     *
     * @param  list<array{id: string, bobot: float}>  $columns
     * @param  array<string, string|null>  $nilaiBaris
     */
    public function hitungNilaiAkhirMahasiswa(array $columns, array $nilaiBaris): float
    {
        $total = 0.0;

        foreach ($columns as $column) {
            $nilai = $nilaiBaris[$column['id']] ?? null;
            $total += ($column['bobot'] / 100) * ($nilai !== null && $nilai !== '' ? (float) $nilai : 0.0);
        }

        return round($total, 2);
    }

    /**
     * Menyimpan nilai akhir (angka dan huruf) tiap peserta dari matriks nilai.
     * kelas_mk_mahasiswa.nilai_angka/nilai_huruf dibaca distribusi nilai,
     * kolom Nilai Akhir, IPK, dan dasbor, jadi semua jalur yang mengisi nilai
     * asesmen harus memanggil ini.
     *
     * @param  list<array{id: string, bobot: float}>  $columns
     * @param  array<string, array<string, string|null>>  $nilai
     */
    public function simpanNilaiAkhir(array $columns, array $nilai): void
    {
        foreach ($nilai as $kmmId => $nilaiBaris) {
            $nilaiAkhir = $this->hitungNilaiAkhirMahasiswa($columns, $nilaiBaris);

            KelasMkMahasiswa::query()
                ->whereKey($kmmId)
                ->update([
                    'nilai_angka' => $nilaiAkhir,
                    'nilai_huruf' => $this->hurufDariNilaiAkhir($nilaiAkhir),
                ]);
        }
    }

    /**
     * simpanNilaiAkhir() dari nilai asesmen yang sudah tersimpan untuk satu kelas.
     *
     * @param  bool  $hanyaYangSudahAda  true = hanya peserta yang nilai akhirnya sudah
     *                                   pernah tersimpan; nilai akhir yang masih kosong
     *                                   menunggu dosen menekan Simpan
     */
    public function simpanNilaiAkhirKelas(KelasMk $kelasMk, bool $hanyaYangSudahAda = false): void
    {
        $komponens = $this->komponenUntukKelas($kelasMk);
        $rows = $this->barisUntukKelas($kelasMk);

        if ($hanyaYangSudahAda) {
            $rows = array_values(array_filter($rows, fn (array $row): bool => $row['nilai_angka'] !== null));

            if ($rows === []) {
                return;
            }
        }

        $rincian = app(RincianNilaiService::class)->rincianUntukKelas($kelasMk);

        $this->simpanNilaiAkhir(
            $this->kolomDariKomponens($komponens, (string) $kelasMk->semester_id),
            $this->terapkanRincian(
                $this->nilaiUntukMatrix($rows, $this->pivotIdsByKomponen($komponens)),
                $this->nilaiRinciUntukMatrix($rows, $rincian),
                $rincian,
            ),
        );
    }

    /**
     * Skala huruf standar 10 tingkat (A s.d. E) — belum ada acuan skala
     * konversi lain di basis data, jadi dipakai konvensi umum perguruan
     * tinggi di Indonesia.
     */
    public function hurufDariNilaiAkhir(float $nilaiAkhir): string
    {
        return match (true) {
            $nilaiAkhir >= 85 => 'A',
            $nilaiAkhir >= 80 => 'A-',
            $nilaiAkhir >= 75 => 'B+',
            $nilaiAkhir >= 70 => 'B',
            $nilaiAkhir >= 65 => 'B-',
            $nilaiAkhir >= 60 => 'C+',
            $nilaiAkhir >= 55 => 'C',
            $nilaiAkhir >= 50 => 'C-',
            $nilaiAkhir >= 40 => 'D',
            default => 'E',
        };
    }

    /**
     * Bobot mutu standar perguruan tinggi Indonesia (skala 4.00) — dipakai
     * untuk menghitung IPK kumulatif dari huruf tiap mata kuliah.
     */
    public function bobotMutuDariHuruf(string $huruf): float
    {
        return match ($huruf) {
            'A' => 4.00,
            'A-' => 3.7,
            'B+' => 3.3,
            'B' => 3.0,
            'B-' => 2.7,
            'C+' => 2.3,
            'C' => 2.0,
            'C-' => 1.7,
            'D' => 1.0,
            default => 0.0,
        };
    }

    /**
     * Kelas warna badge nilai huruf (mis. A/A-, B+/B, C, D/E) untuk
     * ditampilkan berdampingan dengan nilai akhir mahasiswa pada baris
     * tabel. Kelas `silogy-badge`/`silogy-tone-*` didefinisikan di
     * resources/views/filament/hooks/status-badge-styles.blade.php
     * (punya varian gelap, tidak seperti hex mentah sebelumnya).
     *
     * @return array{class: string}
     */
    public function warnaNilaiHuruf(?string $huruf): array
    {
        return match (true) {
            $huruf === null || $huruf === '' => ['class' => 'silogy-tone-neutral'],
            str_starts_with($huruf, 'A') => ['class' => 'silogy-tone-success'],
            str_starts_with($huruf, 'B') => ['class' => 'silogy-tone-info'],
            str_starts_with($huruf, 'C') => ['class' => 'silogy-tone-warning'],
            default => ['class' => 'silogy-tone-danger'],
        };
    }

    /**
     * @return array{id: string, label: string, asesmen: string, subcpmk: string, evaluasi_kode: string|null, cpl: string|null, bobot: float}
     */
    protected function kolomDariKomponen(KomponenPenilaian $komponen, string $semesterId): array
    {
        $subcpmkKodes = $komponen->subcpmkKomponens
            ->pluck('subcpmk.kode')
            ->filter()
            ->unique()
            ->values();

        $cplKodes = $komponen->subcpmkKomponens
            ->map(fn (SubcpmkKomponenPenilaian $skp): ?string => $skp->subcpmk?->mkCpmk?->cplMk?->cplBok?->cpl?->kode)
            ->filter()
            ->unique()
            ->values();

        return [
            'id' => $komponen->id,
            'label' => $komponen->kode,
            'asesmen' => $komponen->kode,
            'subcpmk' => $subcpmkKodes->isNotEmpty() ? $subcpmkKodes->implode(', ') : '—',
            'evaluasi_kode' => $komponen->evaluasi?->kode,
            'cpl' => $cplKodes->isNotEmpty() ? $cplKodes->implode(', ') : null,
            'bobot' => round($komponen->bobotUntukSemester($semesterId), 2),
        ];
    }
}
