<?php

namespace App\Modules\Penilaian\Filament\Pages;

use App\Models\User;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kelas\Models\KelasMkMahasiswa;
use App\Modules\Penilaian\Filament\Pages\Concerns\HasKelasMkDosenPicker;
use App\Modules\Penilaian\Filament\Pages\Concerns\HasLaporanKelasMk;
use App\Modules\Penilaian\Models\NilaiMahasiswa;
use App\Modules\Penilaian\Policies\InputNilaiPolicy;
use App\Modules\Penilaian\Services\InputNilaiMatrixClipboardService;
use App\Modules\Penilaian\Services\PenilaianDosenService;
use App\Modules\Penilaian\Services\PenilaianMatrixService;
use App\Modules\Penilaian\Services\RincianNilaiService;
use App\Modules\Penilaian\Support\PenilaianSemesterTerpilih;
use App\Modules\Penilaian\Support\StatusValidasiNilai;
use App\Modules\Simulasi\Support\HanyaBaca;
use App\Support\Filament\NavigationGroupPeran;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class InputNilai extends Page
{
    use HasKelasMkDosenPicker;
    use HasLaporanKelasMk;

    /** Kalimat peringatan pada konfirmasi rinci/gabungkan untuk kelas yang sudah divalidasi. */
    public const KALIMAT_VALIDASI_ULANG = 'Kelas ini sudah divalidasi. Validasi nilai kelas ini harus dilakukan ulang.';

    /** Contoh judul sub-kolom bila belum ada asesmen yang dirinci untuk dijadikan contoh. */
    protected const CONTOH_JUDUL_SUBKOLOM = 'UTS/SubCPMK01.1';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static ?string $navigationLabel = 'Input Nilai';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Pengampu MK');
    }

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'penilaian/input-nilai';

    protected static ?string $title = 'Input Nilai';

    protected string $view = 'filament.modules.penilaian.pages.input-nilai';

    /**
     * Subset id kolom (KomponenPenilaian) yang dipilih untuk ditampilkan —
     * filter tampilan (ikut mempersempit Salin matriks), tidak memengaruhi
     * data yang disimpan lewat Simpan/Tempel dari Excel.
     *
     * @var list<string>
     */
    public array $kolomTerpilih = [];

    public bool $showKalkulasiBadge = false;

    /**
     * False bila matriks boleh dilihat tetapi tidak diubah (contoh terisi
     * simulasi yang hanya-baca). Hanya mengatur tampilan; save() dan
     * applyTempel() tetap memeriksa inputNilai sendiri.
     */
    #[Locked]
    public bool $bolehUbahNilai = true;

    /**
     * Snapshot nilai yang terakhir dimuat/disimpan — acuan dirty-state
     * tombol Simpan (atas & bawah).
     *
     * @var array<string, array<string, string|null>>
     */
    public array $nilaiTersimpan = [];

    /**
     * Snapshot skor sub-kolom (asesmen dirinci) yang terakhir dimuat/disimpan.
     *
     * @var array<string, array<string, string|null>>
     */
    public array $nilaiRinciTersimpan = [];

    /**
     * Menu/akses "Input Nilai" baru muncul bila dosen punya minimal satu
     * kelas yang sudah siap dinilai (asesmen MK sudah disusun koordinator)
     * pada semester terpilih — mencegah menu tampil/terbuka sebelum ada
     * satu pun kelas yang siap, walau belum ada kelas SPESIFIK dipilih
     * (itu baru dicek per-kelas lewat penugasanSelesai() di loadMatrix()).
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        if ($user === null || ! app(InputNilaiPolicy::class)->access($user)) {
            return false;
        }

        return PenilaianDosenService::adaKelasSiap($user, PenilaianSemesterTerpilih::currentId());
    }

    protected function afterKelasBerubah(): void
    {
        $this->showKalkulasiBadge = false;
        $this->nilaiTersimpan = [];
        $this->nilaiRinciTersimpan = [];
    }

    /**
     * Kolom yang sedang ditampilkan di layar setelah difilter lewat tombol
     * Filter kolom — hanya memengaruhi tampilan (dan Salin matriks), bukan
     * data yang tersimpan.
     *
     * @return list<array{id: string, label: string, asesmen: string, subcpmk: string, evaluasi_kode: string|null, cpl: string|null, bobot: float}>
     */
    public function getColumnsTampilProperty(): array
    {
        if ($this->kolomTerpilih === []) {
            return $this->columns;
        }

        return collect($this->columns)
            ->filter(fn (array $column): bool => in_array($column['id'], $this->kolomTerpilih, true))
            ->values()
            ->all();
    }

    public function loadMatrix(): void
    {
        $this->resetDataLaporan();

        if ($this->kelasMkId === null) {
            $this->nilaiTersimpan = [];
            $this->nilaiRinciTersimpan = [];

            return;
        }

        $kelasMk = KelasMk::query()->with('mkUnit')->find($this->kelasMkId);

        if (! $kelasMk instanceof KelasMk) {
            $this->nilaiTersimpan = [];
            $this->nilaiRinciTersimpan = [];

            return;
        }

        // Dosen menilai hanya setelah koordinator MK menyelesaikan penugasan.
        $this->penugasanBelumSelesai = ! $kelasMk->penugasanSelesai();

        if ($this->penugasanBelumSelesai) {
            $this->muatStatusValidasi($kelasMk, false);
            $this->nilaiTersimpan = [];
            $this->nilaiRinciTersimpan = [];

            return;
        }

        Gate::authorize('lihatNilai', $kelasMk);
        $this->bolehUbahNilai = Gate::allows('inputNilai', $kelasMk);

        $this->muatDataLaporan($kelasMk);

        // Reset filter tampilan ke "semua kolom" hanya saat pertama kali
        // dimuat atau saat berpindah kelas/MK (kolom terpilih lama tidak
        // valid lagi) — filter yang masih relevan (mis. setelah Simpan atau
        // Tempel dari Excel memuat ulang matriks) tetap dipertahankan.
        $idKolom = collect($this->columns)->pluck('id')->all();

        if ($this->kolomTerpilih === [] || array_diff($this->kolomTerpilih, $idKolom) !== []) {
            $this->kolomTerpilih = $idKolom;
        }

        $this->nilaiTersimpan = $this->salinNilaiSnapshot($this->nilai);
        $this->nilaiRinciTersimpan = $this->salinNilaiSnapshot($this->nilaiRinci);
    }

    public function save(): void
    {
        if ($this->kelasMkId === null) {
            return;
        }

        $kelasMk = KelasMk::query()->with('mkUnit')->findOrFail($this->kelasMkId);

        Gate::authorize('inputNilai', $kelasMk);

        $allowedKmmIds = KelasMkMahasiswa::query()
            ->where('kelas_mk_id', $kelasMk->id)
            ->pluck('id')
            ->all();

        $matrix = app(PenilaianMatrixService::class);
        $pivotIdsByKomponen = $matrix->pivotIdsByKomponen($matrix->komponenUntukKelas($kelasMk));
        // Dibaca ulang dari basis data, bukan dari state halaman: pemetaan
        // asesmen bisa berubah sejak halaman dimuat.
        $rincian = app(RincianNilaiService::class)->rincianUntukKelas($kelasMk);

        if ($this->rincianLayarBasi($rincian)) {
            Notification::make()
                ->title('Pemetaan atau rincian asesmen berubah. Muat ulang halaman sebelum menyimpan.')
                ->warning()
                ->send();

            return;
        }

        // Atomik: satu sel tak sah (atau galat lain) membatalkan semua tulisan,
        // termasuk gugurnya validasi nilai oleh observer.
        DB::transaction(function () use ($allowedKmmIds, $rincian, $pivotIdsByKomponen, $matrix): void {
            $this->simpanSkorRinci($allowedKmmIds, $rincian);

            foreach ($this->nilai as $kmmId => $cells) {
                if (! in_array($kmmId, $allowedKmmIds, true)) {
                    throw ValidationException::withMessages([
                        'nilai' => 'Data mahasiswa tidak valid untuk kelas ini.',
                    ]);
                }

                foreach ($cells as $komponenId => $value) {
                    if (! array_key_exists($komponenId, $pivotIdsByKomponen)) {
                        throw ValidationException::withMessages([
                            'nilai' => 'Data komponen penilaian tidak valid untuk kelas ini.',
                        ]);
                    }

                    // Nilai asesmen dirinci diturunkan dari sub-kolomnya; tidak
                    // pernah ditulis sebagai satu angka (itu akan menyamakan semua pivot).
                    if (array_key_exists($komponenId, $rincian)) {
                        continue;
                    }

                    $pivotIds = $pivotIdsByKomponen[$komponenId];

                    if ($value === null || $value === '') {
                        // Mengosongkan sel = mereset nilai asesmen ini untuk mahasiswa
                        // yang bersangkutan (dipakai juga saat tempel dari Excel hanya
                        // menyertakan sebagian asesmen) — hanya baris yang memang sudah
                        // tersimpan yang disentuh, agar tidak membuat baris kosong baru.
                        NilaiMahasiswa::query()
                            ->whereIn('subcpmk_komponenpenilaian_id', $pivotIds)
                            ->where('kelas_mk_mahasiswa_id', $kmmId)
                            ->whereNotNull('nilai')
                            ->get()
                            ->each(fn (NilaiMahasiswa $n) => $n->update(['nilai' => null]));

                        continue;
                    }

                    $numeric = (float) $value;

                    if ($numeric < 0 || $numeric > 100) {
                        throw ValidationException::withMessages([
                            "nilai.{$kmmId}.{$komponenId}" => 'Nilai harus antara 0 dan 100.',
                        ]);
                    }

                    foreach ($pivotIds as $pivotId) {
                        NilaiMahasiswa::query()->updateOrCreate(
                            [
                                'subcpmk_komponenpenilaian_id' => $pivotId,
                                'kelas_mk_mahasiswa_id' => $kmmId,
                            ],
                            [
                                'nilai' => $numeric,
                            ],
                        );
                    }
                }
            }

            $matrix->simpanNilaiAkhir(
                $this->columns,
                $matrix->terapkanRincian($this->nilai, $matrix->nilaiRinciUntukMatrix($this->rows, $rincian), $rincian),
            );
        });

        Notification::make()
            ->title('Tersimpan')
            ->success()
            ->send();

        $this->showKalkulasiBadge = true;
        $this->loadMatrix();
    }

    /**
     * Apakah himpunan asesmen dirinci beserta pivotnya di layar berbeda dari
     * keadaan basis data sekarang (pemetaan berubah atau rincian dinyalakan
     * dari tab lain). Menyimpan dari state basi akan menulis nilai yang tak
     * pernah diketik pengguna.
     *
     * @param  array<string, list<array{pivot_id: string, subcpmk_kode: string, bobot: float}>>  $rincianDb
     */
    protected function rincianLayarBasi(array $rincianDb): bool
    {
        $ringkas = function (array $rincian): array {
            $hasil = array_map(fn (array $pivots): array => collect($pivots)->pluck('pivot_id')->map(fn ($id): string => (string) $id)->sort()->values()->all(), $rincian);
            ksort($hasil);

            return $hasil;
        };

        return $ringkas($this->rincian) !== $ringkas($rincianDb);
    }

    /**
     * Menulis skor tiap sub-kolom asesmen yang dirinci. Kosong = reset pivot
     * itu saja (hanya baris yang sudah ada); tidak ada fan-out antar pivot.
     *
     * @param  list<string>  $allowedKmmIds
     * @param  array<string, list<array{pivot_id: string, subcpmk_kode: string, bobot: float}>>  $rincian
     */
    protected function simpanSkorRinci(array $allowedKmmIds, array $rincian): void
    {
        $pivotSah = collect($rincian)->flatten(1)->pluck('pivot_id')->all();

        foreach ($this->nilaiRinci as $kmmId => $skorPerPivot) {
            if (! in_array($kmmId, $allowedKmmIds, true)) {
                throw ValidationException::withMessages([
                    'nilaiRinci' => 'Data mahasiswa tidak valid untuk kelas ini.',
                ]);
            }

            foreach ($skorPerPivot as $pivotId => $value) {
                // Sisa state asesmen yang tak lagi dirinci (pemetaan berubah): abaikan.
                if (! in_array((string) $pivotId, $pivotSah, true)) {
                    continue;
                }

                if ($value === null || $value === '') {
                    NilaiMahasiswa::query()
                        ->where('subcpmk_komponenpenilaian_id', $pivotId)
                        ->where('kelas_mk_mahasiswa_id', $kmmId)
                        ->whereNotNull('nilai')
                        ->get()
                        ->each(fn (NilaiMahasiswa $n) => $n->update(['nilai' => null]));

                    continue;
                }

                $numeric = (float) $value;

                if ($numeric < 0 || $numeric > 100) {
                    throw ValidationException::withMessages([
                        "nilaiRinci.{$kmmId}.{$pivotId}" => 'Nilai harus antara 0 dan 100.',
                    ]);
                }

                NilaiMahasiswa::query()->updateOrCreate(
                    [
                        'subcpmk_komponenpenilaian_id' => $pivotId,
                        'kelas_mk_mahasiswa_id' => $kmmId,
                    ],
                    ['nilai' => $numeric],
                );
            }
        }
    }

    /**
     * Hitung ulang nilai asesmen (dan nilai akhir peserta di layar) dari skor
     * sub-kolom yang baru diubah, sebelum disimpan.
     */
    public function updatedNilaiRinci(mixed $value, ?string $key = null): void
    {
        $this->hitungUlangRincianLayar($key !== null ? explode('.', $key, 2)[0] : null);
    }

    /** @param  string|null  $kmmId  null = semua peserta (setelah tempel) */
    protected function hitungUlangRincianLayar(?string $kmmId): void
    {
        if ($this->rincian === []) {
            return;
        }

        $matrix = app(PenilaianMatrixService::class);

        $this->nilai = $matrix->terapkanRincian($this->nilai, $this->nilaiRinci, $this->rincian);

        foreach ($this->rows as $i => $row) {
            if ($kmmId !== null && $row['id'] !== $kmmId) {
                continue;
            }

            $idPeserta = $row['id'];
            $nilaiAkhir = $matrix->hitungNilaiAkhirMahasiswa($this->columns, $this->nilai[$idPeserta] ?? []);
            $this->rows[$i]['nilai_angka'] = $nilaiAkhir;
            $this->rows[$i]['nilai_huruf'] = $matrix->hurufDariNilaiAkhir($nilaiAkhir);
        }
    }

    /**
     * Komponen (id) yang boleh dirinci pada kelas terpilih: asesmen dengan
     * dua Sub-CPMK atau lebih (aturan sama dengan RincianNilaiService::bisaDirinci,
     * dihitung sekali per render agar tidak memuat ulang pemetaan per kolom).
     *
     * @return array<string, true>
     */
    public function getKomponenBisaDirinciProperty(): array
    {
        if ($this->kelasMkId === null || ! $this->bolehUbahNilai) {
            return [];
        }

        $kelasMk = KelasMk::query()->with('mkUnit')->find($this->kelasMkId);

        if (! $kelasMk instanceof KelasMk) {
            return [];
        }

        $matrix = app(PenilaianMatrixService::class);
        $hasil = [];

        foreach ($matrix->komponenUntukKelas($kelasMk) as $komponen) {
            if (count($matrix->pivotTerurut($komponen)) >= 2) {
                $hasil[$komponen->id] = true;
            }
        }

        return $hasil;
    }

    public function rinciAsesmen(string $komponenId): void
    {
        $this->ubahRincian($komponenId, true);
    }

    public function gabungkanAsesmen(string $komponenId): void
    {
        $this->ubahRincian($komponenId, false);
    }

    protected function ubahRincian(string $komponenId, bool $nyalakan): void
    {
        if ($this->kelasMkId === null) {
            return;
        }

        $kelasMk = KelasMk::query()->with('mkUnit')->findOrFail($this->kelasMkId);

        Gate::authorize('inputNilai', $kelasMk);

        // Mengubah rincian memuat ulang matriks; perubahan yang belum disimpan
        // akan hilang diam-diam, jadi ditolak.
        if ($this->adaPerubahanNilai()) {
            Notification::make()
                ->title('Simpan nilai dulu sebelum mengubah rincian.')
                ->warning()
                ->send();

            return;
        }

        $komponen = app(PenilaianMatrixService::class)
            ->komponenUntukKelas($kelasMk)
            ->firstWhere('id', $komponenId);

        abort_unless($komponen !== null, 404);

        $layanan = app(RincianNilaiService::class);

        if ($nyalakan) {
            $user = auth()->user();
            abort_unless($user instanceof User, 403);

            try {
                $layanan->nyalakan($kelasMk, $komponen, $user);
            } catch (ValidationException $e) {
                Notification::make()
                    ->title($e->validator->errors()->first() ?: 'Asesmen ini tidak bisa dirinci.')
                    ->danger()
                    ->send();

                return;
            }
        } else {
            $layanan->matikan($kelasMk, $komponen);
        }

        // Nilai akhir tersimpan diselaraskan dengan nilai asesmen yang kini
        // tampil (bisa basi bila pemetaan berubah sebelumnya); yang belum
        // pernah tersimpan tetap menunggu Simpan.
        app(PenilaianMatrixService::class)->simpanNilaiAkhirKelas($kelasMk, hanyaYangSudahAda: true);

        $this->loadMatrix();
    }

    protected function kelasTervalidasi(): bool
    {
        return $this->validasiDiwajibkan
            && $this->statusValidasi === StatusValidasiNilai::Tervalidasi->value;
    }

    /**
     * Rinci per Sub-CPMK dengan konfirmasi — hanya untuk kelas tervalidasi,
     * karena mengubah rincian menggugurkan validasi. Kelas lain memakai
     * tombol langsung (rinciAsesmen) tanpa konfirmasi.
     */
    public function rinciAsesmenAction(): Action
    {
        return Action::make('rinciAsesmen')
            ->label('Rinci per Sub-CPMK')
            ->color('gray')
            ->size('xs')
            ->requiresConfirmation()
            ->modalHeading('Rinci nilai asesmen per Sub-CPMK?')
            ->modalDescription('Nilai asesmen yang sedang tampil disalin ke setiap Sub-CPMK. '.self::KALIMAT_VALIDASI_ULANG)
            ->modalSubmitActionLabel('Rinci')
            ->modalCancelActionLabel('Batal')
            ->visible(fn (): bool => $this->bolehUbahNilai && $this->kelasTervalidasi())
            ->action(function (array $arguments): void {
                $this->rinciAsesmen((string) ($arguments['komponenId'] ?? ''));
            });
    }

    public function gabungkanAsesmenAction(): Action
    {
        return Action::make('gabungkanAsesmen')
            ->label('Gabungkan kembali')
            ->color('gray')
            ->size('xs')
            ->requiresConfirmation()
            ->modalHeading('Gabungkan kembali nilai asesmen?')
            ->modalDescription(fn (): string => 'Skor terpisah per Sub-CPMK akan hilang dan digantikan satu nilai asesmen (rata-rata tertimbang yang sedang tampil).'
                .($this->kelasTervalidasi() ? ' '.self::KALIMAT_VALIDASI_ULANG : ''))
            ->modalSubmitActionLabel('Gabungkan')
            ->modalCancelActionLabel('Batal')
            ->visible(fn (): bool => $this->bolehUbahNilai)
            ->action(function (array $arguments): void {
                $this->gabungkanAsesmen((string) ($arguments['komponenId'] ?? ''));
            });
    }

    /**
     * Kolom untuk Salin/Tempel: asesmen dirinci diurai menjadi satu kolom per
     * Sub-CPMK (id "p:{pivotId}", label "kode asesmen/kode Sub-CPMK").
     *
     * @param  list<array{id: string, label: string, asesmen: string}>  $columns
     * @return list<array{id: string, label: string}>
     */
    protected function kolomKlip(array $columns): array
    {
        $hasil = [];

        foreach ($columns as $column) {
            if (! isset($this->rincian[$column['id']])) {
                $hasil[] = ['id' => $column['id'], 'label' => $column['label']];

                continue;
            }

            foreach ($this->rincian[$column['id']] as $pivot) {
                $hasil[] = [
                    'id' => 'p:'.$pivot['pivot_id'],
                    'label' => $column['asesmen'].'/'.$pivot['subcpmk_kode'],
                ];
            }
        }

        return $hasil;
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    protected function nilaiKlip(): array
    {
        $hasil = $this->nilai;

        foreach ($this->nilaiRinci as $kmmId => $skorPerPivot) {
            foreach ($skorPerPivot as $pivotId => $skor) {
                $hasil[$kmmId]['p:'.$pivotId] = $skor;
            }
        }

        return $hasil;
    }

    public function applyTempel(string $raw): void
    {
        if (! $this->matrixSiapClipboard()) {
            throw ValidationException::withMessages([
                'paste_data' => 'Matriks nilai belum siap untuk ditempel.',
            ]);
        }

        $kelasMk = KelasMk::query()->findOrFail($this->kelasMkId);
        Gate::authorize('inputNilai', $kelasMk);

        $result = app(InputNilaiMatrixClipboardService::class)->applyPaste(
            $raw,
            $this->rows,
            $this->kolomKlip($this->columns),
            $this->nilaiKlip(),
            collect($this->columns)
                ->filter(fn (array $column): bool => isset($this->rincian[$column['id']]))
                ->pluck('asesmen')
                ->values()
                ->all(),
            $this->rincian !== [],
        );

        foreach ($result['nilai'] as $kmmId => $cells) {
            foreach ($cells as $kolomId => $value) {
                if (str_starts_with((string) $kolomId, 'p:')) {
                    $this->nilaiRinci[$kmmId][substr((string) $kolomId, 2)] = $value;
                } else {
                    $this->nilai[$kmmId][$kolomId] = $value;
                }
            }
        }

        $this->hitungUlangRincianLayar(null);

        $body = sprintf(
            '%d sel diperbarui pada %d mahasiswa. Klik Simpan untuk menyimpan ke database.',
            $result['applied_cells'],
            $result['matched_rows'],
        );

        if ($result['errors'] !== []) {
            $body .= ' Peringatan: '.implode(' ', array_slice($result['errors'], 0, 3));

            if (count($result['errors']) > 3) {
                $body .= ' …';
            }
        }

        Notification::make()
            ->title('Matriks diperbarui')
            ->body($body)
            ->success()
            ->send();
    }

    /**
     * Tombol Salin (1), Tempel (2), Simpan (3) — rata kiri di body card
     * Penilaian sebelum tabel. Simpan hanya muncul bila ada perubahan.
     *
     * @return list<Action>
     */
    public function getMatriksActionsKiri(): array
    {
        return [
            $this->salinNilaiAction(),
            $this->tempelNilaiAction(),
            $this->simpanNilaiAction(),
        ];
    }

    /**
     * Apakah matriks nilai di layar berbeda dari yang terakhir tersimpan.
     */
    public function adaPerubahanNilai(): bool
    {
        return $this->salinNilaiSnapshot($this->nilai) !== $this->salinNilaiSnapshot($this->nilaiTersimpan)
            || $this->salinNilaiSnapshot($this->nilaiRinci) !== $this->salinNilaiSnapshot($this->nilaiRinciTersimpan);
    }

    /**
     * @param  array<string, array<string, mixed>>  $nilai
     * @return array<string, array<string, string|null>>
     */
    protected function salinNilaiSnapshot(array $nilai): array
    {
        $snapshot = [];

        foreach ($nilai as $kmmId => $cells) {
            if (! is_array($cells)) {
                continue;
            }

            ksort($cells);

            foreach ($cells as $komponenId => $value) {
                $snapshot[(string) $kmmId][(string) $komponenId] = $this->normalisasiNilaiSel($value);
            }
        }

        ksort($snapshot);

        return $snapshot;
    }

    protected function normalisasiNilaiSel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return (string) $value;
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Tombol Filter kolom — rata kanan, sebaris dengan tombol kiri di atas.
     *
     * @return list<Action>
     */
    public function getMatriksActionsKanan(): array
    {
        return [
            $this->filterKolomAsesmenAction(),
        ];
    }

    protected function filterKolomAsesmenAction(): Action
    {
        return Action::make('filterKolomAsesmen')
            ->label('Filter kolom')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->visible(fn (): bool => count($this->columns) > 1)
            ->modalHeading('Filter kolom asesmen')
            ->modalDescription('Pilih asesmen yang ingin ditampilkan pada tabel penilaian. Hanya memengaruhi tampilan (dan Salin matriks), bukan nilai yang tersimpan.')
            ->modalSubmitActionLabel('Terapkan')
            ->modalCancelActionLabel('Batal')
            ->fillForm(fn (): array => ['kolom_terpilih' => $this->kolomTerpilih])
            ->schema([
                CheckboxList::make('kolom_terpilih')
                    ->hiddenLabel()
                    ->options(fn (): array => collect($this->columns)->pluck('asesmen', 'id')->all())
                    ->columns(2)
                    ->bulkToggleable()
                    ->required(),
            ])
            ->action(function (array $data): void {
                /** @var list<string> $kolomTerpilih */
                $kolomTerpilih = $data['kolom_terpilih'] ?? [];

                $this->kolomTerpilih = $kolomTerpilih;
            });
    }

    protected function salinNilaiAction(): Action
    {
        return Action::make('salinNilai')
            ->label('Salin matriks')
            ->icon(Heroicon::OutlinedClipboard)
            ->color('gray')
            ->badge('1')
            ->badgeColor('info')
            ->visible(fn (): bool => $this->matrixSiapClipboard())
            ->modalHeading('Salin matriks nilai')
            ->modalDescription('Salin ke Excel, edit nilai, lalu tempel kembali lewat tombol Tempel dari Excel.')
            ->modalSubmitActionLabel('Salin ke clipboard')
            ->modalCancelActionLabel('Tutup')
            ->schema([
                Placeholder::make('salin_petunjuk')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => new HtmlString(
                        '<p style="font-size:13px;opacity:.85;">'
                        .'Kolom: <strong>NIM</strong>, <strong>Nama</strong>, lalu tiap kolom kode asesmen '
                        .'(pemisah tab, siap tempel ke Excel).</p>'
                    )),
                Textarea::make('export_text')
                    ->label('Matriks nilai')
                    ->default(fn (): string => $this->teksSalinMatriks())
                    ->readOnly()
                    ->rows(12)
                    ->extraAttributes(['class' => 'font-mono text-xs']),
            ])
            ->action(function (): void {
                $teks = $this->teksSalinMatriks();

                if ($teks === '') {
                    Notification::make()
                        ->title('Tidak ada data')
                        ->body('Pilih kelas MK yang memiliki mahasiswa dan komponen penilaian.')
                        ->warning()
                        ->send();

                    return;
                }

                $this->js('navigator.clipboard.writeText('.json_encode($teks).')');

                Notification::make()
                    ->title('Disalin ke clipboard')
                    ->body('Tempel ke Excel, sesuaikan nilai, lalu impor lewat Tempel dari Excel.')
                    ->success()
                    ->send();
            });
    }

    protected function tempelNilaiAction(): Action
    {
        return Action::make('tempelNilai')
            ->label('Tempel dari Excel')
            ->icon(Heroicon::OutlinedClipboardDocument)
            ->color('gray')
            ->badge('2')
            ->badgeColor('warning')
            ->visible(fn (): bool => $this->matrixSiapClipboard() && $this->bolehUbahNilai)
            ->modalHeading('Tempel matriks nilai')
            ->modalDescription(fn (): string => $this->rincian !== []
                ? 'Tempel blok sel dari Excel termasuk baris judul kolom (NIM, Nama, lalu kode kolom). '
                    .'Asesmen yang dirinci memakai judul sub-kolom seperti '.$this->contohJudulSubkolom().'; tempel tanpa baris judul kolom ditolak.'
                : 'Tempel blok sel dari Excel (termasuk baris header NIM/Nama).')
            ->modalSubmitActionLabel('Terapkan ke matriks')
            ->modalCancelActionLabel('Batal')
            ->schema([
                Placeholder::make('tempel_contoh')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => $this->contohTabelTempelHtml()),
                Placeholder::make('tempel_petunjuk')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => new HtmlString(
                        '<div style="font-size:13px;opacity:.85;">'
                        .'<p style="margin-bottom:8px;"><strong>Petunjuk:</strong></p>'
                        .'<ul style="margin:0;padding-left:18px;">'
                        .'<li>Gunakan format yang sama dengan hasil salin matriks (NIM, Nama, kolom nilai).</li>'
                        .'<li>Pemisah tab dari Excel didukung; pipe (<code>|</code>) juga diterima.</li>'
                        .'<li>Baris dicocokkan berdasarkan NIM; nilai kosong akan dikosongkan.</li>'
                        .'<li>Boleh menyertakan sebagian kolom asesmen saja — kolom yang tidak disertakan tidak akan berubah.</li>'
                        .($this->rincian !== []
                            ? '<li>Asesmen yang dirinci per Sub-CPMK diisi per sub-kolom dengan judul seperti <code>'
                                .e($this->contohJudulSubkolom()).'</code>; baris judul kolom wajib disertakan.</li>'
                            : '')
                        .'<li>Setelah diterapkan, klik <strong>Simpan</strong> '
                        .'(tombol ber-badge 3 di atas, atau Simpan di bawah tabel).</li>'
                        .'</ul></div>'
                    )),
                Textarea::make('paste_data')
                    ->label('Data yang ditempel')
                    ->rows(12)
                    ->required()
                    ->extraAttributes(['class' => 'font-mono text-xs']),
            ])
            ->action(function (array $data): void {
                $this->applyTempel((string) ($data['paste_data'] ?? ''));
            });
    }

    protected function simpanNilaiAction(): Action
    {
        return Action::make('simpanNilai')
            ->label('Simpan')
            ->icon(Heroicon::OutlinedCheck)
            ->color('primary')
            ->badge('3')
            ->badgeColor('success')
            ->visible(fn (): bool => $this->matrixSiapClipboard() && $this->bolehUbahNilai && $this->adaPerubahanNilai())
            ->action(function (): void {
                $this->save();
            });
    }

    protected function teksSalinMatriks(): string
    {
        if (! $this->matrixSiapClipboard()) {
            return '';
        }

        return app(InputNilaiMatrixClipboardService::class)->exportTsv(
            $this->rows,
            $this->kolomKlip($this->getColumnsTampilProperty()),
            $this->nilaiKlip(),
        );
    }

    /**
     * Contoh tabel Excel (NIM, Nama, lalu kode asesmen) sebelum disalin —
     * dibangun dari kolom nyata kelas terpilih bila tersedia, agar contoh
     * yang ditampilkan relevan dengan asesmen mata kuliah ini.
     */
    protected function contohTabelTempelHtml(): HtmlString
    {
        // Ada asesmen dirinci: contoh memakai judul kolom tempel yang sebenarnya
        // (mis. Asesmen01/SUB-A), karena judul sub-kolom wajib disertakan.
        $kodeAsesmen = $this->rincian !== []
            ? collect($this->kolomKlip($this->columns))->pluck('label')->filter()->take(2)->values()
            : collect($this->columns)->pluck('asesmen')->filter()->take(2)->values();

        if ($kodeAsesmen->isEmpty()) {
            $kodeAsesmen = collect(['Asesmen01', 'Asesmen02']);
        }

        $headerHtml = collect(['NIM', 'Nama'])
            ->concat($kodeAsesmen)
            ->map(fn (string $h): string => '<th style="border:1px solid rgba(128,128,128,.4);padding:4px 10px;'
                .'background:rgba(128,128,128,.15);font-weight:700;white-space:nowrap;">'.e($h).'</th>')
            ->implode('');

        $contohBaris = [
            ['242151111117', 'Siti Samrotul Lulu', '100', '85'],
            ['242151111118', 'Budi Santoso', '90', '78'],
        ];

        $bodyHtml = collect($contohBaris)
            ->map(fn (array $baris): string => '<tr>'.collect(array_slice($baris, 0, 2 + $kodeAsesmen->count()))
                ->map(fn (string $v): string => '<td style="border:1px solid rgba(128,128,128,.3);padding:4px 10px;'
                    .'white-space:nowrap;">'.e($v).'</td>')
                ->implode('').'</tr>')
            ->implode('');

        return new HtmlString(
            '<p style="font-size:12px;font-weight:600;margin-bottom:4px;opacity:.85;">'
            .'Contoh tabel di Excel sebelum disalin:</p>'
            .'<div style="overflow-x:auto;margin-bottom:10px;">'
            .'<table style="border-collapse:collapse;font-size:11px;">'
            .'<thead><tr>'.$headerHtml.'</tr></thead>'
            .'<tbody>'.$bodyHtml.'</tbody>'
            .'</table>'
            .'</div>'
        );
    }

    /** Judul sub-kolom pertama kelas ini (mis. Asesmen01/SUB-A) sebagai contoh. */
    protected function contohJudulSubkolom(): string
    {
        foreach ($this->kolomKlip($this->columns) as $kolom) {
            if (str_starts_with($kolom['id'], 'p:')) {
                return $kolom['label'];
            }
        }

        return self::CONTOH_JUDUL_SUBKOLOM;
    }

    protected function matrixSiapClipboard(): bool
    {
        return $this->kelasMkId !== null
            && ! $this->penugasanBelumSelesai
            && $this->rows !== []
            && $this->columns !== [];
    }

    /**
     * Dosen pengampu mengisi blok F untuk kelasnya sendiri; tidak di ruang
     * simulasi hanya-baca.
     */
    public function bolehMengisiRtl(): bool
    {
        if ($this->kelasMkId === null || HanyaBaca::aktif()) {
            return false;
        }

        return KelasMk::query()
            ->whereKey($this->kelasMkId)
            ->where('dosen_pengampu_id', auth()->id())
            ->exists();
    }
}
