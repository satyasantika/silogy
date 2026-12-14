<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kurikulum\Filament\Pages\KelengkapanIsianMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\Penilaian\Models\KomponenPenilaian;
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

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->semester = Semester::query()->where('status_aktif', true)->firstOrFail();
    $this->timkur = User::query()->where('username', 'timkur')->firstOrFail();

    $this->kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Lengkap', 'tahun' => 2026, 'is_active' => true,
    ]);
    KurikulumTerpilih::set($this->kurikulum->id);

    // A: ada kelas, isian kosong. B: ada kelas, isian lengkap. C: tanpa kelas dan tanpa isian.
    $this->mkA = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'MK Kosong Berkelas']);
    $unitA = MkUnit::factory()->forMk($this->mkA)->forKurikulum($this->kurikulum)->create();
    KelasMk::query()->create(['mk_unit_id' => $unitA->id, 'semester_id' => $this->semester->id, 'kode_kelas' => 'A']);

    $this->mkB = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'MK Lengkap Berkelas']);
    cpmkSudahDinilai($this->mkB, $this->semester, $this->prodi);
    $komponen = KomponenPenilaian::query()->where('mk_id', $this->mkB->id)->firstOrFail();
    KomponenPenilaianSemester::query()->create([
        'komponen_penilaian_id' => $komponen->id, 'semester_id' => $this->semester->id, 'bobot' => 100,
    ]);

    $this->mkC = Mk::factory()->forKurikulum($this->kurikulum)->create(['nama' => 'MK Pilihan Tidak Dibuka']);

    $this->actingAs($this->timkur);
});

it('bawaan hanya menampilkan mk berkelas yang isiannya belum lengkap', function () {
    Livewire::test(KelengkapanIsianMk::class)
        ->assertCanSeeTableRecords([$this->mkA])
        ->assertCanNotSeeTableRecords([$this->mkB, $this->mkC])
        ->assertSee('Belum ada asesmen');
});

it('sakelar semua mk memunculkan mk tanpa kelas, sakelar semua status memunculkan yang lengkap', function () {
    Livewire::test(KelengkapanIsianMk::class)
        ->set('tableFilters.semua_mk.isActive', true)
        ->assertCanSeeTableRecords([$this->mkA, $this->mkC])
        ->assertCanNotSeeTableRecords([$this->mkB])
        ->set('tableFilters.semua_mk.isActive', false)
        ->set('tableFilters.semua_status.isActive', true)
        ->assertCanSeeTableRecords([$this->mkA, $this->mkB])
        ->assertCanNotSeeTableRecords([$this->mkC]);
});

it('mengingatkan koordinator lewat notifikasi database sekali per 24 jam', function () {
    $korma = User::query()->where('username', 'korma')->firstOrFail();
    $this->mkA->update(['koordinator_mk_id' => $korma->id]);

    Livewire::test(KelengkapanIsianMk::class)
        ->callTableAction('ingatkan', $this->mkA)
        ->callTableAction('ingatkan', $this->mkA);

    expect($korma->notifications()->count())->toBe(1);
});

it('menampilkan status penarikan kelas dan penilaian dosen per mk', function () {
    Livewire::test(KelengkapanIsianMk::class)
        ->set('tableFilters.semua_mk.isActive', true)
        ->set('tableFilters.semua_status.isActive', true)
        ->assertSee('Belum ditarik')
        ->assertSee('1 kelas · 1 mhs')
        ->assertSee('Lengkap (1/1)')
        ->assertSee('1 kelas · belum ada mhs');
});
