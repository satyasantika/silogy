<?php

use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Support\KodeCpl;
use Tests\TestCase;

uses(TestCase::class);

it('menormalkan kode CPL ke format CPL-NN', function (?string $masuk, ?string $keluar) {
    expect(KodeCpl::normalisasi($masuk))->toBe($keluar);
})->with([
    ['CPL01', 'CPL-01'],
    ['CPL1', 'CPL-01'],
    ['cpl-1', 'CPL-01'],
    ['CPL 03', 'CPL-03'],
    ['CPL-01', 'CPL-01'],
    ['CPL-12', 'CPL-12'],
    ['CPL100', 'CPL-100'],
    ['CPL-SIM-01', 'CPL-SIM-01'],
    ['CPL-ADAPT-UNIV', 'CPL-ADAPT-UNIV'],
    [null, null],
]);

it('model Cpl menyimpan kode dalam format baku', function () {
    $cpl = new Cpl(['kode' => 'CPL02']);

    expect($cpl->kode)->toBe('CPL-02');
});
