<?php

use App\Models\User;
use App\Modules\BoK\Models\Bok;
use App\Modules\CPL\Models\Cpl;
use App\Modules\CPL\Models\CplBok;
use App\Modules\CPL\Models\CplMk;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Resources\CpmkResource\Pages\CreateCpmk;
use App\Modules\MK\Filament\Resources\CpmkResource\Pages\EditCpmk;
use App\Modules\MK\Filament\Resources\CpmkResource\Pages\ListCpmks;
use App\Modules\MK\Filament\Resources\SubcpmkResource;
use App\Modules\MK\Filament\Resources\SubcpmkResource\Pages\CreateSubcpmk;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkCpmk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Models\Subcpmk;
use App\Modules\MK\Support\MkTerpilih;
use App\Modules\Penilaian\Filament\Resources\KomponenPenilaianResource;
use App\Modules\Penilaian\Filament\Resources\KomponenPenilaianResource\Pages\CreateKomponenPenilaian;
use App\Modules\Penilaian\Models\Evaluasi;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Filament\Resources\KomponenPenilaianResource\Pages\ListKomponenPenilaians;
use App\Modules\MK\Filament\Resources\SubcpmkResource\Pages\ListSubcpmks;
use App\Modules\MK\Models\CpmkSemester;
use App\Modules\MK\Models\SubcpmkSemester;
use App\Modules\Penilaian\Models\KomponenPenilaianSemester;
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

    $this->mk = Mk::factory()->create(['academic_unit_id' => $this->prodi->id]);
    $this->mkUnit = MkUnit::factory()->forMk($this->mk)->forAcademicUnit($this->prodi)->create([
        'kode' => 'IF101',
    ]);

    $this->kelas = KelasMk::query()->create([
        'mk_unit_id' => $this->mkUnit->id,
        'semester_id' => $this->semester->id,
        'kode_kelas' => 'A',
        'koordinator_mk_id' => $this->korma->id,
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

it('korma melihat tombol hapus per baris; CPMK terpetakan nonaktif dengan alasan', function () {
    $cpmk = Cpmk::query()->create(['mk_id' => $this->mk->id, 'kode' => 'C1', 'deskripsi' => 'x']);
    CpmkSemester::query()->create(['cpmk_id' => $cpmk->id, 'semester_id' => $this->semester->id]);
    MkCpmk::query()->create(['cpl_mk_id' => $this->cplMk->id, 'cpmk_id' => $cpmk->id, 'bobot' => 100]);

    $this->actingAs($this->korma);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListCpmks::class)
        ->assertTableActionVisible('hapusBaris', $cpmk)
        ->assertTableActionDisabled('hapusBaris', $cpmk);
});

it('korma menghapus CPMK tanpa turunan lewat tombol baris', function () {
    $cpmk = Cpmk::query()->create(['mk_id' => $this->mk->id, 'kode' => 'C2', 'deskripsi' => 'x']);
    CpmkSemester::query()->create(['cpmk_id' => $cpmk->id, 'semester_id' => $this->semester->id]);

    $this->actingAs($this->korma);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListCpmks::class)
        ->assertTableActionEnabled('hapusBaris', $cpmk)
        ->callTableAction('hapusBaris', $cpmk);

    expect(Cpmk::query()->find($cpmk->id))->toBeNull();
});

it('korma menghapus Sub-CPMK dan asesmen lewat tombol baris', function () {
    $cpmk = Cpmk::query()->create(['mk_id' => $this->mk->id, 'kode' => 'C3', 'deskripsi' => 'x']);
    CpmkSemester::query()->create(['cpmk_id' => $cpmk->id, 'semester_id' => $this->semester->id]);
    $mkCpmk = MkCpmk::query()->create(['cpl_mk_id' => $this->cplMk->id, 'cpmk_id' => $cpmk->id, 'bobot' => 100]);
    $sub = Subcpmk::query()->create(['mk_cpmk_id' => $mkCpmk->id, 'semester_id' => $this->semester->id, 'kode' => 'S1', 'deskripsi' => 'x', 'bobot' => 100]);
    $komp = KomponenPenilaian::query()->create([
        'mk_id' => $this->mk->id, 'semester_id' => $this->semester->id,
        'evaluasi_id' => Evaluasi::query()->where('kode', 'uts')->firstOrFail()->id,
        'kode' => 'UTS', 'nama' => 'UTS', 'bobot' => 100,
    ]);

    SubcpmkSemester::query()->create(['subcpmk_id' => $sub->id, 'semester_id' => $this->semester->id]);
    KomponenPenilaianSemester::query()->create(['komponen_penilaian_id' => $komp->id, 'semester_id' => $this->semester->id]);

    $this->actingAs($this->korma);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListSubcpmks::class)->callTableAction('hapusBaris', $sub);
    Livewire::test(ListKomponenPenilaians::class)->callTableAction('hapusBaris', $komp);

    expect(Subcpmk::query()->find($sub->id))->toBeNull()
        ->and(KomponenPenilaian::query()->find($komp->id))->toBeNull();
});
