<?php

namespace App\Modules\MK\Filament\Resources;

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Institusi\Support\AcademicUnitScope;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kurikulum\Filament\Support\Concerns\HasKurikulumTerpilihFilter;
use App\Modules\Kurikulum\Filament\Support\Concerns\HasTimKurikulumUnitScope;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Exceptions\PenunjukanKoordinatorDitolak;
use App\Modules\MK\Filament\Resources\MkUnitResource\Pages\CreateMkUnit;
use App\Modules\MK\Filament\Resources\MkUnitResource\Pages\EditMkUnit;
use App\Modules\MK\Filament\Resources\MkUnitResource\Pages\ListMkUnits;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Policies\MkUnitPolicy;
use App\Modules\MK\Services\MkUnitResetService;
use App\Modules\MK\Services\MkUnitTarikKontrakService;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use App\Modules\MK\Support\PenawaranMkScope;
use App\Modules\MK\Support\SemesterKontrakPenawaran;
use App\Support\Filament\DelegasiMenu;
use App\Support\Filament\NavigationGroupPeran;
use App\Support\Filament\NavigationSortPeran;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;

class MkUnitResource extends Resource
{
    use HasKurikulumTerpilihFilter;
    use HasTimKurikulumUnitScope;

    protected static ?string $model = MkUnit::class;

