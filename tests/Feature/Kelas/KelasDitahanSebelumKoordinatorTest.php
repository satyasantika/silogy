<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Filament\Resources\KelasMkResource\Pages\CreateKelasMk;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kelas\Services\KelasMkJsonImportService;
use App\Modules\Kelas\Services\SetBanyakKelasMkService;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use Database\Seeders\AcademicUnitSeeder;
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

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    $this->semester = Semester::query()->where('status_aktif', true)->firstOrFail();

    $kurFak = Kurikulum::query()->create(['academic_unit_id' => $fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true]);
    $kurProdi = Kurikulum::query()->create(['academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi', 'tahun' => 2026, 'is_active' => true]);

    $induk = Mk::factory()->forKurikulum($kurFak)->create(['nama' => 'Pendidikan Pancasila']);
    $this->mkUnit = MkUnit::factory()->forMk($induk)->forKurikulum($kurProdi)->create(['kode' => 'PP101']);
    $this->layanan = app(PenunjukanKoordinatorMkService::class);
    $this->adminProdi = User::where('username', 'adminprodi')->firstOrFail();
    $this->actingAs($this->adminProdi);
});

it('set banyak kelas melewati penawaran yang koordinatornya belum ditetapkan, lalu jalan setelah ditetapkan', function () {
    $state = [[
        'mk_unit_id' => $this->mkUnit->id,
        'kode_penawaran' => 'PP101',
        'nama_mk' => 'Pendidikan Pancasila',
        'dipilih' => true,
        'jumlah_kelas' => 2,
    ]];

    $hasil = app(SetBanyakKelasMkService::class)->jalankan($this->semester->id, $state);

    expect($hasil['dibuat'])->toBe(0)
        ->and($hasil['gagal'])->not->toBeEmpty()
        ->and($hasil['gagal'][0])->toContain('belum ditetapkan Tim Kurikulum')
        ->and(KelasMk::query()->count())->toBe(0);

    $this->layanan->pakaiBawaan($this->mkUnit);

    $hasil = app(SetBanyakKelasMkService::class)->jalankan($this->semester->id, $state);

    expect($hasil['dibuat'])->toBe(2);
});

it('impor json kelas melewati penawaran yang koordinatornya belum ditetapkan', function () {
    $payload = [
        'tahun_akademik' => $this->semester->kode,
        'kode_prodi' => $this->prodi->code,
        'data' => [['kode_mk' => 'PP101', 'kelas' => 'A']],
    ];

    $hasil = app(KelasMkJsonImportService::class)->import($payload);

    expect(KelasMk::query()->count())->toBe(0)
        ->and(collect($hasil['errors'])->join(' '))->toContain('belum ditetapkan Tim Kurikulum');
});

it('input manual kelas ditolak di form selama koordinator belum ditetapkan', function () {
    Livewire::test(CreateKelasMk::class)
        ->fillForm([
            'mk_unit_id' => $this->mkUnit->id,
            'semester_id' => $this->semester->id,
            'kode_kelas' => 'A',
        ])
        ->call('create')
        ->assertHasFormErrors(['mk_unit_id']);

    expect(KelasMk::query()->count())->toBe(0);

    $this->layanan->pakaiBawaan($this->mkUnit);

    Livewire::test(CreateKelasMk::class)
        ->fillForm([
            'mk_unit_id' => $this->mkUnit->id,
            'semester_id' => $this->semester->id,
            'kode_kelas' => 'A',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(KelasMk::query()->count())->toBe(1);
});
