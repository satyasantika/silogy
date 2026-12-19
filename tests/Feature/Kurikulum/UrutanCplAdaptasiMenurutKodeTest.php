<?php

use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Models\CplKodeOverride;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\CplBokAdaptasiScope;
use Database\Seeders\AcademicUnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->univ = AcademicUnit::query()->where('type', 'university')->firstOrFail();
});

function kodeCplTampil($kurikulum): array
{
    return CplBokAdaptasiScope::applyDisplayOrderCpl(
        CplBokAdaptasiScope::scopeVisibleCpl(Cpl::query(), $kurikulum->id),
        $kurikulum,
    )->pluck('kode')->all();
}

it('CPL adaptasi univ/fak tampil menaik menurut kode bersama CPL prodi', function () {
    $adaptasi = siapkanAdaptasiCplBokUniv($this);
    $kurikulum = Kurikulum::query()->where('academic_unit_id', $this->prodi->id)->firstOrFail();

    $adaptasi['cpl']->update(['kode' => 'CPL-01']);
    Cpl::factory()->forAcademicUnit($this->prodi)->create(['kurikulum_id' => $kurikulum->id, 'kode' => 'CPL-06', 'urutan' => 1]);
    Cpl::factory()->forAcademicUnit($this->prodi)->create(['kurikulum_id' => $kurikulum->id, 'kode' => 'CPL-05', 'urutan' => 2]);

    expect(kodeCplTampil($kurikulum))->toBe(['CPL-01', 'CPL-05', 'CPL-06']);
});

it('urutan manual untuk baris adaptasi tetap dihormati', function () {
    $adaptasi = siapkanAdaptasiCplBokUniv($this);
    $kurikulum = Kurikulum::query()->where('academic_unit_id', $this->prodi->id)->firstOrFail();

    $adaptasi['cpl']->update(['kode' => 'CPL-01']);
    Cpl::factory()->forAcademicUnit($this->prodi)->create(['kurikulum_id' => $kurikulum->id, 'kode' => 'CPL-05', 'urutan' => 1]);

    CplKodeOverride::query()->create([
        'academic_unit_id' => $kurikulum->academic_unit_id,
        'cpl_id' => $adaptasi['cpl']->id,
        'kode' => 'CPL-01',
        'urutan' => 2,
    ]);

    expect(kodeCplTampil($kurikulum))->toBe(['CPL-05', 'CPL-01']);
});
