<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Resources\CpmkResource\Pages\ListCpmks;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\PakaiUlangPaketSemesterService;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Modules\MK\Support\MkTerpilih;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Models\KomponenPenilaianSemester;
use App\Modules\Penilaian\Models\NilaiMahasiswa;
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

    $prodi = AcademicUnit::query()->where('type', 'study_program')->first();
    $this->korma = User::where('username', 'korma')->first();
    $this->target = Semester::query()->where('status_aktif', true)->first();
    $this->sumber = Semester::query()->where('id', '!=', $this->target->id)->orderBy('kode')->firstOrFail();

    $kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $prodi->id, 'nama' => 'K Paket', 'tahun' => 2026, 'is_active' => true,
    ]);
    KurikulumTerpilih::set($kurikulum->id);

    $this->mk = Mk::factory()->create(['academic_unit_id' => $prodi->id, 'koordinator_mk_id' => $this->korma->id]);

    // Isian lengkap di semester sumber (lengkap dengan nilai yang tidak boleh ikut).
    cpmkSudahDinilai($this->mk, $this->sumber, $prodi);
    $komponen = KomponenPenilaian::query()->where('mk_id', $this->mk->id)->firstOrFail();
    KomponenPenilaianSemester::query()->create([
        'komponen_penilaian_id' => $komponen->id, 'semester_id' => $this->sumber->id, 'bobot' => 100,
    ]);
});

it('menarik sepaket cpmk, sub-cpmk, asesmen, dan pemetaan tanpa nilai', function () {
    $layanan = app(PakaiUlangPaketSemesterService::class);

    $hasil = $layanan->jalankan($this->mk, $this->sumber->id, $this->target->id);

    $r = app(ResetIsianMkSemesterService::class)->ringkasan($this->mk, $this->target->id);
    expect($hasil)->toBe(['cpmk' => 1, 'subcpmk' => 1, 'asesmen' => 1, 'pemetaan' => 1])
        ->and($r)->toBe(['cpmk' => 1, 'subcpmk' => 1, 'asesmen' => 1, 'pemetaan' => 1, 'nilai' => 0])
        ->and(NilaiMahasiswa::query()->count())->toBe(1)
        ->and(app(ResetIsianMkSemesterService::class)->ringkasan($this->mk, $this->sumber->id)['cpmk'])->toBe(1);
});

it('ditolak bila semester tujuan sudah punya isian', function () {
    $layanan = app(PakaiUlangPaketSemesterService::class);
    $layanan->jalankan($this->mk, $this->sumber->id, $this->target->id);

    expect($layanan->penghalang($this->mk, $this->sumber->id, $this->target->id))->toContain('sudah punya isian');
    $layanan->jalankan($this->mk, $this->sumber->id, $this->target->id);
})->throws(DomainException::class);

it('tombol tarik paket tampil di daftar CPMK untuk koordinator saat semester tujuan kosong, lalu hilang', function () {
    $this->actingAs($this->korma);
    MkTerpilih::set($this->mk->id);

    Livewire::test(ListCpmks::class)
        ->assertActionVisible('tarikPaketSemester')
        ->callAction('tarikPaketSemester', ['sumber_semester_id' => $this->sumber->id])
        ->assertHasNoActionErrors()
        ->assertActionHidden('tarikPaketSemester');

    expect(app(ResetIsianMkSemesterService::class)->ringkasan($this->mk, $this->target->id)['asesmen'])->toBe(1);
});
