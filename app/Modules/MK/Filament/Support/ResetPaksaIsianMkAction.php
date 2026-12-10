<?php

namespace App\Modules\MK\Filament\Support;

use App\Models\User;
use App\Modules\Kalender\Support\SemesterTerpilih;
use App\Modules\MK\Filament\Resources\CpmkResource;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Modules\MK\Support\MkTerpilih;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Pintu darurat koordinator: menghapus SEMUA isian MK terpilih pada semester
 * terpilih — CPMK, Sub-CPMK, asesmen, pemetaan CPMK ↔ CPL, dan pemetaan
 * Sub-CPMK ↔ asesmen — termasuk nilai mahasiswa yang bergantung padanya.
 * Hanya berlaku untuk satu semester; semester lain tidak disentuh.
 *
 * Sengaja berupa ikon titik tiga di samping dropdown semester, bukan tombol
 * bertulisan di bilah aksi, supaya tidak mudah terklik.
 */
final class ResetPaksaIsianMkAction
{
    public static function make(): Action
    {
        return Action::make('menuResetPaksa')
            ->icon(Heroicon::OutlinedEllipsisVertical)
            ->iconButton()
            ->color('gray')
            ->tooltip('Reset paksa isian semester ini')
            ->visible(fn (): bool => self::boleh())
            ->modalHeading('Reset paksa isian mata kuliah?')
            ->modalIcon(Heroicon::OutlinedExclamationTriangle)
            ->modalDescription(function (): string {
                $mk = MkTerpilih::current();
                $semesterId = self::semesterId();

                if (! $mk instanceof Mk || $semesterId === null) {
                    return '';
                }

                $r = app(ResetIsianMkSemesterService::class)->ringkasan($mk, $semesterId);
                $semester = SemesterTerpilih::optionsSemua()[$semesterId] ?? $semesterId;

                return sprintf(
                    'Pada %s, mata kuliah %s akan dikosongkan sepenuhnya: %d CPMK, %d Sub-CPMK, %d asesmen, %d pemetaan Sub-CPMK ↔ asesmen, '
                    .'dan %d nilai mahasiswa yang bergantung padanya. Validasi nilai kelasnya digugurkan. '
                    .'Isian semester lain tidak berubah. Tindakan ini tidak dapat dibatalkan.',
                    $semester,
                    $mk->nama,
                    $r['cpmk'],
                    $r['subcpmk'],
                    $r['asesmen'],
                    $r['pemetaan'],
                    $r['nilai'],
                );
            })
            ->schema([
                TextInput::make('konfirmasi')
                    ->label('Ketik nama mata kuliah untuk melanjutkan')
                    ->helperText(fn (): string => (string) MkTerpilih::current()?->nama)
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (trim((string) $value) !== trim((string) MkTerpilih::current()?->nama)) {
                            $fail('Nama mata kuliah tidak sama.');
                        }
                    }),
            ])
            ->modalSubmitActionLabel('Ya, hapus semua isian semester ini')
            ->action(function (object $livewire): void {
                $mk = MkTerpilih::current();
                $semesterId = self::semesterId();

                if (! $mk instanceof Mk || $semesterId === null || ! self::boleh()) {
                    return;
                }

                $hasil = app(ResetIsianMkSemesterService::class)->paksa($mk, $semesterId);

                Notification::make()
                    ->title('Isian MK direset paksa')
                    ->body(sprintf(
                        '%d CPMK, %d Sub-CPMK, %d asesmen, %d pemetaan, dan %d nilai dikosongkan pada semester ini.',
                        $hasil['cpmk'],
                        $hasil['subcpmk'],
                        $hasil['asesmen'],
                        $hasil['pemetaan'],
                        $hasil['nilai'],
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

        return $user instanceof User
            && $mk instanceof Mk
            && self::semesterId() !== null
            && $user->can('kelola_cpmk')
            && CpmkResource::userCanManageMkAsKoordinator($user, $mk->id);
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
