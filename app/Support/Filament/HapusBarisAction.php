<?php

namespace App\Support\Filament;

use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Tombol hapus per baris untuk tabel Koordinator MK. Selalu tampil bagi yang
 * berhak mengubah baris itu; bila masih ada turunan yang menahan, tombol
 * nonaktif dan tooltipnya menyebut apa yang harus dilepas lebih dulu.
 */
class HapusBarisAction
{
    /**
     * @template TModel of Model
     *
     * @param  Closure(TModel): ?string  $penghalang  alasan penolakan, null bila boleh
     * @param  Closure(TModel): void  $hapus
     */
    public static function make(string $entitas, Closure $penghalang, Closure $hapus): Action
    {
        return Action::make('hapusBaris')
            ->label('Hapus')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (Model $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->disabled(fn (Model $record): bool => $penghalang($record) !== null)
            ->tooltip(fn (Model $record): ?string => $penghalang($record))
            ->requiresConfirmation()
            ->modalHeading("Hapus {$entitas} ini?")
            ->modalDescription('Dilepas dari semester yang sedang dipilih; baris baru terhapus bila tidak dipakai semester lain. Tidak bisa dibatalkan.')
            ->action(function (Model $record) use ($penghalang, $hapus): void {
                if (($alasan = $penghalang($record)) !== null) {
                    Notification::make()->title($alasan)->danger()->send();

                    return;
                }

                $hapus($record);

                Notification::make()->title('Dihapus.')->success()->send();
            });
    }
}
