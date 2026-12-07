<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Resources\SetKoordinatorMkResource;
use App\Modules\MK\Filament\Resources\SetKoordinatorMkResource\Pages\ListSetKoordinatorMks;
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
    $this->fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    $this->timkur = User::query()->where('username', 'timkur')->firstOrFail();
    $this->dosenB = User::query()->where('username', 'dosen')->firstOrFail();

    $this->kurFak = Kurikulum::query()->create(['academic_unit_id' => $this->fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true]);
    $this->kurProdi = Kurikulum::query()->create(['academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi', 'tahun' => 2026, 'is_active' => true]);
    KurikulumTerpilih::set($this->kurProdi->id);

    $this->induk = Mk::factory()->forKurikulum($this->kurFak)->create(['nama' => 'Pendidikan Pancasila']);
    $this->mkUnit = MkUnit::factory()->forMk($this->induk)->forKurikulum($this->kurProdi)->create();

    $this->actingAs($this->timkur);
});

it('menu hanya memuat penawaran prodi dalam jangkauan timkur', function () {
    $prodiLain = AcademicUnit::factory()->studyProgram($this->fakultas)->create();
    $kurLain = Kurikulum::query()->create(['academic_unit_id' => $prodiLain->id, 'nama' => 'Kur Lain', 'tahun' => 2026, 'is_active' => true]);
    $unitLain = MkUnit::factory()->forMk($this->induk)->forKurikulum($kurLain)->create();

    Livewire::test(ListSetKoordinatorMks::class)
        ->assertCanSeeTableRecords([$this->mkUnit])
        ->assertCanNotSeeTableRecords([$unitLain]);
});

it('tabel menampilkan status bawaan dan disalin', function () {
    Livewire::test(ListSetKoordinatorMks::class)
        ->assertTableColumnStateSet('status_koordinator', 'Bawaan', $this->mkUnit);

    Livewire::test(ListSetKoordinatorMks::class)
        ->callTableAction('tunjukSendiri', $this->mkUnit, ['koordinator_mk_id' => $this->dosenB->id])
        ->assertTableColumnStateSet('status_koordinator', 'Disalin dari Pendidikan Pancasila', $this->mkUnit->fresh());
});

it('aksi tunjuk koordinator sendiri membuat salinan', function () {
    Livewire::test(ListSetKoordinatorMks::class)
        ->callTableAction('tunjukSendiri', $this->mkUnit, ['koordinator_mk_id' => $this->dosenB->id])
        ->assertNotified();

    $salinan = $this->mkUnit->fresh()->mk;

    expect($salinan->id)->not->toBe($this->induk->id)
        ->and($salinan->mk_induk_id)->toBe($this->induk->id)
        ->and($salinan->koordinator_mk_id)->toBe($this->dosenB->id);
});

it('aksi tunjuk sendiri ditolak dengan notifikasi bila ada kelas', function () {
    KelasMk::query()->create([
        'mk_unit_id' => $this->mkUnit->id,
        'semester_id' => Semester::query()->where('status_aktif', true)->firstOrFail()->id,
        'kode_kelas' => 'A',
    ]);

    Livewire::test(ListSetKoordinatorMks::class)
        ->callTableAction('tunjukSendiri', $this->mkUnit, ['koordinator_mk_id' => $this->dosenB->id])
        ->assertNotified();

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id);
});

it('aksi pakai bawaan hanya terlihat pada penawaran yang memakai salinan', function () {
    Livewire::test(ListSetKoordinatorMks::class)
        ->assertTableActionHidden('pakaiBawaan', $this->mkUnit)
        ->callTableAction('tunjukSendiri', $this->mkUnit, ['koordinator_mk_id' => $this->dosenB->id])
        ->assertTableActionVisible('pakaiBawaan', $this->mkUnit->fresh());
});

it('aksi pakai bawaan mengembalikan penawaran ke induk', function () {
    $salinan = app(PenunjukanKoordinatorMkService::class)
        ->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    Livewire::test(ListSetKoordinatorMks::class)
        ->callTableAction('pakaiBawaan', $this->mkUnit->fresh())
        ->assertNotified();

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and(Mk::query()->find($salinan->id))->toBeNull();
});

it('modal konfirmasi menyebut pemetaan CPL-MK dan capaian CPL akan kosong', function () {
    Livewire::test(ListSetKoordinatorMks::class)
        ->mountTableAction('tunjukSendiri', $this->mkUnit)
        ->assertMountedActionModalSee('pemetaan CPL-MK');
});

it('Super Admin dan koordinator MK saja tidak bisa mengakses', function () {
    $this->actingAs(User::query()->where('username', 'superadmin')->firstOrFail());
    expect(SetKoordinatorMkResource::canAccess())->toBeFalse();

    $this->actingAs(User::query()->where('username', 'korma')->firstOrFail());
    expect(SetKoordinatorMkResource::canAccess())->toBeFalse();

    $this->actingAs($this->timkur);
    expect(SetKoordinatorMkResource::canAccess())->toBeTrue();
});

it('modal pada penawaran yang sudah memakai salinan tidak menyebut CPMK akan kosong', function () {
    app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    KelasMk::query()->create([
        'mk_unit_id' => $this->mkUnit->id,
        'semester_id' => Semester::query()->where('status_aktif', true)->firstOrFail()->id,
        'kode_kelas' => 'A',
    ]);

    Livewire::test(ListSetKoordinatorMks::class)
        ->mountTableAction('tunjukSendiri', $this->mkUnit->fresh())
        ->assertMountedActionModalSee('Hanya mengganti koordinator')
        ->assertMountedActionModalDontSee('pemetaan CPL-MK')
        ->assertMountedActionModalDontSee('Reset data kelas');
});

it('modal pada mk milik prodi sendiri tidak menyebut CPMK akan kosong', function () {
    $mkProdi = Mk::factory()->forKurikulum($this->kurProdi)->create();
    $unitProdi = MkUnit::factory()->forMk($mkProdi)->forKurikulum($this->kurProdi)->create();

    Livewire::test(ListSetKoordinatorMks::class)
        ->mountTableAction('tunjukSendiri', $unitProdi)
        ->assertMountedActionModalSee('Hanya mengganti koordinator')
        ->assertMountedActionModalDontSee('pemetaan CPL-MK');
});