    protected static ?string $policy = MkUnitPolicy::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Kurikulum');
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationSortPeran::resolve('penawaran-mk', 6);
    }

    protected static ?string $navigationLabel = 'Penawaran MK';

    protected static ?string $modelLabel = 'penawaran MK';

    protected static ?string $pluralModelLabel = 'penawaran MK';

    protected static ?string $slug = 'mk-units';

    protected static function kurikulumBannerCatatan(): ?string
    {
        return 'Penawaran MK yang tampil, diadaptasi, maupun diperbarui massal mengikuti kurikulum prodi ini.';
    }

    public static function shouldRegisterNavigation(): bool
    {
        if (DelegasiMenu::sembunyikanDariSuperAdmin()) {
            return false;
        }

        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        if ($user instanceof User && PenawaranMkScope::isKoordinatorMkOnly($user)) {
            return false;
        }

        return $user instanceof User && app(MkUnitPolicy::class)->viewAny($user);
    }

    /**
     * @return Collection<int, string>
     */
    public static function scopedTimKurikulumUnitIds(): Collection
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return collect();
        }

        return AcademicUnitScope::scopedMkUnitProdiIdsFor($user);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['mk.academicUnit', 'mk.koordinatorMk', 'mk.mkInduk.koordinatorMk', 'academicUnit']);
        $user = Auth::user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasRole('Super Admin')) {
            return $query;
        }

        if (PenawaranMkScope::isKoordinatorMkOnly($user)) {
            return PenawaranMkScope::penawaranMkQuery($user);
        }

        return static::scopeEloquentByTimKurikulumUnits($query);
    }

    /**
     * MK yang dapat diadaptasi unit penawaran: milik unit sendiri
     * atau milik unit induknya (fakultas/universitas).
     *
     * @return array<string, string>
     */
    public static function adaptableMkOptions(?string $unitId, ?Mk $mkSaatIni = null): array
    {
        if (blank($unitId)) {
            return [];
        }

        $unit = AcademicUnit::query()->find($unitId);

        if (! $unit) {
            return [];
        }

        $ids = AcademicUnitScope::ancestorIdsIncludingSelf($unit);

        $opsi = Mk::query()
            ->whereIn('academic_unit_id', $ids)
            ->whereNull('mk_induk_id')
            ->where('is_active', true)
            ->with('academicUnit')
            ->orderBy('nama')
            ->get()
            ->mapWithKeys(fn (Mk $mk): array => [
                $mk->id => "{$mk->nama} — {$mk->academicUnit?->nama_lengkap}",
            ])
            ->all();

        // MK yang sedang dipakai penawaran (mis. salinan prodi hasil penunjukan
        // koordinator, atau MK yang kini nonaktif) tetap harus punya label.
        if ($mkSaatIni !== null && ! array_key_exists($mkSaatIni->id, $opsi)) {
            $mkSaatIni->loadMissing('academicUnit');
            $opsi = [$mkSaatIni->id => "{$mkSaatIni->nama} — {$mkSaatIni->academicUnit?->nama_lengkap}"] + $opsi;
        }

        return $opsi;
    }

    public static function form(Schema $schema): Schema
    {
        $unitIds = static::scopedTimKurikulumUnitIds();

        return $schema
            ->components([
                Section::make('Adaptasi / Penawaran MK')
                    ->description('Pilih MK milik unit sendiri atau unit induk (fakultas/universitas), lalu tentukan kode dan semester pelaksanaannya di unit Anda.')
                    ->schema([
                        Select::make('academic_unit_id')
                            ->label('Unit penawaran')
                            ->options(static::timKurikulumUnitOptions())
                            ->searchable()
                            ->required()
                            ->default($unitIds->count() === 1 ? $unitIds->first() : null)
                            ->disabled($unitIds->count() === 1)
                            ->dehydrated()
                            ->live()
                            ->rule(fn (): In => Rule::in(static::scopedTimKurikulumUnitIds()->all()))
                            ->afterStateUpdated(fn (Set $set) => $set('mk_id', null)),

                        Select::make('mk_id')
                            ->label('Mata kuliah')
                            ->disabled(fn (?MkUnit $record): bool => $record !== null)
                            ->dehydrated()
                            ->helperText('Termasuk MK penciri universitas/fakultas dari unit induk.')
                            ->options(fn (Get $get, ?MkUnit $record): array => static::adaptableMkOptions($get('academic_unit_id'), $record?->mk))
                            ->searchable()
                            ->required()
                            ->rule(fn (Get $get, ?MkUnit $record): In => Rule::in(
                                array_keys(static::adaptableMkOptions($get('academic_unit_id'), $record?->mk)),
                            ))
                            ->rule(fn (Get $get, ?MkUnit $record): Unique => (new Unique('mk_units', 'mk_id'))
                                ->where('kurikulum_id', $record?->kurikulum_id ?? KurikulumTerpilih::currentId())
                                ->ignore($record?->id))
                            ->validationMessages([
                                'unique' => 'MK ini sudah ditawarkan pada kurikulum tersebut.',
                            ]),

                        TextInput::make('kode')
                            ->label('Kode MK di unit')
                            ->required()
                            ->maxLength(20)
                            ->rule(fn (Get $get, ?MkUnit $record): Unique => (new Unique('mk_units', 'kode'))
                                ->where('kurikulum_id', $record?->kurikulum_id ?? KurikulumTerpilih::currentId())
                                ->ignore($record?->id)),

                        TextInput::make('semester_ke')
                            ->label('Semester ke-')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(14),

                        Toggle::make('is_active')
                            ->label('Aktif')
                            ->default(true)
                            ->inline(false),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return static::applyKurikulumTerpilihTable(
            $table
                ->extraAttributes([
                    'class' => 'silogy-mk-semester-toolbar',
                ])
                ->columns([
                    TextColumn::make('mk.academicUnit.type')
                        ->label('MK Unit')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => match ($state) {
                            'university' => 'MK Universitas',
                            'faculty' => 'MK Fakultas',
                            'department' => 'MK Departemen',
                            'study_program' => 'MK Prodi',
                            default => (string) $state,
                        })
                        // Warna sama dengan badge jenis di Unit Akademik.
                        ->color(fn (?string $state): string => match ($state) {
                            'university' => 'primary',
                            'faculty' => 'info',
                            'department' => 'warning',
                            'study_program' => 'success',
                            default => 'gray',
                        }),
                    ViewColumn::make('mk.nama')
                        ->label('Mata kuliah')
                        ->searchable()
                        ->disabledClick()
                        ->view('filament.modules.mk.partials.mk-unit-koordinator-sel'),
                    TextColumn::make('kode')->label('Kode')->sortable(),
                    TextColumn::make('semester_ke')->label('Semester ke-')->sortable(),
                    TextColumn::make('jumlah_mahasiswa_kontrak')
                        ->label('Mahasiswa kontrak')
                        ->numeric()
                        ->alignEnd()
                        ->default(0)
                        ->sortable(query: function (Builder $query, string $direction): Builder {
                            return $query->orderBy('jumlah_mahasiswa_kontrak', $direction);
                        }),
                    IconColumn::make('is_active')->label('Aktif')->boolean(),
                ])
                ->filters([
                    static::semesterKontrakPenawaranFilter(),
                ])
                ->filtersLayout(FiltersLayout::AboveContent)
                ->filtersFormColumns(1)
                ->deferFilters(false)
                ->recordActions([
                    static::makeAturKoordinatorAction(),
                    static::makeTarikKontrakAction(),
                    DeleteAction::make()
                        ->authorize(fn (MkUnit $record): bool => auth()->user()?->can('update', $record) ?? false)
                        ->disabled(fn (MkUnit $record): bool => ! (auth()->user()?->can('delete', $record) ?? false))
                        ->tooltip(fn (MkUnit $record): ?string => (auth()->user()?->can('delete', $record) ?? false)
                            ? null
                            : 'Tidak bisa dihapus: penawaran ini sudah punya kelas/nilai. Reset data penawaran dulu.')
                        ->modalDescription('Hanya penawaran MK pada kurikulum ini yang dihapus; data MK-nya tidak ikut terhapus.')
                        ->before(function (MkUnit $record, DeleteAction $action): void {
                            if (! (auth()->user()?->can('delete', $record) ?? false)) {
                                $action->cancel();
                            }
                        }),
                ]),
            fn (Builder $query, Kurikulum $kurikulum): Builder => static::withJumlahMahasiswaKontrak(
                $query->where('kurikulum_id', $kurikulum->id),
            ),
        );
    }

    /**
     * Subquery jumlah mahasiswa kontrak pada semester penawaran terpilih.
     * Tidak memfilter baris MkUnit — hanya menambah kolom hitungan.
     *
     * @param  Builder<MkUnit>  $query
     * @return Builder<MkUnit>
     */
    protected static function withJumlahMahasiswaKontrak(Builder $query): Builder
    {
        $semesterId = SemesterKontrakPenawaran::currentId();

        return $query->addSelect([
            'jumlah_mahasiswa_kontrak' => DB::table('kelas_mk_mahasiswa')
                ->join('kelas_mk', 'kelas_mk.id', '=', 'kelas_mk_mahasiswa.kelas_mk_id')
                ->whereColumn('kelas_mk.mk_unit_id', 'mk_units.id')
                ->when(
                    filled($semesterId),
                    fn ($builder) => $builder->where('kelas_mk.semester_id', $semesterId),
                    fn ($builder) => $builder->whereRaw('0 = 1'),
                )
                ->selectRaw('count(*)'),
        ]);
    }

    protected static function semesterKontrakPenawaranFilter(): SelectFilter
    {
        return SelectFilter::make('semester_kontrak_penawaran')
            ->label('Semester')
            ->default(fn (): ?string => SemesterKontrakPenawaran::currentId())
            ->selectablePlaceholder(false)
            ->columnSpanFull()
            ->schema([
                Select::make('value')
                    ->label('Semester')
                    ->hiddenLabel()
                    ->prefix('Semester')
                    ->options(fn (): array => SemesterKontrakPenawaran::options())
                    ->default(fn (): ?string => SemesterKontrakPenawaran::currentId())
                    ->selectablePlaceholder(false)
                    ->native(true)
                    ->searchable(false)
                    ->live()
                    ->afterStateHydrated(function (Select $component, $state): void {
                        $resolved = static::resolveSemesterKontrakFilterState($state);

                        if (blank($resolved)) {
                            return;
                        }

                        $component->state($resolved);
                        SemesterKontrakPenawaran::set($resolved);
                    })
                    ->afterStateUpdated(function (Select $component, $state): void {
                        $resolved = static::resolveSemesterKontrakFilterState($state);

                        if (blank($resolved)) {
                            return;
                        }

                        if ($resolved !== $state) {
                            $component->state($resolved);
                        }

                        SemesterKontrakPenawaran::set($resolved);
                    }),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $semesterId = static::resolveSemesterKontrakFilterState($data['value'] ?? null);

                if (filled($semesterId)) {
                    SemesterKontrakPenawaran::set($semesterId);
                }

                // Filter hanya menyimpan session; baris MkUnit tetap ditampilkan.
                return $query;
            })
            ->indicateUsing(fn (): array => []);
    }

    protected static function resolveSemesterKontrakFilterState(mixed $state = null): ?string
    {
        $options = SemesterKontrakPenawaran::options();

        if ($options === []) {
            return null;
        }

        $candidate = filled($state) ? (string) $state : SemesterKontrakPenawaran::currentId();

        if (filled($candidate) && array_key_exists($candidate, $options)) {
            return $candidate;
        }

        return SemesterKontrakPenawaran::defaultId();
    }

    /**
     * Aksi tarik kontrak dengan modal konfirmasi pratinjau (pola /peserta-kelas).
     */
    /**
     * Modal set/ganti koordinator, dibuka dari link "Koordinator: …" pada kolom
     * Mata kuliah (tombolnya sendiri disembunyikan dari kolom aksi). Nilai
     * "bawaan" mengembalikan penawaran ke MK induk; selain itu id dosen.
     */
    protected static function makeAturKoordinatorAction(): Action
    {
        return Action::make('aturKoordinator')
            ->label('Atur koordinator')
            ->extraAttributes(['style' => 'display:none'])
            ->modalHeading(fn (?MkUnit $record): string => 'Koordinator MK — '.($record?->mk->nama ?? 'mata kuliah'))
            ->modalDescription(function (?MkUnit $record): string {
                if (! $record instanceof MkUnit) {
                    return '';
                }

                $layanan = app(PenunjukanKoordinatorMkService::class);
                $teks = "Penawaran {$record->kode}. ";

                if (! $layanan->akanMembuatSalinan($record)) {
                    return $teks.'Hanya mengganti koordinator; CPMK, Sub-CPMK, dan asesmen tidak berubah.';
                }

                $teks .= 'Memilih dosen membuat salinan MK milik prodi: pemetaan CPL-MK diwariskan dari MK induk, sedangkan CPMK, Sub-CPMK, dan asesmen mulai kosong sampai disusun prodi sendiri.';
                $ringkasan = app(MkUnitResetService::class)->ringkasan($record);

                if ($ringkasan['kelas'] > 0) {
                    $teks .= " Penawaran ini punya {$ringkasan['kelas']} kelas, {$ringkasan['mahasiswa']} mahasiswa, dan {$ringkasan['nilai']} nilai: reset data kelas lebih dulu.";
                }

                return $teks;
            })
            ->modalSubmitActionLabel('Simpan')
            ->visible(fn (?MkUnit $record): bool => $record instanceof MkUnit
                && (auth()->user()?->can('update', $record) ?? false))
            ->fillForm(function (?MkUnit $record): array {
                $mk = $record?->mk;

                return ['koordinator' => static::bolehBawaan($record) ? 'bawaan' : ($mk->koordinator_mk_id ?? '')];
            })
            ->schema(fn (?MkUnit $record): array => [
                Select::make('koordinator')
                    ->label('Koordinator MK')
                    ->options(function () use ($record): array {
                        $opsi = MkResource::koordinatorMkOptions();

                        if (! static::bolehBawaan($record)) {
                            return $opsi;
                        }

                        $induk = $record?->mk?->adalahSalinan() ? $record->mk->mkInduk : $record?->mk;
                        $nama = $induk?->koordinatorMk->full_name ?? 'belum ada';

                        return ['bawaan' => "Koordinator bawaan ({$nama})"] + $opsi;
                    })
                    ->searchable()
                    ->required(),
            ])
            ->extraModalFooterActions(fn (?MkUnit $record): array => $record instanceof MkUnit
                && app(MkUnitResetService::class)->adaData($record)
                ? [
                    Action::make('resetDataKelas')
                        ->label('Reset data kelas')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Reset data kelas penawaran ini?')
                        ->modalDescription(function () use ($record): string {
                            $r = app(MkUnitResetService::class)->ringkasan($record);

                            return "Menghapus {$r['kelas']} kelas, {$r['mahasiswa']} mahasiswa, dan {$r['nilai']} nilai penawaran ini. Tidak bisa dibatalkan.";
                        })
                        ->cancelParentActions()
                        ->action(function () use ($record): void {
                            app(MkUnitResetService::class)->reset($record);

                            Notification::make()->title('Data kelas penawaran direset.')->success()->send();
                        }),
                ]
                : [])
            ->action(function (MkUnit $record, array $data): void {
                $nilai = (string) ($data['koordinator'] ?? '');
                $layanan = app(PenunjukanKoordinatorMkService::class);

                try {
                    if ($nilai === 'bawaan') {
                        $layanan->pakaiBawaan($record);
                    } elseif (filled($nilai)) {
                        $layanan->tunjukSendiri($record, $nilai);
                    }
                } catch (PenunjukanKoordinatorDitolak $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Koordinator MK disimpan.')->success()->send();
            });
    }

    protected static function bolehBawaan(?MkUnit $mkUnit): bool
    {
        $mk = $mkUnit?->mk;

        return $mk !== null && ($mk->adalahSalinan() || $mk->academic_unit_id !== $mkUnit->academic_unit_id);
    }

    /**
     * Penawaran sudah pernah ditarik bila semester terpilih sudah punya
     * mahasiswa kontrak (kolom hitungan dari withJumlahMahasiswaKontrak).
     */
    protected static function sudahDitarik(?MkUnit $mkUnit): bool
    {
        return $mkUnit !== null && (int) ($mkUnit->jumlah_mahasiswa_kontrak ?? 0) > 0;
    }

    protected static function makeTarikKontrakAction(): Action
    {
        return Action::make('tarikKontrak')
            ->label(fn (?MkUnit $record): string => static::sudahDitarik($record) ? 'Tarik lagi' : 'Tarik data')
            ->icon(fn (?MkUnit $record) => static::sudahDitarik($record)
                ? Heroicon::OutlinedArrowPath
                : Heroicon::OutlinedArrowDownTray)
            ->color(fn (?MkUnit $record): string => static::sudahDitarik($record) ? 'warning' : 'primary')
            ->modalHeading(function (?MkUnit $record): string {
                $semesterId = SemesterKontrakPenawaran::currentId();
                $semester = filled($semesterId) ? Semester::query()->find($semesterId) : null;
                $service = app(MkUnitTarikKontrakService::class);
                $labelSumber = $service->labelSumber($service->sumberUntukSemester($semester));
                $kode = $record?->kode ?? 'penawaran';

                return "Tarik kontrak dari {$labelSumber} — {$kode}";
            })
            ->modalSubmitActionLabel('Impor sekarang')
            ->visible(fn (?MkUnit $record): bool => $record instanceof MkUnit
                && (auth()->user()?->can('update', $record) ?? false))
            ->schema(function (?MkUnit $record): array {
                if (! $record instanceof MkUnit) {
                    return [
                        Placeholder::make('konteks_kosong')
                            ->hiddenLabel()
                            ->content(new HtmlString(
                                '<p class="silogy-teks-danger" style="font-size:13px;">Penawaran MK tidak ditemukan.</p>',
                            )),
                        Hidden::make('preview_status')->default('validasi'),
                        Hidden::make('payload_json')->default('[]'),
                        Hidden::make('semester_id')->default(''),
                    ];
                }

                $semesterId = SemesterKontrakPenawaran::currentId();
                $semester = filled($semesterId) ? Semester::query()->find($semesterId) : null;

                if (! $semester instanceof Semester) {
                    return [
                        Placeholder::make('konteks_kosong')
                            ->hiddenLabel()
                            ->content(new HtmlString(
                                '<p class="silogy-teks-danger" style="font-size:13px;">Pilih semester terlebih dahulu lewat filter di atas tabel.</p>',
                            )),
                        Hidden::make('preview_status')->default('validasi'),
                        Hidden::make('payload_json')->default('[]'),
                        Hidden::make('semester_id')->default(''),
                    ];
                }

                $service = app(MkUnitTarikKontrakService::class);
                $sumber = $service->sumberUntukSemester($semester);
                $preview = $service->preview($record, $semester, $sumber);

                return [
                    Placeholder::make('konteks_info')
                        ->hiddenLabel()
                        ->content(new HtmlString($service->ringkasanPreviewHtml($record, $semester, $preview))),
                    Hidden::make('preview_status')->default($preview['status']),
                    Hidden::make('payload_json')->default(fn (): string => json_encode($preview['payload'] ?? [])),
                    Hidden::make('semester_id')->default($semester->id),
                ];
            })
            ->action(function (?MkUnit $record, array $data, $livewire): void {
                if (! $record instanceof MkUnit) {
                    return;
                }

                $semester = filled($data['semester_id'] ?? null)
                    ? Semester::query()->find($data['semester_id'])
                    : null;

                if (! $semester instanceof Semester) {
                    Notification::make()
                        ->title('Pilih semester terlebih dahulu')
                        ->warning()
                        ->send();

                    return;
                }

                $status = $data['preview_status'] ?? null;

                if ($status === 'ditunda') {
                    Notification::make()
                        ->title('Tarik data ditunda: koordinator MK belum ditetapkan')
                        ->body(app(PenunjukanKoordinatorMkService::class)->penghalangTarikData($record) ?? '')
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                if ($status !== 'ok') {
                    $service = app(MkUnitTarikKontrakService::class);
                    $labelSumber = $service->labelSumber($service->sumberUntukSemester($semester));

                    Notification::make()
                        ->title($status === 'kosong' ? 'Tidak ada data untuk diimpor' : "Gagal mengambil data dari {$labelSumber}")
                        ->body('Buka kembali dialog tarik data untuk memeriksa ulang ketersediaan data.')
                        ->warning()
                        ->send();

                    return;
                }

                $payload = json_decode((string) ($data['payload_json'] ?? '[]'), true);

                $service = app(MkUnitTarikKontrakService::class);
                $result = $service->tarik($record, $semester, is_array($payload) ? $payload : null);
                $service->kirimNotifikasi($result);

                $livewire->resetTable();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMkUnits::route('/'),
            'create' => CreateMkUnit::route('/create'),
            'edit' => EditMkUnit::route('/{record}/edit'),
        ];
    }
}
