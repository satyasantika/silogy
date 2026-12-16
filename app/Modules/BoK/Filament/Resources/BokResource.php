<?php

namespace App\Modules\BoK\Filament\Resources;

use App\Modules\BoK\Filament\Resources\BokResource\Pages\CreateBok;
use App\Modules\BoK\Filament\Resources\BokResource\Pages\EditBok;
use App\Modules\BoK\Filament\Resources\BokResource\Pages\ListBoks;
use App\Modules\BoK\Models\Bok;
use App\Modules\BoK\Models\BokKodeOverride;
use App\Modules\CPL\Models\Cpl;
use App\Modules\Kurikulum\Filament\Support\Concerns\HasKurikulumTerpilihFilter;
use App\Modules\Kurikulum\Filament\Support\Concerns\HasTimKurikulumUnitScope;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\CplBokAdaptasiScope;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Support\Filament\DelegasiMenu;
use App\Support\Filament\NavigationGroupPeran;
use App\Support\Filament\NavigationSortPeran;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class BokResource extends Resource
{
    use HasKurikulumTerpilihFilter;
    use HasTimKurikulumUnitScope;

    protected static ?string $model = Bok::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Kurikulum');
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationSortPeran::resolve('bok', 4);
    }

    protected static ?string $modelLabel = 'BoK';

    protected static ?string $pluralModelLabel = 'BoK';

    protected static ?string $recordTitleAttribute = 'nama';

    protected static ?string $slug = 'boks';

    public static function shouldRegisterNavigation(): bool
    {
        if (DelegasiMenu::sembunyikanDariSuperAdmin()) {
            return false;
        }

        return static::canAccess();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('academicUnit');

        if (auth()->user()?->hasRole('Super Admin')) {
            return $query;
        }

        $unitIds = static::scopedTimKurikulumUnitIds();
        $adaptasi = $unitIds->flatMap(fn (string $unitId) => CplBokAdaptasiScope::adaptedBokIdsAcrossUnit($unitId));

        if ($adaptasi->isEmpty()) {
            return static::scopeEloquentByTimKurikulumUnits($query);
        }

        // Dikelompokkan dalam satu where() supaya filter kurikulum_id yang
        // ditambahkan belakangan (lihat table()) benar-benar AND terhadap
        // keseluruhan kondisi ini — sebelumnya orWhereIn() top-level di sini
        // membuat AND lanjutan hanya mengikat ke klausa OR terakhir (bug
        // precedence SQL: AND mengikat lebih erat dari OR), sehingga
        // academic_unit_id IN (...) meloloskan BoK dari kurikulum manapun
        // pada unit yang sama.
        return $query->where(
            fn (Builder $scoped): Builder => $scoped
                ->whereIn('academic_unit_id', $unitIds)
                ->orWhereIn('id', $adaptasi),
        );
    }

    public static function form(Schema $schema): Schema
    {
        $unitIds = static::scopedTimKurikulumUnitIds();
        // "Asing" = record bukan milik unit manapun yang saya kelola sebagai
        // Tim Kurikulum — independen dari Kurikulum yang sedang terpilih di
        // sesi, supaya konsisten dengan getEloquentQuery()/BokPolicy::manage().
        $isAsing = fn (?Bok $record): bool => $record !== null && ! $unitIds->contains($record->academic_unit_id);

        // Unit MILIK SAYA yang benar-benar mengadaptasi BoK asing ini — di situlah
        // override kode-nya berlaku (satu BoK asing bisa diadaptasi lebih dari
        // satu unit milik saya sekaligus, masing-masing dengan alias sendiri).
        $overrideUnitId = fn (?Bok $record): ?string => $record
            ? $unitIds->first(fn (string $unitId): bool => CplBokAdaptasiScope::adaptedBokIdsAcrossUnit($unitId)->contains($record->id))
            : null;

        return $schema
            ->components([
                Section::make('Data BoK')
                    ->schema([
                        Select::make('academic_unit_id')
                            ->label('Unit akademik')
                            ->options(function (?Bok $record) use ($isAsing): array {
                                $options = static::timKurikulumUnitOptions();

                                if ($isAsing($record)) {
                                    $record->loadMissing('academicUnit');
                                    $options[$record->academic_unit_id] = $record->academicUnit?->nama_lengkap ?? '—';
                                }

                                return $options;
                            })
                            ->searchable()
                            ->required(fn (?Bok $record): bool => ! $isAsing($record))
                            ->live()
                            ->default($unitIds->count() === 1 ? $unitIds->first() : null)
                            ->disabled(fn (?Bok $record): bool => $isAsing($record) || $unitIds->count() === 1)
                            ->dehydrated(fn (?Bok $record): bool => ! $isAsing($record)),

                        TextInput::make('kode')
                            ->label('Kode')
                            ->required(fn (?Bok $record): bool => ! $isAsing($record))
                            ->maxLength(15)
                            ->disabled($isAsing)
                            ->dehydrated(fn (?Bok $record): bool => ! $isAsing($record))
                            ->rule(fn (Get $get, ?Bok $record): array => [
                                static::uniqueKodePerKurikulumRule(
                                    'bok',
                                    $record?->id,
                                    $record?->kurikulum_id ?? KurikulumTerpilih::currentId() ?? $get('kurikulum_id'),
                                ),
                            ]),

                        TextInput::make('kode_override')
                            ->label('Kode (alias di unit ini)')
                            ->helperText('BoK ini milik unit lain — hanya kode tampilannya yang bisa diseragamkan untuk unit Anda.')
                            ->visible($isAsing)
                            ->required($isAsing)
                            ->maxLength(15)
                            ->default(function (?Bok $record) use ($overrideUnitId): ?string {
                                if (! $record) {
                                    return null;
                                }

                                $unitId = $overrideUnitId($record);

                                if ($unitId === null) {
                                    return $record->kode;
                                }

                                return BokKodeOverride::query()
                                    ->where('academic_unit_id', $unitId)
                                    ->where('bok_id', $record->id)
                                    ->value('kode') ?? $record->kode;
                            })
                            ->rule(fn (?Bok $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record, $overrideUnitId): void {
                                $unitId = $overrideUnitId($record);

                                if ($unitId === null) {
                                    return;
                                }

                                if (Bok::query()->where('academic_unit_id', $unitId)->where('kode', $value)->exists()) {
                                    $fail('Kode sudah dipakai BoK lain pada unit ini.');

                                    return;
                                }

                                if (BokKodeOverride::query()
                                    ->where('academic_unit_id', $unitId)
                                    ->where('kode', $value)
                                    ->where('bok_id', '!=', $record?->id)
                                    ->exists()) {
                                    $fail('Kode sudah dipakai sebagai alias BoK lain pada unit ini.');
                                }
                            }),

                        TextInput::make('nama')
                            ->label('Nama')
                            ->required(fn (?Bok $record): bool => ! $isAsing($record))
                            ->disabled($isAsing)
                            ->dehydrated(fn (?Bok $record): bool => ! $isAsing($record))
                            ->maxLength(150),

                        RichEditor::make('deskripsi')
                            ->label('Deskripsi')
                            ->disabled($isAsing)
                            ->dehydrated(fn (?Bok $record): bool => ! $isAsing($record))
                            ->columnSpanFull(),

                        Select::make('cpl_ids')
                            ->label('CPL terpetakan')
                            ->helperText('Opsional; pilih lebih dari satu bila BoK ini mendukung beberapa CPL. Sama dengan kolom "kode CPL terpetakan" pada impor massal.')
                            ->multiple()
                            ->options(fn (): array => static::cplOptions())
                            ->searchable()
                            ->visible(fn (string $operation): bool => $operation === 'create')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * CPL pada kurikulum terpilih (kunci id, nilai "kode – deskripsi singkat").
     *
     * @return array<string, string>
     */
    public static function cplOptions(): array
    {
        $kurikulumId = KurikulumTerpilih::currentId();

        if (blank($kurikulumId)) {
            return [];
        }

        $kurikulum = Kurikulum::query()->find($kurikulumId);

        if ($kurikulum === null) {
            return [];
        }

        // Sama dengan daftar CPL prodi: termasuk CPL universitas/fakultas
        // yang tampil lewat adaptasi MK.
        $cpls = CplBokAdaptasiScope::scopeVisibleCpl(Cpl::query(), $kurikulumId)
            ->orderBy('urutan')
            ->orderBy('kode')
            ->get();
        $kode = CplBokAdaptasiScope::displayKodeMapCpl($cpls, (string) $kurikulum->academic_unit_id);

        return $cpls
            ->mapWithKeys(fn (Cpl $cpl): array => [
                (string) $cpl->id => $kode[$cpl->id].' – '.Str::limit(trim(strip_tags((string) $cpl->deskripsi)), 60),
            ])
            ->all();
    }

    public static function table(Table $table): Table
    {
        return static::applyKurikulumTerpilihCardTable(
            $table
                ->reorderable('urutan')
                ->authorizeReorder(fn (): bool => auth()->user()?->can('kelola_bok') ?? false)
                ->recordActions([
                    EditAction::make(),
                    DeleteAction::make()
                        ->visible(fn (Bok $record): bool => static::scopedTimKurikulumUnitIds()->contains($record->academic_unit_id))
                        ->disabled(fn (Bok $record): bool => ! $record->belumDiinteraksikan())
                        ->tooltip(fn (Bok $record): ?string => $record->belumDiinteraksikan()
                            ? null
                            : 'Tidak bisa dihapus: sudah terhubung ke data lain. Lepas keterkaitannya dulu.'),
                ]),
            [
                TextColumn::make('kode')
                    ->label('Kode')
                    ->searchable()
                    ->weight(FontWeight::Bold)
                    ->state(function (Bok $record): string {
                        $unitId = KurikulumTerpilih::current()?->academic_unit_id;

                        return $unitId === null
                            ? $record->kode
                            : CplBokAdaptasiScope::displayKodeMapBok(collect([$record]), $unitId)->first();
                    }),

                TextColumn::make('nama')
                    ->label('Nama')
                    ->searchable(),

                TextColumn::make('deskripsi')
                    ->label('Deskripsi')
                    ->formatStateUsing(fn (?string $state): string => filled($state)
                        ? Str::limit(trim(strip_tags($state)), 100)
                        : '—')
                    ->size('sm')
                    ->color('gray')
                    ->placeholder('—'),

                TextColumn::make('unit_asal')
                    ->label('')
                    ->state(function (Bok $record): string {
                        $unitId = KurikulumTerpilih::current()?->academic_unit_id;

                        if ($unitId === null || $record->academic_unit_id === $unitId) {
                            return '';
                        }

                        $record->loadMissing('academicUnit');

                        return 'Adaptasi dari '.($record->academicUnit->nama_lengkap ?? '—');
                    })
                    ->size('sm')
                    ->color('warning'),
            ],
            fn (Builder $query, Kurikulum $kurikulum): Builder => CplBokAdaptasiScope::applyDisplayOrderBok(
                CplBokAdaptasiScope::scopeVisibleBok($query, $kurikulum->id),
                $kurikulum,
            ),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoks::route('/'),
            'create' => CreateBok::route('/create'),
            'edit' => EditBok::route('/{record}/edit'),
        ];
    }
}
