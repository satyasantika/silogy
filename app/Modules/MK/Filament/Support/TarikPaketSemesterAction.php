<?php

namespace App\Modules\MK\Filament\Support;

use App\Models\User;
use App\Modules\Kalender\Support\SemesterTerpilih;
use App\Modules\MK\Filament\Resources\CpmkResource;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\PakaiUlangPaketSemesterService;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Modules\MK\Support\MkTerpilih;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Tarik SEPAKET isian MK (CPMK, Sub-CPMK, asesmen, pemetaan) dari satu
 * semester ke semester terpilih. Hanya tampil bila semester terpilih masih
 * kosong dan ada semester lain yang punya isian.
 */
final class TarikPaketSemesterAction
{
    public static function make(): Action
    {
        return Action::make('tarikPaketSemester')
            ->label('Tarik paket dari semester lain')
            ->icon(Heroicon::OutlinedArrowDownOnSquareStack)
            ->color('primary')
            ->visible(fn (): bool => self::boleh())
            ->modalHeading('Tarik paket CPMK → asesmen dari semester lain')
            ->modalDescription('CPMK, Sub-CPMK, asesmen beserta bobot, dan pemetaan Sub-CPMK ↔ asesmen dibawa sekaligus ke semester terpilih. Dosen pengampu tinggal mengisi nilai. Nilai mahasiswa tidak ikut.')
            ->modalSubmitActionLabel('Tarik paket')
            ->schema([
                Select::make('sumber_semester_id')
                    ->label('Ambil dari semester')
                    ->options(fn (): array => self::opsiSumber())
                    ->required()
                    ->live(),
                Placeholder::make('ringkasan')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => self::ringkasanHtml((string) $get('sumber_semester_id'))),
            ])
            ->action(function (object $livewire, array $data): void {
                $mk = MkTerpilih::current();
                $target = self::semesterId();

                if (! $mk instanceof Mk || $target === null || ! self::boleh()) {
                    return;
                }

                try {
                    $hasil = app(PakaiUlangPaketSemesterService::class)
                        ->jalankan($mk, (string) $data['sumber_semester_id'], $target);
                } catch (DomainException $e) {
                    Notification::make()->title('Paket tidak dapat ditarik')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title('Paket isian MK ditarik')
                    ->body(sprintf(
                        '%d CPMK, %d Sub-CPMK, %d asesmen, dan %d pemetaan dibawa ke semester ini.',
                        $hasil['cpmk'],
                        $hasil['subcpmk'],
                        $hasil['asesmen'],
                        $hasil['pemetaan'],
                    ))
                    ->success()
                    ->send();

                if (method_exists($livewire, 'resetTable')) {
                    $livewire->resetTable();
                }
            });
    }

    public static function boleh(): bool
    {
        $user = Auth::user();
        $mk = MkTerpilih::current();
        $target = self::semesterId();

        return $user instanceof User
            && $mk instanceof Mk
            && $target !== null
            && $user->can('kelola_cpmk')
            && CpmkResource::userCanManageMkAsKoordinator($user, $mk->id)
            && self::opsiSumber() !== []
            && app(ResetIsianMkSemesterService::class)->kosong($mk, $target);
    }

    /**
     * @return array<string, string>
     */
    private static function opsiSumber(): array
    {
        $mk = MkTerpilih::current();
        $target = self::semesterId();

        if (! $mk instanceof Mk || $target === null) {
            return [];
        }

        $semua = SemesterTerpilih::optionsSemua();
        $opsi = [];

        foreach (app(PakaiUlangPaketSemesterService::class)->semesterSumber($mk, $target) as $id) {
            $opsi[$id] = $semua[$id] ?? $id;
        }

        return $opsi;
    }

    private static function ringkasanHtml(string $sumberId): HtmlString
    {
        $mk = MkTerpilih::current();
        $target = self::semesterId();

        if (! $mk instanceof Mk || $target === null || $sumberId === '') {
            return new HtmlString('');
        }

        $service = app(PakaiUlangPaketSemesterService::class);
        $alasan = $service->penghalang($mk, $sumberId, $target);

        if ($alasan !== null) {
            return new HtmlString('<p class="text-sm" style="color:#dc2626">'.e($alasan).'</p>');
        }

        $r = $service->ringkasanSumber($mk, $sumberId);

        return new HtmlString(sprintf(
            '<p class="text-sm">Akan dibawa: <strong>%d CPMK</strong>, <strong>%d Sub-CPMK</strong>, <strong>%d asesmen</strong>, dan <strong>%d pemetaan</strong> Sub-CPMK ↔ asesmen.</p>',
            $r['cpmk'],
            $r['subcpmk'],
            $r['asesmen'],
            $r['pemetaan'],
        ));
    }

    private static function semesterId(): ?string
    {
        $mkId = MkTerpilih::currentId();

        if (blank($mkId)) {
            return null;
        }

        $semesterId = SemesterTerpilih::currentId($mkId) ?? SemesterTerpilih::defaultId();

        return filled($semesterId) ? (string) $semesterId : null;
    }
}
