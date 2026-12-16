<?php

use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Subcpmk;
use App\Modules\MK\Support\KodeCpmk;
use App\Modules\MK\Support\KodeSubcpmk;
use Tests\TestCase;

uses(TestCase::class);

it('menormalkan kode CPMK ke CPMKNN', function (?string $masuk, ?string $keluar) {
    expect(KodeCpmk::normalisasi($masuk))->toBe($keluar);
})->with([
    ['CPMK1', 'CPMK01'],
    ['CPMK-1', 'CPMK01'],
    ['cpmk 03', 'CPMK03'],
    ['CPMK01', 'CPMK01'],
    ['CPMK-MAT101-1', 'CPMK-MAT101-1'],
    [null, null],
]);

it('menormalkan kode Sub-CPMK ke SubCPMKNN.N', function (?string $masuk, ?string $cpmk, ?string $keluar) {
    expect(KodeSubcpmk::normalisasi($masuk, $cpmk))->toBe($keluar);
})->with([
    ['SubCPMK1.2', null, 'SubCPMK01.2'],
    ['SUB-01.2', null, 'SubCPMK01.2'],
    ['Sub-CPMK 3.10', null, 'SubCPMK03.10'],
    ['subcpmk01.1', null, 'SubCPMK01.1'],
    ['SubCPMK01.1', 'CPMK01', 'SubCPMK01.1'],
    ['SUB-02', 'CPMK01', 'SubCPMK01.2'],
    ['SUB-02', 'CPMK-3', 'SubCPMK03.2'],
    ['SUB-02', null, 'SUB-02'],
    ['SUB-1A', 'CPMK01', 'SUB-1A'],
    ['SUB-02', 'CPMK-MAT101-1', 'SUB-02'],
    [null, null, null],
]);

it('model Cpmk dan Subcpmk menyimpan kode dalam format baku', function () {
    expect((new Cpmk(['kode' => 'CPMK-2']))->kode)->toBe('CPMK02')
        ->and((new Subcpmk(['kode' => 'SUB-02.1']))->kode)->toBe('SubCPMK02.1');
});
