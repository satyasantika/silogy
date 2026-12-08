<?php

namespace App\Modules\MK\Filament\Resources\MkUnitResource\Pages;

use App\Models\User;
use App\Modules\Kurikulum\Filament\Support\Concerns\HasKurikulumPipelineNav;
use App\Modules\MK\Exceptions\PenunjukanKoordinatorDitolak;
use App\Modules\MK\Filament\Concerns\HasAdaptasiMkMassal;
use App\Modules\MK\Filament\Concerns\HasImporUpdateMkUnitMassal;
use App\Modules\MK\Filament\Concerns\HasSalinMkUnitMassal;
use App\Modules\MK\Filament\Resources\MkUnitResource;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Policies\MkUnitPolicy;
use App\Modules\MK\Services\MkUnitResetService;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Auth;

class ListMkUnits extends ListRecords
{
    use HasAdaptasiMkMassal;
    use HasImporUpdateMkUnitMassal;
    use HasKurikulumPipelineNav;
    use HasSalinMkUnitMassal;

    protected static string $resource = MkUnitResource::class;

    public ?string $koordinatorTerbukaId = null;

    public function toggleKoordinator(string $mkUnitId): void
    {
        $this->koordinatorTerbukaId = $this->koordinatorTerbukaId === $mkUnitId ? null : $mkUnitId;
    }

    /**
     * Nilai: id dosen, atau "bawaan" untuk kembali ke koordinator MK induk.
     * Pilihan pertama pada MK induk membuat salinan, jadi dikonfirmasi dulu.
     */
    public function pilihKoordinator(string $mkUnitId, string $nilai): void
    {
        $mkUnit = $this->mkUnitKelolaan($mkUnitId);
        $layanan = app(PenunjukanKoordinatorMkService::class);

        if ($nilai === 'bawaan') {
            $this->jalankanPenunjukan(fn () => $layanan->pakaiBawaan($mkUnit), 'Penawaran kembali memakai koordinator bawaan.');

            return;
        }

        if (blank($nilai)) {
            return;
        }

        if ($layanan->akanMembuatSalinan($mkUnit)) {
            $this->mountAction('konfirmasiSalinan', ['mkUnitId' => $mkUnit->id, 'koordinatorId' => $nilai]);

            return;
        }

        $this->jalankanPenunjukan(fn () => $layanan->tunjukSendiri($mkUnit, $nilai), 'Koordinator MK ditetapkan.');
    }

    public function konfirmasiSalinanAction(): Action
    {
        return Action::make('konfirmasiSalinan')
            ->requiresConfirmation()
            ->modalHeading('Buat salinan MK untuk penawaran ini?')
            ->modalDescription('CPMK, Sub-CPMK, asesmen, pemetaan CPL-MK, dan capaian CPL penawaran ini akan kosong sampai disusun ulang oleh koordinator yang dipilih.')
            ->modalSubmitActionLabel('Ya, buat salinan')
            ->action(function (array $arguments): void {
                $mkUnit = $this->mkUnitKelolaan((string) ($arguments['mkUnitId'] ?? ''));

                $this->jalankanPenunjukan(
                    fn () => app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($mkUnit, (string) ($arguments['koordinatorId'] ?? '')),
                    'Koordinator MK ditetapkan pada salinan MK prodi.',
                );
            });
    }

    public function resetDataKelasAction(): Action
    {
        return Action::make('resetDataKelas')
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading('Reset data kelas penawaran ini?')
            ->modalDescription(function (array $arguments): string {
                $mkUnit = MkUnit::query()->find($arguments['mkUnitId'] ?? null);

                if (! $mkUnit instanceof MkUnit) {
                    return 'Menghapus kelas, peserta, dan nilai penawaran ini. Tidak bisa dibatalkan.';
                }

                $r = app(MkUnitResetService::class)->ringkasan($mkUnit);

                return "Menghapus {$r['kelas']} kelas, {$r['mahasiswa']} mahasiswa, dan {$r['nilai']} nilai penawaran ini. Tidak bisa dibatalkan.";
            })
            ->action(function (array $arguments): void {
                $mkUnit = $this->mkUnitKelolaan((string) ($arguments['mkUnitId'] ?? ''));

                app(MkUnitResetService::class)->reset($mkUnit);

                Notification::make()->title('Data kelas penawaran direset.')->success()->send();
            });
    }

    protected function mkUnitKelolaan(string $mkUnitId): MkUnit
    {
        $mkUnit = MkUnit::query()->with('mk')->findOrFail($mkUnitId);
        $user = Auth::user();

        abort_unless($user instanceof User && app(MkUnitPolicy::class)->manage($user, $mkUnit), 403);

        return $mkUnit;
    }

    /**
     * @param  callable(): mixed  $tindakan
     */
    protected function jalankanPenunjukan(callable $tindakan, string $pesanSukses): void
    {
        try {
            $tindakan();
        } catch (PenunjukanKoordinatorDitolak $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($pesanSukses)->success()->send();
    }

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
            ])
                ->label('Alat penawaran MK')
                ->icon(Heroicon::OutlinedWrenchScrewdriver)
                ->color('gray')
                ->button()
                ->visible(fn (): bool => MkUnitResource::canCreate()),
        ];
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
