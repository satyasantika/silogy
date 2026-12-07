<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Filament\Resources\MkUnitResource;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Policies\MkPolicy;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id,
        'nama' => 'Kurikulum Salinan',
        'tahun' => 2026,
        'is_active' => true,
    ]);

    $this->induk = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'Pendidikan Pancasila']);
    $this->salinan = Mk::factory()->forKurikulum($this->kurikulum)->salinanDari($this->induk)->create();
});

it('salinan menunjuk induknya dan adalahSalinan true', function () {
    expect($this->salinan->mkInduk->is($this->induk))->toBeTrue()
        ->and($this->salinan->adalahSalinan())->toBeTrue()
        ->and($this->salinan->nama)->toBe('Pendidikan Pancasila')
        ->and($this->induk->adalahSalinan())->toBeFalse()
        ->and($this->induk->salinans->pluck('id')->all())->toBe([$this->salinan->id]);
});

it('mk induk yang masih punya salinan tidak bisa dihapus', function () {
    expect(fn () => DB::table('mk')->where('id', $this->induk->id)->delete())
        ->toThrow(QueryException::class);
});

it('mk induk yang punya salinan tidak bisa dihapus lewat policy', function () {
    $adminFak = User::query()->where('username', 'adminfak')->firstOrFail();
    $indukBersih = Mk::factory()->forKurikulum($this->kurikulum)->create();

    expect(app(MkPolicy::class)->delete($adminFak, $indukBersih))->toBeTrue()
        ->and(app(MkPolicy::class)->delete($adminFak, $this->induk))->toBeFalse();
});

it('salinan tidak bisa dihapus lewat policy karena penawarannya ikut lenyap', function () {
    $adminFak = User::query()->where('username', 'adminfak')->firstOrFail();
    $superAdmin = User::query()->where('username', 'superadmin')->firstOrFail();

    expect(app(MkPolicy::class)->delete($adminFak, $this->salinan))->toBeFalse()
        ->and(app(MkPolicy::class)->delete($superAdmin, $this->salinan))->toBeFalse();
});

it('salinan tidak muncul sebagai pilihan adaptasi penawaran', function () {
    $opsi = MkUnitResource::adaptableMkOptions($this->prodi->id);

    expect($opsi)->toHaveKey($this->induk->id)
        ->and($opsi)->not->toHaveKey($this->salinan->id);
});
