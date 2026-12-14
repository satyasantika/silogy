<?php

namespace App\Modules\MK\Filament\Pages;

use App\Models\User;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\DashboardKoordinatorMkService;
use App\Modules\MK\Services\PemantauanMkService;
use App\Support\Filament\DelegasiMenu;
use App\Support\Filament\NavigationGroupPeran;
use App\Support\Filament\NavigationSortPeran;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;

/**
 * Pemantauan koordinator MK: kesiapan isian per semester, penarikan
 * mahasiswa dari Sintesys, dan dosen pengampu yang belum (lengkap) menilai.
 */
class PemantauanMk extends Page
{
    protected string $view = 'filament.modules.mk.pages.pemantauan-mk';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected static ?string $navigationLabel = 'Pemantauan MK';

    protected static ?string $title = 'Pemantauan Mata Kuliah';

    protected static ?string $slug = 'mata-kuliah/pemantauan';

    public ?string $mkId = null;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Mata Kuliah');
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationSortPeran::resolve('pemantauan-mk', 55);
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && ! DelegasiMenu::peranAktifDosenBukanAdmin($user)
            && $user->can('kelola_cpmk')
            && DashboardKoordinatorMkService::scopedKoordinatorMkIds($user)->isNotEmpty();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return ! DelegasiMenu::sembunyikanDariSuperAdmin() && static::canAccess();
    }

    public function mount(): void
    {
        $this->mkId = array_key_first($this->opsiMk());
    }

    /**
     * @return array<string, string>
     */
    public function opsiMk(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return Mk::query()
            ->whereIn('id', DashboardKoordinatorMkService::scopedKoordinatorMkIds($user))
            ->orderBy('nama')
            ->limit(300)
            ->pluck('nama', 'id')
            ->all();
    }

    public function mkTerpilih(): ?Mk
    {
        if (blank($this->mkId) || ! array_key_exists($this->mkId, $this->opsiMk())) {
            return null;
        }

        return Mk::query()->find($this->mkId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dataSemester(): array
    {
        $mk = $this->mkTerpilih();

        return $mk instanceof Mk ? app(PemantauanMkService::class)->untukMk($mk) : [];
    }

    /**
     * Kelas yang perlu ditindaklanjuti: nilai belum terisi sama sekali atau
     * baru sebagian, urut dari yang paling kosong.
     *
     * @param  list<array<string, mixed>>  $semesters
     * @return list<array<string, mixed>>
     */
    public function perluTindakLanjut(array $semesters): array
    {
        $baris = [];

        foreach ($semesters as $semester) {
            foreach ($semester['kelas'] as $kelas) {
                if (in_array($kelas['status'], ['belum', 'sebagian'], true)) {
                    $baris[] = $kelas + ['semester' => $semester['kode']];
                }
            }
        }

        usort($baris, fn (array $a, array $b): int => $a['persen'] <=> $b['persen']);

        return $baris;
    }

    public function ingatkan(string $kelasId): void
    {
        $mk = $this->mkTerpilih();
        $kelas = KelasMk::query()->with(['dosenPengampu', 'mkUnit', 'semester'])->find($kelasId);

        if (! $mk instanceof Mk || ! $kelas instanceof KelasMk || $kelas->mkUnit?->mk_id !== $mk->id) {
            return;
        }

        $dosen = $kelas->dosenPengampu;

        if (! $dosen instanceof User) {
            Notification::make()->title('Kelas ini belum punya dosen pengampu')->warning()->send();

            return;
        }

        $kunci = 'ingatkan-nilai:'.$kelas->id;

        if (Cache::has($kunci)) {
            Notification::make()->title('Dosen ini sudah diingatkan dalam 24 jam terakhir')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Nilai kelas '.$mk->nama.' ('.$kelas->kode_kelas.') belum lengkap')
            ->body('Koordinator MK meminta Anda melengkapi nilai kelas semester '.($kelas->semester->kode ?? '').'.')
            ->warning()
            ->sendToDatabase($dosen);

        Cache::put($kunci, true, now()->addDay());

        Notification::make()->title('Pengingat terkirim ke '.$dosen->full_name)->success()->send();
    }
}
