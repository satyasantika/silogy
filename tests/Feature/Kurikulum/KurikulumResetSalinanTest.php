<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Services\KurikulumResetService;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SemesterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(SemesterSeeder::class);

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    $this->kurFak = Kurikulum::query()->create([
        'academic_unit_id' => $this->fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true,
    ]);
    $this->kurProdi = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi', 'tahun' => 2026, 'is_active' => true,
    ]);
    $this->actingAs(User::query()->where('username', 'timkur')->firstOrFail());

    $this->induk = Mk::factory()->forKurikulum($this->kurFak)->create(['nama' => 'Pendidikan Pancasila']);
    $this->penawaran = MkUnit::factory()->forMk($this->induk)->forKurikulum($this->kurProdi)->create();
    $this->salinan = app(PenunjukanKoordinatorMkService::class)
        ->tunjukSendiri($this->penawaran, User::query()->where('username', 'dosen')->firstOrFail()->id);
});

it('reset kurikulum asal tidak gagal walau MK-nya sudah disalin prodi', function () {
    app(KurikulumResetService::class)->reset($this->kurFak);

    expect(Mk::query()->whereKey($this->induk->id)->exists())->toBeFalse()
        ->and(Mk::query()->whereKey($this->salinan->id)->exists())->toBeFalse()
        ->and(MkUnit::query()->whereKey($this->penawaran->id)->exists())->toBeFalse()
        ->and($this->kurFak->fresh())->not->toBeNull();
});

it('reset kurikulum prodi tetap mempertahankan penawaran salinan', function () {
    app(KurikulumResetService::class)->reset($this->kurProdi);

    expect(Mk::query()->whereKey($this->salinan->id)->exists())->toBeTrue()
        ->and(MkUnit::query()->whereKey($this->penawaran->id)->exists())->toBeTrue();
});
