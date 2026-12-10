<?php

use App\Models\User;
use App\Modules\BoK\Models\Bok;
use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Models\CplBok;
use App\Modules\CPL\Models\CplMk;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Resources\CpmkResource\Pages\ListCpmks;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Modules\MK\Support\MkTerpilih;
use App\Modules\Penilaian\Models\NilaiMahasiswa;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\EvaluasiSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SemesterSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(SemesterSeeder::class);
    $this->seed(EvaluasiSeeder::class);

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->first();
    $this->korma = User::where('username', 'korma')->first();
    $this->dosen = User::where('username', 'dosen')->first();
    $this->semester = Semester::query()->where('status_aktif', true)->first();

    $this->kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id,
        'nama' => 'Kurikulum Korma Resource',
        'tahun' => 2026,
        'is_active' => true,
    ]);
    KurikulumTerpilih::set($this->kurikulum->id);

    $this->mk = Mk::factory()->create(['academic_unit_id' => $this->prodi->id, 'koordinator_mk_id' => $this->korma->id]);
    $this->mkUnit = MkUnit::factory()->forMk($this->mk)->forAcademicUnit($this->prodi)->create([
        'kode' => 'IF101',
    ]);

    $cpl = Cpl::factory()->forAcademicUnit($this->prodi)->create();
    $bok = Bok::factory()->forAcademicUnit($this->prodi)->create();
    $cplBok = CplBok::query()->create([
        'cpl_id' => $cpl->id,
        'bok_id' => $bok->id,
        'bobot' => 100,
    ]);
    $this->cplMk = CplMk::query()->create([
        'cpl_bok_id' => $cplBok->id,
        'mk_id' => $this->mk->id,
        'bobot' => 100,
    ]);
});

it('reset paksa menghapus semua isian semester terpilih termasuk nilai, semester lain aman', function () {
    $lain = Semester::query()->where('id', '!=', $this->semester->id)->orderBy('kode')->firstOrFail();
    cpmkSudahDinilai($this->mk, $this->semester, $this->prodi);
    $cpmkBersama = cpmkUntukSemester($this->mk, $this->semester, ['kode' => 'CPMK-BERSAMA']);
    cpmkUntukSemester($this->mk, $lain, ['kode' => 'CPMK-BERSAMA']);

    $layanan = app(ResetIsianMkSemesterService::class);
    expect($layanan->ringkasan($this->mk, $this->semester->id)['nilai'])->toBe(1);

    $hasil = $layanan->paksa($this->mk, $this->semester->id);

    expect($hasil['nilai'])->toBe(1)
        ->and(NilaiMahasiswa::query()->count())->toBe(0)
        ->and($layanan->kosong($this->mk, $this->semester->id))->toBeTrue()
        ->and(Cpmk::query()->where('kode', 'CPMK-NILAI')->exists())->toBeFalse()
        ->and(Cpmk::query()->whereKey($cpmkBersama->id)->exists())->toBeTrue()
        ->and($layanan->ringkasan($this->mk, $lain->id)['cpmk'])->toBe(1);
});

const KOMPONEN_SEMESTER = ['semester_terpilih.value', 'tableFiltersForm'];

function titikTigaReset(): TestAction
{
    return TestAction::make('menuResetPaksa')->schemaComponent(KOMPONEN_SEMESTER[0], schema: KOMPONEN_SEMESTER[1]);
}

it('titik tiga di samping dropdown semester tampil untuk koordinator', function () {
    $this->actingAs($this->korma);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListCpmks::class)->assertActionVisible(titikTigaReset());
});

it('reset paksa meminta nama mata kuliah dan hanya jalan bila cocok', function () {
    cpmkSudahDinilai($this->mk, $this->semester, $this->prodi);
    $this->actingAs($this->korma);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListCpmks::class)
        ->callAction(titikTigaReset(), ['konfirmasi' => 'salah'])
        ->assertHasActionErrors(['konfirmasi']);
    expect(NilaiMahasiswa::query()->count())->toBe(1);

    Livewire::test(ListCpmks::class)
        ->callAction(titikTigaReset(), ['konfirmasi' => $this->mk->nama])
        ->assertHasNoActionErrors();
    expect(NilaiMahasiswa::query()->count())->toBe(0)
        ->and(Cpmk::query()->where('mk_id', $this->mk->id)->count())->toBe(0);
});

it('dosen pengampu tidak bisa memakai reset paksa', function () {
    $this->actingAs($this->dosen);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListCpmks::class)->assertForbidden();
});
