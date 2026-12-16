<?php

use App\Modules\CPL\Models\Cpl;
use App\Modules\Institusi\Models\AcademicUnit;
use Database\Seeders\AcademicUnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('migrasi menyeragamkan kode CPL lama ke CPL-NN dan membiarkan kode lain', function () {
    $this->seed(AcademicUnitSeeder::class);
    $prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();

    $a = Cpl::factory()->forAcademicUnit($prodi)->create();
    $b = Cpl::factory()->forAcademicUnit($prodi)->create();
    $c = Cpl::factory()->forAcademicUnit($prodi)->create();
    DB::table('cpl')->where('id', $a->id)->update(['kode' => 'CPL01']);
    DB::table('cpl')->where('id', $b->id)->update(['kode' => 'CPL7']);
    DB::table('cpl')->where('id', $c->id)->update(['kode' => 'CPL-SIM-01']);

    $migrasi = require database_path('migrations/2026_12_16_000001_seragamkan_format_kode_cpl.php');
    $migrasi->up();
    $migrasi->up();

    expect(DB::table('cpl')->where('id', $a->id)->value('kode'))->toBe('CPL-01')
        ->and(DB::table('cpl')->where('id', $b->id)->value('kode'))->toBe('CPL-07')
        ->and(DB::table('cpl')->where('id', $c->id)->value('kode'))->toBe('CPL-SIM-01');
});
