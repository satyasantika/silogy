<?php

namespace App\Modules\Penilaian\Filament\Pages\Concerns;

use App\Models\User;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Penilaian\Services\CatatanRtlService;
use App\Modules\Penilaian\Services\DataLaporanKelasService;
use App\Modules\Penilaian\Services\EvaluasiCplService;
use App\Modules\Penilaian\Services\PenilaianMatrixService;
use App\Modules\Penilaian\Services\SidikLaporanKelas;
use App\Modules\Penilaian\Services\ValidasiNilaiService;
use App\Modules\Penilaian\Support\StatusValidasiNilai;
use App\Modules\Penilaian\Support\ValidatorNilaiScope;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

/**
 * Data & komputasi tab "Laporan" (Portofolio, Evaluasi CPL, Hasil Analisis
 * per Mahasiswa, Laporan Lengkap) untuk satu KelasMk — murni baca, dipakai
 * bersama oleh InputNilai (dosen pengampu, kelas sendiri) dan
 * LaporanKoordinator (koordinator MK, seluruh kelas yang ia koordinatori).
 */
trait HasLaporanKelasMk
{
    /**
     * @var list<array{id: string, nim: string, nama: string, nilai_angka: float|null, nilai_huruf: string|null}>
     */
    public array $rows = [];

    /**
     * Baris mahasiswa yang sama dengan $rows, tapi diurutkan berdasarkan NIM
     * — dipakai tab Laporan > Portofolio (baca-saja).
     *
     * @var list<array{id: string, nim: string, nama: string, nilai_angka: float|null, nilai_huruf: string|null}>
     */
    public array $portofolioRows = [];

    /**
     * @var list<array{id: string, label: string, asesmen: string, subcpmk: string, evaluasi_kode: string|null, cpl: string|null, bobot: float}>
     */
    public array $columns = [];

