<?php

namespace App\Modules\MK\Filament\Resources\MkUnitResource\Pages;

use App\Modules\Kurikulum\Filament\Support\Concerns\HasKurikulumPipelineNav;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Concerns\HasAdaptasiMkMassal;
use App\Modules\MK\Filament\Concerns\HasImporUpdateMkUnitMassal;
use App\Modules\MK\Filament\Concerns\HasSalinMkUnitMassal;
use App\Modules\MK\Filament\Resources\MkUnitResource;
use App\Modules\MK\Models\MkUnit;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;

class ListMkUnits extends ListRecords
{
    use HasAdaptasiMkMassal;
    use HasImporUpdateMkUnitMassal;
    use HasKurikulumPipelineNav;
    use HasSalinMkUnitMassal;

    protected static string $resource = MkUnitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->makeAdaptasiMkMassalAction()
                ->visible(fn (): bool => MkUnitResource::canCreate()),
            // Alat lanjutan (salin ke Excel & update kode/semester) dikumpulkan
            // di satu trigger dropdown supaya header tidak penuh tombol.
            ActionGroup::make([
                $this->makeSalinMkUnitAction(),
                $this->makeUpdateMkUnitMassalAction(),
                $this->makeHapusSemuaPenawaranAction(),
            ])
                ->label('Alat penawaran MK')
                ->icon(Heroicon::OutlinedWrenchScrewdriver)
                ->color('gray')
                ->button()
                ->visible(fn (): bool => MkUnitResource::canCreate()),
        ];
    }

    /**
     * Penawaran pada kurikulum yang dikerjakan, dibatasi cakupan pengguna.
     *
     * @return Builder<MkUnit>
     */
    protected function penawaranKurikulumTerpilih(): Builder
    {
        return MkUnit::query()->whereIn('id', MkUnitResource::getEloquentQuery()->select('mk_units.id'))->where('kurikulum_id', KurikulumTerpilih::currentId());
    }

    /**
     * Membersihkan penawaran yang salah tarik (mis. Adaptasi MK dari kurikulum
     * yang keliru) tanpa menghapus satu per satu. Penawaran yang sudah punya
     * kelas/nilai dilewati kecuali pelakunya berhak (lihat MkUnitPolicy::delete).
     */
    protected function makeHapusSemuaPenawaranAction(): Action
    {
        return Action::make('hapusSemuaPenawaran')
            ->label('Hapus semua penawaran')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Hapus semua penawaran MK pada kurikulum ini?')
            ->modalDescription(fn (): string => sprintf(
                '%d penawaran MK pada kurikulum yang sedang dikerjakan akan dihapus. Data MK-nya tidak ikut terhapus. '
                .'Penawaran yang sudah punya kelas/nilai dilewati. Tindakan ini tidak dapat dibatalkan.',
                $this->penawaranKurikulumTerpilih()->count(),
            ))
            ->modalSubmitActionLabel('Ya, hapus semua')
            ->visible(fn (): bool => MkUnitResource::canCreate() && filled(KurikulumTerpilih::currentId()))
            ->action(function (): void {
                $dihapus = 0;
                $dilewati = 0;

                foreach ($this->penawaranKurikulumTerpilih()->get() as $penawaran) {
                    if (! (auth()->user()?->can('delete', $penawaran) ?? false)) {
                        $dilewati++;

                        continue;
                    }

                    $penawaran->delete();
                    $dihapus++;
                }

                Notification::make()
                    ->title("{$dihapus} penawaran MK dihapus")
                    ->body($dilewati > 0 ? "{$dilewati} dilewati karena sudah punya kelas/nilai." : null)
                    ->color($dilewati > 0 ? 'warning' : 'success')
                    ->send();
            });
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                ...$this->kurikulumPipelineNavComponents(),
            ]);
    }

    protected function kurikulumPipelineStepKey(): string
    {
        return 'mk_unit';
    }
}
