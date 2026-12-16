<?php

use App\Modules\BoK\Models\Bok;
use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Models\CplBok;
use App\Modules\CPL\Models\CplMk;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkCpmk;
use App\Modules\MK\Models\Subcpmk;
use Database\Seeders\AcademicUnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('migrasi menyeragamkan kode CPMK dan Sub-CPMK, dan membiarkan kode berpola lain', function () {
    $this->seed(AcademicUnitSeeder::class);
    $prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $mk = Mk::factory()->create(['academic_unit_id' => $prodi->id]);
    $cpl = Cpl::factory()->forAcademicUnit($prodi)->create();
    $bok = Bok::factory()->forAcademicUnit($prodi)->create();
    $cplBok = CplBok::query()->create(['cpl_id' => $cpl->id, 'bok_id' => $bok->id]);
    $cplMk = CplMk::query()->create(['cpl_bok_id' => $cplBok->id, 'mk_id' => $mk->id, 'bobot' => 100]);

    $a = Cpmk::factory()->create(['mk_id' => $mk->id, 'kode' => 'TMP-A']);
    $b = Cpmk::factory()->create(['mk_id' => $mk->id, 'kode' => 'TMP-B']);
    DB::table('cpmk')->where('id', $a->id)->update(['kode' => 'CPMK-1']);
    DB::table('cpmk')->where('id', $b->id)->update(['kode' => 'CPMK-MAT101-2']);
    $pivot = MkCpmk::query()->create(['cpl_mk_id' => $cplMk->id, 'cpmk_id' => $a->id, 'bobot' => 100]);

    $subIds = [];
    foreach (['SUB-01', 'SUB-02', 'SUB-1A', 'SUB-03.1'] as $urutan => $kode) {
        $sub = Subcpmk::factory()->create(['mk_cpmk_id' => $pivot->id, 'kode' => 'TMP-'.$urutan]);
        DB::table('subcpmk')->where('id', $sub->id)->update(['kode' => $kode]);
        $subIds[$kode] = $sub->id;
    }

    $migrasi = require database_path('migrations/2026_12_16_000002_seragamkan_format_kode_cpmk_subcpmk.php');
    $migrasi->up();
    $migrasi->up();

    $kode = fn (string $tabel, string $id): ?string => DB::table($tabel)->where('id', $id)->value('kode');

    expect($kode('cpmk', $a->id))->toBe('CPMK01')
        ->and($kode('cpmk', $b->id))->toBe('CPMK-MAT101-2')
        ->and($kode('subcpmk', $subIds['SUB-01']))->toBe('SubCPMK01.1')
        ->and($kode('subcpmk', $subIds['SUB-02']))->toBe('SubCPMK01.2')
        ->and($kode('subcpmk', $subIds['SUB-1A']))->toBe('SUB-1A')
        ->and($kode('subcpmk', $subIds['SUB-03.1']))->toBe('SubCPMK03.1');
});
