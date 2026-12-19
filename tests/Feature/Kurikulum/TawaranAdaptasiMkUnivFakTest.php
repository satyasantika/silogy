<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Livewire\KurikulumTerpilihBanner;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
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
    $this->univ = AcademicUnit::query()->where('type', 'university')->firstOrFail();

    $this->kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kurikulum Prodi', 'tahun' => 2026, 'is_active' => true,
    ]);
    $this->kurikulumUniv = Kurikulum::query()->create([
        'academic_unit_id' => $this->univ->id, 'nama' => 'Kurikulum Univ', 'tahun' => 2026, 'is_active' => true,
    ]);
    $this->mkUniv = Mk::factory()->forAcademicUnit($this->univ)->create(['kurikulum_id' => $this->kurikulumUniv->id]);

    $this->actingAs(User::where('username', 'timkur')->firstOrFail());
    KurikulumTerpilih::set($this->kurikulum->id);
});

it('menawarkan penarikan MK univ/fak yang belum ditawarkan lalu menariknya', function () {
    Livewire::test(KurikulumTerpilihBanner::class)
        ->assertSee('1 MK universitas/fakultas tersedia')
        ->callAction('tarikMkUnivFak');

    expect(MkUnit::query()->where('kurikulum_id', $this->kurikulum->id)->where('mk_id', $this->mkUniv->id)->where('is_active', true)->exists())->toBeTrue();

    Livewire::test(KurikulumTerpilihBanner::class)->assertDontSee('MK universitas/fakultas tersedia');
});

it('tidak menawarkan bila jenjang bukan S1/D3/D4', function () {
    $this->prodi->update(['jenjang' => 'S2']);

    Livewire::test(KurikulumTerpilihBanner::class)->assertDontSee('MK universitas/fakultas tersedia');
});

it('tombol Nanti menyembunyikan tawaran', function () {
    Livewire::test(KurikulumTerpilihBanner::class)
        ->assertSee('MK universitas/fakultas tersedia')
        ->call('sembunyikanTawaranMk')
        ->assertDontSee('MK universitas/fakultas tersedia');
});
