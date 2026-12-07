<?php

use App\Models\Role;
use App\Models\User;
use App\Modules\BoK\Models\Bok;
use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Models\CplBok;
use App\Modules\CPL\Models\CplMk;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkCpmk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Models\Subcpmk;
use App\Modules\MK\Policies\CpmkPolicy;
use App\Modules\MK\Policies\SubcpmkPolicy;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use App\Modules\Penilaian\Models\Evaluasi;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Policies\KomponenPenilaianPolicy;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array{cpmk: Cpmk, subcpmk: Subcpmk, komponen: KomponenPenilaian}
 */
function setAsesmenUntuk(Mk $mk): array
{
    $unit = AcademicUnit::query()->findOrFail($mk->academic_unit_id);
    $cpl = Cpl::factory()->forAcademicUnit($unit)->create();
    $bok = Bok::factory()->forAcademicUnit($unit)->create();
    $cplBok = CplBok::query()->create(['cpl_id' => $cpl->id, 'bok_id' => $bok->id, 'bobot' => 100]);
    $cplMk = CplMk::query()->create(['cpl_bok_id' => $cplBok->id, 'mk_id' => $mk->id, 'bobot' => 100]);
    $cpmk = Cpmk::query()->create(['mk_id' => $mk->id, 'kode' => 'CPMK-01', 'deskripsi' => 'Uji']);
    $mkCpmk = MkCpmk::query()->create(['cpl_mk_id' => $cplMk->id, 'cpmk_id' => $cpmk->id, 'bobot' => 100]);
    $subcpmk = Subcpmk::factory()->forMkCpmk($mkCpmk)->create();
    $evaluasi = Evaluasi::query()->firstOrCreate(['kode' => 'uts'], ['nama' => 'Ujian Tengah Semester']);
    $komponen = KomponenPenilaian::query()->create([
        'mk_id' => $mk->id, 'evaluasi_id' => $evaluasi->id, 'kode' => 'UTS', 'nama' => 'UTS',
    ]);

    return compact('cpmk', 'subcpmk', 'komponen');
}

function bolehMengelola(User $user, array $set): bool
{
    $user = $user->fresh();

    $hasil = [
        app(CpmkPolicy::class)->view($user, $set['cpmk']),
        app(SubcpmkPolicy::class)->view($user, $set['subcpmk']),
        app(KomponenPenilaianPolicy::class)->view($user, $set['komponen']),
    ];

    expect(count(array_unique($hasil)))->toBe(1, 'ketiga policy harus sepakat');

    return $hasil[0];
}

function penggunaKoordinator(): User
{
    $user = User::factory()->create();
    $user->roles()->sync([Role::query()->where('name', 'Koordinator Mata Kuliah')->value('id')]);

    return $user;
}

beforeEach(function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    $kurFak = Kurikulum::query()->create(['academic_unit_id' => $fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true]);
    $kurProdi = Kurikulum::query()->create(['academic_unit_id' => $prodi->id, 'nama' => 'Kur Prodi', 'tahun' => 2026, 'is_active' => true]);

    $this->koordInduk = penggunaKoordinator();
    $this->koordSalinan = penggunaKoordinator();

    $induk = Mk::factory()->forKurikulum($kurFak)->create(['koordinator_mk_id' => $this->koordInduk->id]);
    $mkUnit = MkUnit::factory()->forMk($induk)->forKurikulum($kurProdi)->create();
    $this->setInduk = setAsesmenUntuk($induk);

    $this->actingAs(User::query()->where('username', 'timkur')->firstOrFail());
    $salinan = app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($mkUnit, $this->koordSalinan->id);
    $this->setSalinan = setAsesmenUntuk($salinan);
});

it('tim kurikulum dan admin prodi tidak boleh mengubah set bersama milik fakultas', function () {
    foreach (['timkur', 'adminprodi'] as $username) {
        $user = User::query()->where('username', $username)->firstOrFail();

        expect(bolehMengelola($user, $this->setInduk))->toBeFalse("{$username} tidak boleh mengubah set bersama");
    }
});

it('koordinator induk dan admin fakultas pemilik boleh mengubah set bersama', function () {
    expect(bolehMengelola($this->koordInduk, $this->setInduk))->toBeTrue()
        ->and(bolehMengelola(User::query()->where('username', 'adminfak')->firstOrFail(), $this->setInduk))->toBeTrue();
});

it('koordinator induk tidak boleh mengubah set salinan prodi', function () {
    expect(bolehMengelola($this->koordInduk, $this->setSalinan))->toBeFalse();
});

it('koordinator salinan boleh mengubah set salinan dan tidak boleh mengubah set induk', function () {
    expect(bolehMengelola($this->koordSalinan, $this->setSalinan))->toBeTrue()
        ->and(bolehMengelola($this->koordSalinan, $this->setInduk))->toBeFalse();
});

it('admin prodi boleh mengubah set salinan milik prodinya', function () {
    expect(bolehMengelola(User::query()->where('username', 'adminprodi')->firstOrFail(), $this->setSalinan))->toBeTrue();
});
