<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Resources\MkResource\Pages\EditMk;
use App\Modules\MK\Filament\Resources\MkResource\Pages\ListMks;
use App\Modules\MK\Models\Mk;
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
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Salinan MK', 'tahun' => 2026, 'is_active' => true,
    ]);
    KurikulumTerpilih::set($this->kurikulum->id);

    $this->induk = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'Pendidikan Pancasila']);
    $this->salinan = Mk::factory()->forKurikulum($this->kurikulum)->salinanDari($this->induk)->create();
    $this->actingAs(User::query()->where('username', 'timkur')->firstOrFail());
});

it('kolom koordinator inline tidak bisa diubah untuk salinan tetapi bisa untuk mk biasa', function () {
    Livewire::test(ListMks::class)
        ->assertTableColumnExists('koordinator_mk_id', fn ($kolom): bool => $kolom->isDisabled(), $this->salinan)
        ->assertTableColumnExists('koordinator_mk_id', fn ($kolom): bool => ! $kolom->isDisabled(), $this->induk);
});

it('daftar menampilkan keterangan disalin dari induknya', function () {
    Livewire::test(ListMks::class)
        ->assertTableColumnStateSet('mkInduk.nama', 'Pendidikan Pancasila', $this->salinan)
        ->assertTableColumnStateSet('mkInduk.nama', null, $this->induk);
});

it('form edit mengunci koordinator salinan dan membiarkan mk biasa', function () {
    Livewire::test(EditMk::class, ['record' => $this->salinan->getRouteKey()])
        ->assertFormFieldIsDisabled('koordinator_mk_id');

    Livewire::test(EditMk::class, ['record' => $this->induk->getRouteKey()])
        ->assertFormFieldIsEnabled('koordinator_mk_id');
});
