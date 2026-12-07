<?php

namespace App\Modules\MK\Filament\Resources;

use App\Models\User;
use App\Modules\Kurikulum\Filament\Support\Concerns\HasKurikulumTerpilihFilter;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Exceptions\PenunjukanKoordinatorDitolak;
use App\Modules\MK\Filament\Resources\SetKoordinatorMkResource\Pages\ListSetKoordinatorMks;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Policies\MkUnitPolicy;
use App\Modules\MK\Services\MkUnitResetService;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use App\Support\Filament\DelegasiMenu;
use App\Support\Filament\NavigationGroupPeran;
use App\Support\Filament\NavigationSortPeran;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Menu "Set Koordinator MK": Tim Kurikulum prodi menunjuk koordinator per
 * penawaran. Memakai MkUnitPolicy karena modelnya sama (MkUnit).
 */
class SetKoordinatorMkResource extends Resource
{
    use HasKurikulumTerpilihFilter;

    protected static ?string $model = MkUnit::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Kurikulum');
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationSortPeran::resolve('set-koordinator-mk', 7);
    }

    protected static ?string $navigationLabel = 'Set Koordinator MK';

    protected static ?string $modelLabel = 'koordinator MK';

    protected static ?string $pluralModelLabel = 'koordinator MK';

    protected static ?string $slug = 'set-koordinator-mk';

    protected static function kurikulumBannerCatatan(): ?string
    {
        return 'Hanya penawaran MK pada kurikulum prodi ini yang tampil. Menunjuk koordinator sendiri pada MK fakultas atau universitas membuat salinan MK dengan CPMK dan asesmen kosong.';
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
        return MkUnitResource::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return MkUnitResource::getEloquentQuery()->with(['mk.koordinatorMk', 'mk.mkInduk', 'academicUnit']);
    }

    public static function table(Table $table): Table
    {
        return static::applyKurikulumTerpilihTable(
            $table
                ->columns([
                    TextColumn::make('mk.nama')->label('Mata kuliah')->searchable(),
                    TextColumn::make('kode')->label('Kode')->sortable(),
                    TextColumn::make('mk.koordinatorMk.full_name')->label('Koordinator MK')->placeholder('Belum ditunjuk'),
                    TextColumn::make('status_koordinator')
                        ->label('Status')
                        ->badge()
                        ->state(fn (MkUnit $record): string => $record->mk?->adalahSalinan()
                            ? 'Disalin dari '.$record->mk->mkInduk?->nama
                            : 'Bawaan')
                        ->color(fn (string $state): string => $state === 'Bawaan' ? 'gray' : 'info'),
                ])
                ->recordActions([
                    static::makeTunjukSendiriAction(),
                    static::makePakaiBawaanAction(),
                    static::makeResetDataKelasAction(),
                ]),
            fn (Builder $query, Kurikulum $kurikulum): Builder => $query->where('kurikulum_id', $kurikulum->id),
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSetKoordinatorMks::route('/'),
        ];
    }

    protected static function peringatanKosong(MkUnit $mkUnit): string
    {
        if (! app(PenunjukanKoordinatorMkService::class)->akanMembuatSalinan($mkUnit)) {
            return 'Hanya mengganti koordinator; CPMK, Sub-CPMK, dan asesmen tidak berubah.';
        }

        $ringkasan = app(MkUnitResetService::class)->ringkasan($mkUnit);
        $teks = 'Dibuat salinan MK milik prodi. CPMK, Sub-CPMK, asesmen, pemetaan CPL-MK, dan capaian CPL penawaran ini kosong sampai disusun ulang; agregat CPL prodi dihitung ulang.';

        if ($ringkasan['kelas'] > 0) {
            $teks .= " Penawaran ini punya {$ringkasan['kelas']} kelas, {$ringkasan['mahasiswa']} mahasiswa, dan {$ringkasan['nilai']} nilai: gunakan \"Reset data kelas\" lebih dulu.";
        }

        return $teks;
    }

    protected static function bolehMengelola(MkUnit $mkUnit): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(MkUnitPolicy::class)->manage($user, $mkUnit);
    }

    protected static function makeTunjukSendiriAction(): Action
    {
        return Action::make('tunjukSendiri')
            ->label('Tunjuk koordinator sendiri')
            ->icon(Heroicon::OutlinedUserPlus)
            ->visible(fn (MkUnit $record): bool => static::bolehMengelola($record))
            ->modalDescription(fn (MkUnit $record): string => static::peringatanKosong($record))
            ->schema([
                Select::make('koordinator_mk_id')
                    ->label('Koordinator MK')
                    ->options(fn (): array => MkResource::koordinatorMkOptions())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (MkUnit $record, array $data): void {
                static::jalankan($record, fn () => app(PenunjukanKoordinatorMkService::class)
                    ->tunjukSendiri($record, (string) $data['koordinator_mk_id']), 'Koordinator MK ditetapkan.');
            });
    }

    protected static function makePakaiBawaanAction(): Action
    {
        return Action::make('pakaiBawaan')
            ->label('Pakai koordinator bawaan')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (MkUnit $record): bool => static::bolehMengelola($record) && (bool) $record->mk?->adalahSalinan())
            ->modalDescription('Salinan MK milik prodi dihapus beserta CPMK, Sub-CPMK, dan asesmennya. Penawaran kembali memakai MK induk dan koordinator bawaannya.')
            ->action(function (MkUnit $record): void {
                static::jalankan($record, fn () => app(PenunjukanKoordinatorMkService::class)
                    ->pakaiBawaan($record), 'Penawaran kembali memakai koordinator bawaan.');
            });
    }

    protected static function makeResetDataKelasAction(): Action
    {
        return Action::make('resetDataKelas')
            ->label('Reset data kelas')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (MkUnit $record): bool => static::bolehMengelola($record)
                && app(MkUnitResetService::class)->adaData($record))
            ->modalDescription(function (MkUnit $record): string {
                $r = app(MkUnitResetService::class)->ringkasan($record);

                return "Menghapus {$r['kelas']} kelas, {$r['mahasiswa']} mahasiswa, dan {$r['nilai']} nilai penawaran ini. Tindakan ini tidak bisa dibatalkan.";
            })
            ->action(function (MkUnit $record): void {
                app(MkUnitResetService::class)->reset($record);

                Notification::make()->title('Data kelas penawaran direset.')->success()->send();
            });
    }

    /**
     * @param  callable(): mixed  $tindakan
     */
    protected static function jalankan(MkUnit $mkUnit, callable $tindakan, string $pesanSukses): void
    {
        if (! static::bolehMengelola($mkUnit)) {
            abort(403);
        }

        try {
            $tindakan();
        } catch (PenunjukanKoordinatorDitolak $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($pesanSukses)->success()->send();
    }
}
