<?php

namespace App\Support;

use App\Models\User;
use App\Modules\Auth\Support\ActiveRole;
use App\Modules\Simulasi\Support\AkunSimulasi;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akses ditolak (403) pada halaman biasa oleh user yang sedang login
 * dialihkan ke dasbor dengan notifikasi, bukan halaman galat. Kasus umum:
 * tab lama peran lain dibuka setelah berganti peran aktif. Permintaan
 * non-GET, ajax/JSON, dasbor sendiri (hindari loop), dan akun sandbox simulasi (punya layar 403
 * sendiri) tetap 403 biasa.
 */
final class AlihkanAksesDitolak
{
    public static function tanggapi(Request $request): ?Response
    {
        $user = $request->user();

        if (! $user instanceof User
            || ! $request->isMethod('GET')
            || $request->expectsJson()
            || $request->headers->has('X-Livewire')
            || $request->is('dashboard', 'dashboard/*')
            || str_ends_with((string) $user->email, '@'.AkunSimulasi::DOMAIN)) {
            return null;
        }

        $peran = ActiveRole::effectiveFor($user);

        Notification::make()
            ->title('Anda tidak berhak mengakses menu tersebut')
            ->body(($peran !== null ? "Peran aktif Anda saat ini: {$peran}. " : '')
                .'Anda dialihkan ke dasbor. Silakan ganti peran lewat menu pengguna untuk mengakses menu tersebut.')
            ->danger()
            ->duration(10000)
            ->send();

        return new RedirectResponse(url('/dashboard'));
    }
}
