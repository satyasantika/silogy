<?php

use App\Models\User;
use App\Modules\BoK\Models\Bok;
use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Models\CplBok;
use App\Modules\CPL\Models\CplMk;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kurikulum\Filament\Pages\ResetIsianMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkCpmk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Models\Subcpmk;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Models\SubcpmkKomponenPenilaian;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\EvaluasiSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SemesterSeeder;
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

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    [$this->semA, $this->semB] = Semester::query()->orderBy('kode')->limit(2)->get()->all();

    $this->kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Reset', 'tahun' => 2026, 'is_active' => true,
    ]);
    KurikulumTerpilih::set($this->kurikulum->id);
    $this->actingAs(User::query()->where('username', 'timkur')->firstOrFail());
});

/**
 * Isi MK pada dua semester: CPMK + Sub-CPMK + asesmen + pemetaan (tanpa nilai).
 *
 * @return array{cpmk: Cpmk, subcpmk: Subcpmk, komponen: KomponenPenilaian}
 */
function isiMkDuaSemester(Mk $mk, Semester $a, Semester $b, AcademicUnit $unit): array
{
    $cplBok = CplBok::query()->create([
        'cpl_id' => Cpl::factory()->forAcademicUnit($unit)->create()->id,
        'bok_id' => Bok::factory()->forAcademicUnit($unit)->create()->id,
    ]);
    $cplMk = CplMk::query()->firstOrCreate(['cpl_bok_id' => $cplBok->id, 'mk_id' => $mk->id], ['bobot' => 100]);

    $cpmk = cpmkUntukSemester($mk, $a, ['kode' => 'CPMK-1']);
    cpmkUntukSemester($mk, $b, ['kode' => 'CPMK-1']);
    $mkCpmk = MkCpmk::query()->create(['cpl_mk_id' => $cplMk->id, 'cpmk_id' => $cpmk->id, 'bobot' => 100]);
    $subcpmk = subcpmkUntukSemester($mkCpmk, $a, ['kode' => 'SUB-1']);
    subcpmkUntukSemester($mkCpmk, $b, ['kode' => 'SUB-1']);
    $komponen = komponenUntukSemester($mk, $a, ['kode' => 'UTS']);
    komponenUntukSemester($mk, $b, ['kode' => 'UTS']);

    foreach ([$a, $b] as $semester) {
        SubcpmkKomponenPenilaian::query()->create([
            'subcpmk_id' => $subcpmk->id, 'komponen_penilaian_id' => $komponen->id,
            'semester_id' => $semester->id, 'bobot' => 100,
        ]);
    }

    return ['cpmk' => $cpmk, 'subcpmk' => $subcpmk, 'komponen' => $komponen];
}

it('reset melepas isian semester terpilih saja dan membiarkan semester lain', function () {
    $mk = Mk::factory()->forKurikulum($this->kurikulum)->create();
    $isi = isiMkDuaSemester($mk, $this->semA, $this->semB, $this->prodi);

    $hasil = app(ResetIsianMkSemesterService::class)->reset($mk, $this->semA->id);

    expect($hasil)->toMatchArray(['cpmk' => 1, 'subcpmk' => 1, 'asesmen' => 1, 'pemetaan' => 1]);

    $layanan = app(ResetIsianMkSemesterService::class);
    expect($layanan->kosong($mk, $this->semA->id))->toBeTrue()
        ->and($layanan->ringkasan($mk, $this->semB->id))->toMatchArray(['cpmk' => 1, 'subcpmk' => 1, 'asesmen' => 1, 'pemetaan' => 1])
        ->and(Cpmk::query()->whereKey($isi['cpmk']->id)->exists())->toBeTrue()
        ->and(MkCpmk::query()->where('cpmk_id', $isi['cpmk']->id)->exists())->toBeTrue()
        ->and(SubcpmkKomponenPenilaian::query()->where('semester_id', $this->semA->id)->exists())->toBeFalse();
});

it('reset ditolak bila semester itu sudah punya nilai mahasiswa', function () {
    $mk = Mk::factory()->forKurikulum($this->kurikulum)->create();
    cpmkSudahDinilai($mk, $this->semA, $this->prodi);
    $layanan = app(ResetIsianMkSemesterService::class);

    expect($layanan->penghalang($mk, $this->semA->id))->toContain('1 nilai mahasiswa')->toContain('Reset data kelas');

    $layanan->reset($mk, $this->semA->id);
})->throws(DomainException::class);

it('mk kosong pada semester itu tidak bisa direset', function () {
    $mk = Mk::factory()->forKurikulum($this->kurikulum)->create();

    expect(app(ResetIsianMkSemesterService::class)->penghalang($mk, $this->semA->id))
        ->toBe('Tidak ada isian pada semester ini.');
});

it('halaman menampilkan mk sendiri dan salinan, bukan induk unit lain', function () {
    $kurFak = Kurikulum::query()->create([
        'academic_unit_id' => $this->fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true,
    ]);
    $milik = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'MK Milik Prodi']);
    $induk = Mk::factory()->forKurikulum($kurFak)->create(['nama' => 'MK Induk Fakultas']);
    $penawaran = MkUnit::factory()->forMk($induk)->forKurikulum($this->kurikulum)->create();
    $salinan = app(PenunjukanKoordinatorMkService::class)
        ->tunjukSendiri($penawaran, User::query()->where('username', 'dosen')->firstOrFail()->id);

    Livewire::test(ResetIsianMk::class)
        ->assertCanSeeTableRecords([$milik, $salinan])
        ->assertCanNotSeeTableRecords([$induk]);
});

it('aksi reset pada halaman mengosongkan isian semester terpilih', function () {
    $mk = Mk::factory()->forKurikulum($this->kurikulum)->create();
    isiMkDuaSemester($mk, $this->semA, $this->semB, $this->prodi);

    Livewire::test(ResetIsianMk::class)
        ->filterTable('semester', $this->semA->id)
        ->callTableAction('resetIsian', $mk)
        ->assertNotified();

    $layanan = app(ResetIsianMkSemesterService::class);
    expect($layanan->kosong($mk, $this->semA->id))->toBeTrue()
        ->and($layanan->kosong($mk, $this->semB->id))->toBeFalse();
});

it('aksi massal melewati mk yang punya nilai dan melaporkan alasannya', function () {
    $bersih = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'MK Bersih']);
    $dinilai = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'MK Dinilai']);
    isiMkDuaSemester($bersih, $this->semA, $this->semB, $this->prodi);
    cpmkSudahDinilai($dinilai, $this->semA, $this->prodi);

    Livewire::test(ResetIsianMk::class)
        ->filterTable('semester', $this->semA->id)
        ->callTableBulkAction('resetTerpilih', [$bersih, $dinilai])
        ->assertNotified('1 MK dilewati');

    $layanan = app(ResetIsianMkSemesterService::class);
    expect($layanan->kosong($bersih, $this->semA->id))->toBeTrue()
        ->and($layanan->kosong($dinilai, $this->semA->id))->toBeFalse();
});

it('menu hanya untuk tim kurikulum pada unit kurikulum terpilih', function () {
    expect(ResetIsianMk::canAccess())->toBeTrue();

    $this->actingAs(User::query()->where('username', 'korma')->firstOrFail());

    expect(ResetIsianMk::canAccess())->toBeFalse();
});