    /**
     * Portofolio sebagai teks bertab (TSV) untuk ditempel ke Excel: header,
     * satu baris per mahasiswa (urut NIM), lalu rata-rata kelas. Desimal
     * memakai koma agar terbaca sebagai angka di Excel berlokal Indonesia.
     */
    public function teksSalinPortofolio(): string
    {
        $angka = fn (?float $v): string => $v === null
            ? ''
            : str_replace('.', ',', rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0');
        $bersih = fn (string $t): string => trim((string) preg_replace('/[\t\r\n]+/', ' ', $t));

        $nilaiEvaluasi = $this->getNilaiEvaluasiProperty();
        $rataEvaluasi = $this->getRataRataEvaluasiProperty();

        $header = ['No', 'NIM', 'Nama', 'Nilai Akhir', 'Grade'];
        foreach ($this->kolomEvaluasi as $kolom) {
            $header[] = $bersih($kolom['label']).' ('.$angka((float) $kolom['bobot']).'%)';
        }
        $baris = [implode("\t", $header)];

        foreach ($this->portofolioRows as $i => $row) {
            $sel = [(string) ($i + 1), $bersih((string) $row['nim']), $bersih((string) $row['nama']),
                $angka($row['nilai_angka']), (string) ($row['nilai_huruf'] ?? '')];
            foreach ($this->kolomEvaluasi as $kolom) {
                $nilai = $nilaiEvaluasi[$row['id']][$kolom['id']] ?? null;
                $sel[] = $angka($nilai === null ? null : (float) $nilai);
            }
            $baris[] = implode("\t", $sel);
        }

        $rata = ['', '', 'Rata-rata Kelas', $angka($this->getRataRataNilaiAkhirProperty()), (string) ($this->getHurufRataRataKelasProperty() ?? '')];
        foreach ($this->kolomEvaluasi as $kolom) {
            $v = $rataEvaluasi[$kolom['id']] ?? null;
            $rata[] = $angka($v === null ? null : (float) $v);
        }
        $baris[] = implode("\t", $rata);

        return implode("\n", $baris);
    }

    /**
     * Kolom laporan Portofolio, dikelompokkan per jenis penilaian (Evaluasi)
     * bukan per KomponenPenilaian — lihat PenilaianMatrixService::kolomEvaluasiDariKomponens().
     *
     * @var list<array{id: string, label: string, bobot: float, cpl: string|null, komponen_ids: list<string>}>
     */
    public array $kolomEvaluasi = [];

    /**
     * @var array<string, array<string, string|null>>
     */
    public array $nilai = [];

    /**
     * Asesmen yang dirinci per Sub-CPMK: komponenId => pivot terurut.
     *
     * @var array<string, list<array{pivot_id: string, subcpmk_kode: string, bobot: float}>>
     */
    public array $rincian = [];

    /**
     * Skor tiap pivot asesmen dirinci: kmmId => pivotId => skor.
     *
     * @var array<string, array<string, string|null>>
     */
    public array $nilaiRinci = [];

    /**
     * @var list<array{cpl_id: string, cpl_kode: string, cpl_deskripsi: string, kontribusi: list<array{nama: string, bobot: float}>, rata_rata: float|null, tercapai: bool}>
     */
    public array $ketercapaianCpl = [];

    /**
     * Ketercapaian tiap Sub-CPMK (bagian C3); turunan, tidak masuk sidik.
     *
     * @var list<array{kode: string, nama: string|null, rata_rata: float|null, mencapai: int, dinilai: int, status: 'tercapai'|'lemah'|null, dasar: 'terpisah'|'tak_dibedakan', terlemah: bool}>
     */
    public array $ketercapaianSubcpmk = [];

    /**
     * @var list<array{huruf: string, jumlah: int, persentase: float}>
     */
    public array $distribusiNilaiHuruf = [];

    /**
     * @var list<array{
     *     cpl_kode: string, cpl_deskripsi: string, cpl_rowspan: int, cpl_awal: bool,
     *     cpl_rata_rata: float|null, cpl_target: int, cpl_tercapai: bool,
     *     cpmk_kode: string, cpmk_deskripsi: string, cpmk_rowspan: int, cpmk_awal: bool, cpmk_rata_rata: float|null,
     *     subcpmk_kode: string, subcpmk_deskripsi: string, subcpmk_rowspan: int, subcpmk_awal: bool, subcpmk_rata_rata: float|null,
     *     indikator: string, sumber_data: string, pk: float|null, rn: float|null, pk_x_rn: float|null,
     * }>
     */
    public array $detailCplCpmkSubcpmk = [];

    /**
     * @var array{groups: list<array{label: string, bobot_persen: float, rows: list<array{evaluasi_nama: string, asesmen: list<array{kode: string, nama: string, bobot: float}>, bobot_total: float, cpls: list<array{kode: string, deskripsi: string|null}>, cpmks: list<array{kode: string, deskripsi: string|null}>}>}>, total_bobot: float}|null
     */
    public ?array $rencanaEvaluasi = null;

    public int $targetCapaianLulusan = 75;

    /**
     * Blok F "Analisis & Rencana Tindak Lanjut" (lihat CatatanRtlService::blok()).
     *
     * @var array{baris: list<array{cpl_id: string, kode: string, deskripsi: string, rata_rata: float, analisis: string|null, rencana: string|null}>, umum: string|null, semua_tercapai: bool, terakhir: array{nama: string, waktu: string}|null}
     */
    public array $blokRtl = ['baris' => [], 'umum' => null, 'semua_tercapai' => false, 'terakhir' => null];

    /**
     * Isian formulir blok F (hanya dipakai bila boleh mengisi).
     *
     * @var array{cpl: array<string, array{analisis: string|null, rencana: string|null}>, umum: string|null}
     */
    public array $isianRtl = ['cpl' => [], 'umum' => null];

    public bool $penugasanBelumSelesai = false;

    /** Sidik isi laporan, dihitung pada request yang sama dengan pemuatan data. */
    #[Locked]
    public ?string $sidikLaporan = null;

    /** Nilai StatusValidasiNilai untuk kelas terpilih. */
    #[Locked]
    public string $statusValidasi = 'belum';

    /** Apakah kurikulum kelas terpilih mewajibkan validasi nilai (switch menyala). */
    #[Locked]
    public bool $validasiDiwajibkan = true;

    /**
     * @var array{nama: string, jabatan: string|null, waktu: string}|null
     */
    #[Locked]
    public ?array $infoValidasi = null;

    /**
     * Reset seluruh state laporan — dipanggil sebelum memuat ulang (atau
     * saat belum ada kelas terpilih).
     */
    protected function resetDataLaporan(): void
    {
        $this->nilai = [];
        $this->rincian = [];
        $this->nilaiRinci = [];
        $this->rows = [];
        $this->portofolioRows = [];
        $this->columns = [];
        $this->kolomEvaluasi = [];
        $this->ketercapaianCpl = [];
        $this->ketercapaianSubcpmk = [];
        $this->distribusiNilaiHuruf = [];
        $this->detailCplCpmkSubcpmk = [];
        $this->rencanaEvaluasi = null;
        $this->penugasanBelumSelesai = false;
        $this->sidikLaporan = null;
        $this->statusValidasi = StatusValidasiNilai::Belum->value;
        $this->validasiDiwajibkan = true;
        $this->infoValidasi = null;
        $this->blokRtl = ['baris' => [], 'umum' => null, 'semua_tercapai' => false, 'terakhir' => null];
        $this->isianRtl = ['cpl' => [], 'umum' => null];
    }

    /**
     * Apakah pengguna ini boleh mengisi blok F untuk kelas terpilih.
     * Bawaan: tidak (Laporan Koordinator = baca saja); InputNilai menimpanya.
     */
    public function bolehMengisiRtl(): bool
    {
        return false;
    }

    protected function muatBlokRtl(KelasMk $kelasMk): void
    {
        $this->terapkanBlokRtl(app(CatatanRtlService::class)->blok($kelasMk, $this->ketercapaianCpl));
    }

    /**
     * @param  array{baris: list<array{cpl_id: string, kode: string, deskripsi: string, rata_rata: float, analisis: string|null, rencana: string|null}>, umum: string|null, semua_tercapai: bool, terakhir: array{nama: string, waktu: string}|null}  $blok
     */
    private function terapkanBlokRtl(array $blok): void
    {
        $this->blokRtl = $blok;
        $this->isianRtl = [
            'cpl' => collect($this->blokRtl['baris'])
                ->mapWithKeys(fn (array $baris): array => [$baris['cpl_id'] => [
                    'analisis' => $baris['analisis'],
                    'rencana' => $baris['rencana'],
                ]])
                ->all(),
            'umum' => $this->blokRtl['umum'],
        ];
    }

    public function simpanCatatanRtl(): void
    {
        $kelasMk = $this->kelasMkId !== null
            ? KelasMk::query()->with('mkUnit')->find($this->kelasMkId)
            : null;
        $user = auth()->user();

        if ($kelasMk === null || ! $user instanceof User || ! $this->bolehMengisiRtl()) {
            return;
        }

        try {
            app(CatatanRtlService::class)->simpan($kelasMk, $user, $this->isianRtl);
        } catch (AuthorizationException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $this->muatBlokRtl($kelasMk);
        $this->muatStatusValidasi($kelasMk, true);

        Notification::make()->title('Catatan evaluasi disimpan')->success()->send();
    }

    /**
     * Memuat seluruh data laporan untuk satu KelasMk — pemanggil bertanggung
     * jawab memvalidasi penugasanSelesai() dan otorisasi sebelum memanggil ini.
     */
    protected function muatDataLaporan(KelasMk $kelasMk): void
    {
        $data = app(DataLaporanKelasService::class)->muat($kelasMk);

        $this->columns = $data['columns'];
        $this->kolomEvaluasi = $data['kolomEvaluasi'];
        $this->rows = $data['rows'];
        $this->portofolioRows = $data['portofolioRows'];
        $this->nilai = $data['nilai'];
        $this->rincian = $data['rincian'];
        $this->nilaiRinci = $data['nilaiRinci'];
        $this->targetCapaianLulusan = $data['targetCapaianLulusan'];
        $this->ketercapaianCpl = $data['ketercapaianCpl'];
        $this->ketercapaianSubcpmk = $data['ketercapaianSubcpmk'];
        $this->distribusiNilaiHuruf = $data['distribusiNilaiHuruf'];
        $this->detailCplCpmkSubcpmk = $data['detailCplCpmkSubcpmk'];
        $this->rencanaEvaluasi = $data['rencanaEvaluasi'];
        $this->terapkanBlokRtl($data['blokRtl']);
        $this->muatStatusValidasi($kelasMk, true);
    }

    /**
     * Isi laporan yang menentukan sidik validasi — tanpa data volatil
     * (waktu, metadata "terakhir diubah"). Identitas kelas (Blok A) dibaca
     * langsung dari KelasMk, sama seperti yang dirender Blok A.
     *
     * @return array<string, mixed>
     */
    protected function dataUntukSidik(?KelasMk $kelasMk = null): array
    {
        $layanan = app(DataLaporanKelasService::class);
        $kelasMk ??= $this->kelasMkId !== null ? KelasMk::query()->find($this->kelasMkId) : null;

        return $layanan->untukSidik([
            'identitas' => $kelasMk instanceof KelasMk ? $layanan->identitas($kelasMk) : null,
            'rows' => $this->rows,
            'columns' => $this->columns,
            'kolomEvaluasi' => $this->kolomEvaluasi,
            'nilai' => $this->nilai,
            'rincian' => $this->rincian,
            'nilaiRinci' => $this->nilaiRinci,
            'ketercapaianCpl' => $this->ketercapaianCpl,
            'distribusiNilaiHuruf' => $this->distribusiNilaiHuruf,
            'detailCplCpmkSubcpmk' => $this->detailCplCpmkSubcpmk,
            'rencanaEvaluasi' => $this->rencanaEvaluasi,
            'targetCapaianLulusan' => $this->targetCapaianLulusan,
            'blokRtl' => $this->blokRtl,
        ]);
    }

    /**
     * Hitung sidik (null bila laporan tidak dimuat), periksa terhadap
     * validasi tersimpan, dan isi status serta info validator.
     */
    protected function muatStatusValidasi(KelasMk $kelasMk, bool $laporanDimuat): void
    {
        $this->sidikLaporan = $laporanDimuat
            ? app(SidikLaporanKelas::class)->dariData($this->dataUntukSidik($kelasMk))
            : null;

        $this->validasiDiwajibkan = $kelasMk->validasiDiwajibkan();
        $status = app(ValidasiNilaiService::class)->periksa($kelasMk, $this->sidikLaporan);
        $this->statusValidasi = $status->value;
        $this->infoValidasi = null;

        if ($status !== StatusValidasiNilai::Tervalidasi) {
            return;
        }

        $baris = $kelasMk->validasiNilai()->with('validator')->first();

        if ($baris === null || $baris->validator === null) {
            return;
        }

        $unit = $kelasMk->loadMissing('mkUnit.academicUnit')->mkUnit?->academicUnit;
        $jabatan = $unit === null ? null : ValidatorNilaiScope::jabatanUntuk($baris->validator, $unit);

        $this->infoValidasi = [
            'nama' => $baris->validator->namaDenganGelar(),
            'jabatan' => $jabatan,
            'waktu' => Carbon::parse($baris->divalidasi_at)->locale('id')->translatedFormat('d F Y H:i'),
        ];
    }

    /**
     * Apakah isi laporan yang dirender SEKARANG sama dengan yang divalidasi:
     * status tersimpan Tervalidasi dan sidik state komponen saat ini (mis.
     * nilai yang diketik/ditempel tapi belum disimpan) sama dengan sidik saat
     * dimuat. Murni baca — tidak menulis apa pun.
     */
    public function laporanSesuaiValidasi(): bool
    {
        // Validasi tidak diwajibkan kurikulum: laporan bebas cetak.
        if (! $this->validasiDiwajibkan) {
            return true;
        }

        if ($this->statusValidasi !== StatusValidasiNilai::Tervalidasi->value || $this->sidikLaporan === null) {
            return false;
        }

        return hash_equals($this->sidikLaporan, app(SidikLaporanKelas::class)->dariData($this->dataUntukSidik()));
    }

    /**
     * Kelengkapan nilai kelas terpilih — sumber banner "Data belum lengkap".
     *
     * @return array{nilai_total: int, nilai_terisi: int, mahasiswa_belum_lengkap: int, status_kelengkapan: string}|null
     */
    public function getKelengkapanKelasAktifProperty(): ?array
    {
        $kelasMk = $this->kelasMkId !== null
            ? KelasMk::query()->with('mkUnit')->find($this->kelasMkId)
            : null;

        return $kelasMk !== null
            ? app(PenilaianMatrixService::class)->kelengkapanKelas($kelasMk)
            : null;
    }

    /**
     * Rata-rata kelas per kolom asesmen, dihitung dari nilai yang sudah dimuat.
     *
     * @return array<string, float|null>
     */
    public function getRataRataKelasProperty(): array
    {
        return app(PenilaianMatrixService::class)->rataRataKelas($this->columns, $this->rows, $this->nilai);
    }

    /**
     * Rata-rata ketercapaian seluruh CPL pada MK ini — dipakai baris
     * rekapitulasi penutup tabel Evaluasi CPL v2.
     */
    public function getRataRataKeseluruhanCplProperty(): ?float
    {
        return app(EvaluasiCplService::class)->rataRataKeseluruhan($this->ketercapaianCpl);
    }

    /**
     * Nilai laporan Portofolio per (mahasiswa, jenis penilaian) — akumulasi
     * dari seluruh KomponenPenilaian di bawah jenis penilaian tersebut.
     *
     * @return array<string, array<string, float>>
     */
    public function getNilaiEvaluasiProperty(): array
    {
        return app(PenilaianMatrixService::class)->nilaiEvaluasiUntukMatrix($this->columns, $this->kolomEvaluasi, $this->nilai);
    }

    /**
     * @return array<string, float|null>
     */
    public function getRataRataEvaluasiProperty(): array
    {
        return app(PenilaianMatrixService::class)->rataRataKelas($this->kolomEvaluasi, $this->rows, $this->getNilaiEvaluasiProperty());
    }

    /**
     * Rata-rata kelas untuk kolom "Nilai" (Nilai Akhir) pada laporan
     * Portofolio.
     */
    public function getRataRataNilaiAkhirProperty(): ?float
    {
        return app(PenilaianMatrixService::class)->rataRataNilaiAkhir($this->rows);
    }

    /**
     * Huruf yang mewakili rata-rata kelas pada kolom "Grade" laporan
     * Portofolio, diturunkan dari rata-rata nilai akhir kelas.
     */
    public function getHurufRataRataKelasProperty(): ?string
    {
        $rataRataNilaiAkhir = $this->getRataRataNilaiAkhirProperty();

        return $rataRataNilaiAkhir !== null
            ? app(PenilaianMatrixService::class)->hurufDariNilaiAkhir($rataRataNilaiAkhir)
            : null;
    }

    /**
     * Warna badge nilai huruf (mis. A/A-, B+/B, C, D/E) untuk ditampilkan
     * berdampingan dengan nilai akhir mahasiswa pada baris tabel.
     *
     * @return array{class: string}
     */
    public function warnaNilaiHuruf(?string $huruf): array
    {
        return app(PenilaianMatrixService::class)->warnaNilaiHuruf($huruf);
    }

    /**
     * Tone badge ketercapaian CPMK/Sub-CPMK vs target kelulusan CPL.
     *
     * @return array{class: string}
     */
    public function warnaKetercapaian(?float $nilai, float|int|null $target): array
    {
        if ($nilai === null) {
            return ['class' => 'silogy-tone-neutral'];
        }

        $batas = $target !== null ? (float) $target : 75.0;

        if ($nilai >= $batas) {
            return ['class' => 'silogy-tone-success'];
        }

        if ($nilai >= $batas * 0.75) {
            return ['class' => 'silogy-tone-warning'];
        }

        return ['class' => 'silogy-tone-danger'];
    }

    /**
     * Identitas MK/kelas untuk kop laporan gabungan — sumber yang sama dengan
     * kunci "identitas" pada sidik validasi. "dosen" selalu diambil
     * dari dosen pengampu kelas yang sedang dilihat (bukan user yang login),
     * karena koordinator MK bisa melihat laporan kelas milik dosen lain.
     *
     * @return array{nama: string, kode: string, sks: int, semester: string, dosen: string, target: int}
     */
    public function getIdentitasMkProperty(): array
    {
        $kelasMk = $this->kelasMkId !== null ? KelasMk::query()->find($this->kelasMkId) : null;
        $identitas = $kelasMk instanceof KelasMk ? app(DataLaporanKelasService::class)->identitas($kelasMk) : null;

        return [
            'nama' => $identitas['mk_nama'] ?? '—',
            'kode' => $identitas['mk_kode'] ?? '—',
            'sks' => $identitas['sks'] ?? 0,
            'semester' => $this->getSemesterTerpilihProperty(),
            'dosen' => $identitas['dosen'] ?? '—',
            'target' => $this->targetCapaianLulusan,
        ];
    }

    /**
     * Data 4 grafik jaring laba-laba tab Laporan (CPL, CPMK, Sub-CPMK, dan
     * rata-rata per Asesmen), sudah dalam bentuk siap-pakai Chart.js
     * (`labels` + satu `datasets[0].data`).
     *
     * @return array<string, array{labels: list<string>, data: list<float>}>
     */
    public function getRadarDataProperty(): array
    {
        if ($this->kelasMkId === null) {
            return [];
        }

        $kelasMk = KelasMk::query()->with('mkUnit')->find($this->kelasMkId);

        if (! $kelasMk instanceof KelasMk) {
            return [];
        }

        $ringkasan = app(EvaluasiCplService::class)->ringkasanRadarKelas($kelasMk);

        $asesmen = collect($this->columns)
            ->map(fn (array $column): array => [
                'label' => $column['asesmen'],
                'nilai' => $this->rataRataKelas[$column['id']] ?? 0.0,
            ])
            ->values()
            ->all();

        $keSet = fn (array $items): array => [
            'labels' => collect($items)->pluck('label')->all(),
            'data' => collect($items)->pluck('nilai')->map(fn ($n): float => (float) $n)->all(),
        ];

        return [
            'cpl' => $keSet($ringkasan['cpl']),
            'cpmk' => $keSet($ringkasan['cpmk']),
            'subcpmk' => $keSet($ringkasan['subcpmk']),
            'asesmen' => $keSet($asesmen),
        ];
    }

    /**
     * Tombol "Capaian" pada tab Laporan > Hasil Analisis per Mahasiswa —
     * satu instance per baris mahasiswa, di-bind ke kmmId lewat ->arguments()
     * saat dirender (lihat partial laporan-kelas-tabs.blade.php).
     */
    public function capaianMahasiswaAction(): Action
    {
        return Action::make('capaianMahasiswa')
            ->label('Capaian')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->size('sm')
            ->modalWidth(Width::SixExtraLarge)
            ->modalHeading(function (array $arguments): string {
                $mahasiswa = collect($this->rows)->firstWhere('id', $arguments['kmmId'] ?? null);

                if ($mahasiswa === null) {
                    return 'Detail Capaian Mahasiswa';
                }

                return sprintf(
                    'Detail Capaian Mahasiswa — %s - %s',
                    $mahasiswa['nim'],
                    mb_strtoupper($mahasiswa['nama']),
                );
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->schema(fn (array $arguments): array => [
                Placeholder::make('detail_capaian_mahasiswa')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => $this->capaianMahasiswaHtml($arguments['kmmId'] ?? null)),
            ]);
    }

    protected function capaianMahasiswaHtml(?string $kmmId): HtmlString
    {
        if ($kmmId === null || $this->kelasMkId === null) {
            return new HtmlString('<p style="font-size:13px;opacity:.7;">Data tidak ditemukan.</p>');
        }

        $kelasMk = KelasMk::query()->with('mkUnit')->find($this->kelasMkId);

        if (! $kelasMk instanceof KelasMk) {
            return new HtmlString('<p style="font-size:13px;opacity:.7;">Data tidak ditemukan.</p>');
        }

        $mahasiswa = collect($this->rows)->firstWhere('id', $kmmId);
        $evaluasiCpl = app(EvaluasiCplService::class);

        $ringkasanRadar = $evaluasiCpl->ringkasanRadarKelas($kelasMk, $kmmId);
        $keSet = fn (array $items): array => [
            'labels' => collect($items)->pluck('label')->all(),
            'data' => collect($items)->pluck('nilai')->map(fn ($n): float => (float) $n)->all(),
        ];

        $nilaiEvaluasiMahasiswa = $this->getNilaiEvaluasiProperty()[$kmmId] ?? [];
        // Hanya jenis yang punya asesmen: kolom Portofolio 0% tidak boleh
        // muncul sebagai sumbu bernilai 0 yang menyesatkan.
        $kolomBerasesmen = collect($this->kolomEvaluasi)
            ->filter(fn (array $kolom): bool => $kolom['komponen_ids'] !== [])
            ->values();
        $radarPenugasan = [
            'labels' => $kolomBerasesmen->pluck('label')->all(),
            'data' => $kolomBerasesmen
                ->map(fn (array $kolom): float => $nilaiEvaluasiMahasiswa[$kolom['id']] ?? 0.0)
                ->all(),
        ];

        return new HtmlString(view('filament.modules.penilaian.partials.capaian-mahasiswa', [
            'mahasiswa' => $mahasiswa,
            'warnaHuruf' => $this->warnaNilaiHuruf($mahasiswa['nilai_huruf'] ?? null),
            'ketercapaian' => $evaluasiCpl->ketercapaianCplPerKelas($kelasMk, $kmmId),
            'detail' => $evaluasiCpl->detailCplCpmkSubcpmk($kelasMk, $kmmId),
            'radarCpmk' => $keSet($ringkasanRadar['cpmk']),
            'radarSubcpmk' => $keSet($ringkasanRadar['subcpmk']),
            'radarPenugasan' => $radarPenugasan,
            'penilaianTersedia' => ($mahasiswa['nilai_angka'] ?? null) !== null,
            'kmmId' => $kmmId,
        ])->render());
    }

    abstract public function getMkTerpilihProperty(): mixed;

    abstract public function getSemesterTerpilihProperty(): string;
}
