<?php

use App\Models\User;
use App\Modules\BoK\Models\Bok;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Filament\Resources\KurikulumResource\Pages\ListKurikulums;
use App\Modules\Kurikulum\Models\Kurikulum;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id,
        'nama' => 'Kurikulum Hapus Uji',
        'tahun' => 2026,
        'is_active' => true,
    ]);
    $this->actingAs(User::query()->where('username', 'timkur')->firstOrFail());
});

it('daftar kurikulum menghapus kurikulum kosong lewat tombol hapus di kartu', function () {
    Livewire::test(ListKurikulums::class)
        ->assertTableActionVisible('delete', $this->kurikulum)
        ->assertTableActionEnabled('delete', $this->kurikulum)
        ->callTableAction('delete', $this->kurikulum);

    expect(Kurikulum::query()->whereKey($this->kurikulum->id)->exists())->toBeFalse();
});

it('tombol hapus kurikulum nonaktif bila kurikulum sudah berisi data', function () {
    Bok::factory()->forKurikulum($this->kurikulum)->create();

    Livewire::test(ListKurikulums::class)
        ->assertTableActionVisible('delete', $this->kurikulum)
        ->assertTableActionDisabled('delete', $this->kurikulum);

    expect(Kurikulum::query()->whereKey($this->kurikulum->id)->exists())->toBeTrue();
});
