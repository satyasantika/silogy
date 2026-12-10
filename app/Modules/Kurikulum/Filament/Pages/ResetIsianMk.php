<?php

namespace App\Modules\Kurikulum\Filament\Pages;

use App\Modules\Kalender\Support\SemesterTerpilih;
use App\Modules\Kurikulum\Filament\Pages\Concerns\InteraksiMatrixPage;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Support\Filament\NavigationGroupPeran;
use App\Support\Filament\NavigationSortPeran;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reset isian mata kuliah (CPMK, Sub-CPMK, asesmen) pada satu semester,
 * untuk Tim Kurikulum. Cakupan: MK milik unit kurikulum terpilih serta
 * salinan MK yang ditawarkan di kurikulum itu (isiannya memang disusun
 * prodi). MK induk fakultas/universitas tidak muncul di sini.
 */
class ResetIsianMk extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;
    use InteraksiMatrixPage;

    protected string $view = 'filament.modules.kurikulum.pages.reset-isian-mk';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Mata Kuliah');
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationSortPeran::resolve('reset-isian-mk', 55);
    }

    protected static ?string $navigationLabel = 'Reset Isian MK';

    protected static ?string $title = 'Reset isian MK per semester';

    protected static ?string $slug = 'mata-kuliah/reset-isian';

    public function getSubheading(): ?string
    {
        return 'Mengosongkan CPMK, Sub-CPMK, dan asesmen mata kuliah pada satu semester agar koordinator bisa menyusun ulang. '
            .'CPL, pemetaan CPL-MK, dan isian semester lain tidak berubah.';
    }

    public function semesterId(): ?string
    {
        $dipilih = $this->tableFilters['semester']['value'] ?? null;

        return filled($dipilih) ? (string) $dipilih : SemesterTerpilih::defaultId();
    }

    /**
     * @return Builder<Mk>
     */
    protected function mkQuery(): Builder
    {
        $kurikulum = $this->getKurikulum();

        if ($kurikulum === null) {
            return Mk::query()->whereRaw('1 = 0');
        }

        return Mk::query()
            ->with(['koordinatorMk'])
            ->where(fn (Builder $cakupan): Builder => $cakupan
                ->where(fn (Builder $milik): Builder => $milik
                    ->where('kurikulum_id', $kurikulum->id)
                    ->whereNull('mk_induk_id'))
                ->orWhere(fn (Builder $salinan): Builder => $salinan
                    ->whereNotNull('mk_induk_id')
                    ->whereHas('mkUnits', fn (Builder $penawaran): Builder => $penawaran
                        ->where('kurikulum_id', $kurikulum->id))));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->mkQuery())
            ->defaultSort('nama')
            ->columns([
                TextColumn::make('nama')
                    ->label('Mata kuliah')
                    ->searchable()
                    ->description(fn (Mk $record): ?string => $record->adalahSalinan() ? 'Salinan prodi dari MK unit lain' : null),
                TextColumn::make('koordinatorMk.full_name')
                    ->label('Koordinator')
                    ->placeholder('—'),
                TextColumn::make('cpmk_jumlah')
                    ->label('CPMK')
                    ->state(fn (Mk $record): int => $this->ringkasan($record)['cpmk'])
                    ->alignCenter(),
                TextColumn::make('subcpmk_jumlah')
                    ->label('Sub-CPMK')
                    ->state(fn (Mk $record): int => $this->ringkasan($record)['subcpmk'])
                    ->alignCenter(),
                TextColumn::make('asesmen_jumlah')
                    ->label('Asesmen')
                    ->state(fn (Mk $record): int => $this->ringkasan($record)['asesmen'])
                    ->alignCenter(),
                TextColumn::make('nilai_jumlah')
                    ->label('Nilai mhs')
                    ->state(fn (Mk $record): int => $this->ringkasan($record)['nilai'])
                    ->alignCenter()
                    ->color(fn (Mk $record): ?string => $this->ringkasan($record)['nilai'] > 0 ? 'danger' : null),
            ])
            ->filters([
                SelectFilter::make('semester')
                    ->label('Semester')
                    ->options(fn (): array => SemesterTerpilih::optionsSemua())
                    ->default(fn (): ?string => SemesterTerpilih::defaultId())
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->recordActions([
                $this->resetAction(),
            ])
            ->toolbarActions([
                BulkAction::make('resetTerpilih')
                    ->label('Reset terpilih')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Reset isian MK terpilih?')
                    ->modalDescription('MK yang tidak bisa direset (sudah ada nilai mahasiswa atau memang kosong) dilewati, dan alasannya dilaporkan.')
                    ->modalSubmitActionLabel('Ya, reset')
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $this->jalankanReset($records)),
            ]);
    }

    protected function resetAction(): Action
    {
        return Action::make('resetIsian')
            ->label('Reset')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('danger')
            ->disabled(fn (Mk $record): bool => $this->penghalang($record) !== null)
            ->tooltip(fn (Mk $record): ?string => $this->penghalang($record))
            ->requiresConfirmation()
            ->modalHeading(fn (Mk $record): string => 'Reset isian '.$record->nama.'?')
            ->modalDescription(function (Mk $record): string {
                $r = $this->ringkasan($record);

                return sprintf(
                    'Pada semester terpilih akan dikosongkan: %d CPMK, %d Sub-CPMK, %d asesmen, dan %d pemetaan Sub-CPMK ↔ asesmen. '
                    .'CPL, pemetaan CPL-MK, dan isian semester lain tidak berubah. Tindakan ini tidak dapat dibatalkan.',
                    $r['cpmk'],
                    $r['subcpmk'],
                    $r['asesmen'],
                    $r['pemetaan'],
                );
            })
            ->modalSubmitActionLabel('Ya, reset isian')
            ->action(fn (Mk $record) => $this->jalankanReset(new Collection([$record])));
    }

    /**
     * @param  Collection<int, Mk>  $records
     */
    protected function jalankanReset(Collection $records): void
    {
        $semesterId = $this->semesterId();

        if ($semesterId === null || ! static::canAccess()) {
            return;
        }

        $dalamCakupan = $this->mkQuery()->whereKey($records->modelKeys())->pluck('id')->all();
        $layanan = app(ResetIsianMkSemesterService::class);
        $berhasil = [];
        $dilewati = [];

        foreach ($records as $mk) {
            if (! in_array($mk->id, $dalamCakupan, true)) {
                $dilewati[] = $mk->nama.': di luar cakupan kurikulum ini.';

                continue;
            }

            $alasan = $layanan->penghalang($mk, $semesterId);

            if ($alasan !== null) {
                $dilewati[] = $mk->nama.': '.$alasan;

                continue;
            }

            $layanan->reset($mk, $semesterId);
            $berhasil[] = $mk->nama;
        }

        $this->cacheRingkasan = [];

        if ($berhasil !== []) {
            Notification::make()
                ->title(count($berhasil).' MK direset')
                ->body(implode(', ', $berhasil))
                ->success()
                ->send();
        }

        if ($dilewati !== []) {
            Notification::make()
                ->title(count($dilewati).' MK dilewati')
                ->body(implode("\n", $dilewati))
                ->warning()
                ->persistent()
                ->send();
        }
    }

    /**
     * @var array<string, array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}>
     */
    protected array $cacheRingkasan = [];

    /**
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}
     */
    protected function ringkasan(Mk $mk): array
    {
        $semesterId = $this->semesterId();

        if ($semesterId === null) {
            return ['cpmk' => 0, 'subcpmk' => 0, 'asesmen' => 0, 'pemetaan' => 0, 'nilai' => 0];
        }

        return $this->cacheRingkasan[$mk->id.'|'.$semesterId]
            ??= app(ResetIsianMkSemesterService::class)->ringkasan($mk, $semesterId);
    }

    protected function penghalang(Mk $mk): ?string
    {
        $semesterId = $this->semesterId();

        return $semesterId === null
            ? 'Pilih semester lebih dulu.'
            : app(ResetIsianMkSemesterService::class)->penghalang($mk, $semesterId);
    }
}
