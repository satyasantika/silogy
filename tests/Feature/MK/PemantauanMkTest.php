<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Pages\PemantauanMk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\PemantauanMkService;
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
    $this->dosen = User::where('username', 'dosen')->first();
    $this->semester = Semester::query()->where('status_aktif', true)->first();

    $kurikulum = Kurikulum::query()->create([
        'academic_unit_id' => $prodi->id, 'nama' => 'K Pantau', 'tahun' => 2026, 'is_active' => true,
    ]);
    KurikulumTerpilih::set($kurikulum->id);

    $this->mk = Mk::factory()->create(['academic_unit_id' => $prodi->id, 'koordinator_mk_id' => $this->korma->id]);

    // Satu kelas dengan satu mahasiswa dan satu sel nilai terisi (lengkap).
    cpmkSudahDinilai($this->mk, $this->semester, $prodi);
    $komponen = KomponenPenilaian::query()->where('mk_id', $this->mk->id)->firstOrFail();
    KomponenPenilaianSemester::query()->create([
        'komponen_penilaian_id' => $komponen->id, 'semester_id' => $this->semester->id, 'bobot' => 100,
    ]);
    $this->kelas = KelasMk::query()->where('semester_id', $this->semester->id)->firstOrFail();
    $this->kelas->update(['dosen_pengampu_id' => $this->dosen->id]);
});

it('melaporkan semester, penarikan mahasiswa, dan kelengkapan nilai ketat per kelas', function () {
    $data = app(PemantauanMkService::class)->untukMk($this->mk);

    expect($data)->toHaveCount(1)
        ->and($data[0]['aktif'])->toBeTrue()
        ->and($data[0]['kendala'])->toBeNull()
        ->and($data[0]['penawaran'][0]['status'])->toBe('sudah')
        ->and($data[0]['penawaran'][0]['mahasiswa'])->toBe(1)
        ->and($data[0]['kelas'][0])->toMatchArray(['status' => 'lengkap', 'persen' => 100, 'terisi' => 1, 'total' => 1]);
});

it('kelas tanpa nilai berstatus belum, dan perlu ditindaklanjuti', function () {
    NilaiMahasiswa::query()->delete();

    $page = Livewire::actingAs($this->korma)->test(PemantauanMk::class);
    $semesters = app(PemantauanMkService::class)->untukMk($this->mk);

    expect($semesters[0]['kelas'][0])->toMatchArray(['status' => 'belum', 'persen' => 0])
        ->and($page->instance()->perluTindakLanjut($semesters))->toHaveCount(1);
});

it('penawaran tanpa kelas pada semester berisian dilaporkan belum ditarik', function () {
    KelasMk::query()->delete();

    $data = app(PemantauanMkService::class)->untukMk($this->mk);

    expect($data[0]['penawaran'][0]['status'])->toBe('belum_ditarik')
        ->and($data[0]['kelas'])->toBe([]);
});

it('semester yang tidak dipakai MK tidak ikut tampil', function () {
    $lain = Semester::query()->where('id', '!=', $this->semester->id)->orderBy('kode')->first();

    $kode = collect(app(PemantauanMkService::class)->untukMk($this->mk))->pluck('kode');

    expect($kode->contains($lain->kode))->toBeFalse();
});

it('koordinator mengingatkan dosen lewat notifikasi database, sekali per 24 jam', function () {
    NilaiMahasiswa::query()->delete();

    Livewire::actingAs($this->korma)->test(PemantauanMk::class)
        ->call('ingatkan', $this->kelas->id)
        ->call('ingatkan', $this->kelas->id);

    expect($this->dosen->notifications()->count())->toBe(1);
});

it('dosen biasa tidak bisa membuka halaman pemantauan', function () {
    Livewire::actingAs($this->dosen)->test(PemantauanMk::class)->assertForbidden();
});
