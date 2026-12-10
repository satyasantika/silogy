<?php

use App\Models\User;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Kurikulum\Support\KurikulumTerpilih;
use App\Modules\MK\Filament\Resources\MkUnitResource\Pages\EditMkUnit;
use App\Modules\MK\Filament\Resources\MkUnitResource\Pages\ListMkUnits;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use Database\Seeders\AcademicUnitSeeder;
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

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    $this->timkur = User::query()->where('username', 'timkur')->firstOrFail();
    $this->dosenB = User::query()->where('username', 'dosen')->firstOrFail();
    $this->dosenA = User::query()->where('username', 'dosenfak')->firstOrFail();

    $this->kurFak = Kurikulum::query()->create(['academic_unit_id' => $this->fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true]);
    $this->kurProdi = Kurikulum::query()->create(['academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi', 'tahun' => 2026, 'is_active' => true]);
    KurikulumTerpilih::set($this->kurProdi->id);

    $this->induk = Mk::factory()->forKurikulum($this->kurFak)->create(['nama' => 'Pendidikan Pancasila', 'koordinator_mk_id' => null]);
    $this->mkUnit = MkUnit::factory()->forMk($this->induk)->forKurikulum($this->kurProdi)->create();

    $this->actingAs($this->timkur);
});

function tambahKelasUnit(MkUnit $mkUnit): KelasMk
{
    return KelasMk::query()->create([
        'mk_unit_id' => $mkUnit->id,
        'semester_id' => Semester::query()->where('status_aktif', true)->firstOrFail()->id,
        'kode_kelas' => 'A',
    ]);
}

it('baris koordinator berupa link ke modal, berteks biru atau merah, tanpa akordeon', function () {
    Livewire::test(ListMkUnits::class)
        ->assertSee('Koordinator: belum ada')
        ->assertSeeHtml('silogy-teks-galat')
        ->assertSeeHtml("mountTableAction('aturKoordinator'")
        ->assertDontSee('▸');

    $this->induk->update(['koordinator_mk_id' => $this->dosenA->id]);

    Livewire::test(ListMkUnits::class)
        ->assertSee('Koordinator: '.$this->dosenA->full_name)
        ->assertSeeHtml('silogy-aksen-biru');
});

it('modal menyebut nama mata kuliah dan memperingatkan salinan pada mk induk', function () {
    Livewire::test(ListMkUnits::class)
        ->mountTableAction('aturKoordinator', $this->mkUnit)
        ->assertMountedActionModalSee('Pendidikan Pancasila')
        ->assertMountedActionModalSee('mulai kosong');
});

it('memilih dosen pada mk induk membuat salinan dengan koordinator pilihan', function () {
    Livewire::test(ListMkUnits::class)
        ->callTableAction('aturKoordinator', $this->mkUnit, ['koordinator' => $this->dosenB->id])
        ->assertNotified();

    $salinan = $this->mkUnit->fresh()->mk;

    expect($salinan->mk_induk_id)->toBe($this->induk->id)
        ->and($salinan->koordinator_mk_id)->toBe($this->dosenB->id);
});

it('modal pada salinan tidak memperingatkan dan mengganti koordinator langsung', function () {
    $salinan = app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    Livewire::test(ListMkUnits::class)
        ->mountTableAction('aturKoordinator', $this->mkUnit->fresh())
        ->assertMountedActionModalDontSee('mulai kosong')
        ->setTableActionData(['koordinator' => $this->dosenA->id])
        ->callMountedTableAction();

    expect($salinan->fresh()->koordinator_mk_id)->toBe($this->dosenA->id);
});

it('mk milik prodi sendiri tidak memperingatkan dan langsung tersimpan', function () {
    $mkProdi = Mk::factory()->forKurikulum($this->kurProdi)->create(['koordinator_mk_id' => null]);
    $unitProdi = MkUnit::factory()->forMk($mkProdi)->forKurikulum($this->kurProdi)->create();

    Livewire::test(ListMkUnits::class)
        ->mountTableAction('aturKoordinator', $unitProdi)
        ->assertMountedActionModalDontSee('mulai kosong')
        ->setTableActionData(['koordinator' => $this->dosenB->id])
        ->callMountedTableAction();

    expect($mkProdi->fresh()->koordinator_mk_id)->toBe($this->dosenB->id)
        ->and($unitProdi->fresh()->mk_id)->toBe($mkProdi->id);
});

it('pilihan bawaan mengembalikan penawaran ke induk', function () {
    $salinan = app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    Livewire::test(ListMkUnits::class)
        ->callTableAction('aturKoordinator', $this->mkUnit->fresh(), ['koordinator' => 'bawaan']);

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and(Mk::query()->find($salinan->id))->toBeNull();
});

it('penawaran berkelas menolak pengalihan dengan notifikasi dan data utuh', function () {
    tambahKelasUnit($this->mkUnit);

    Livewire::test(ListMkUnits::class)
        ->callTableAction('aturKoordinator', $this->mkUnit, ['koordinator' => $this->dosenB->id])
        ->assertNotified();

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and($this->induk->salinans()->count())->toBe(0);
});

it('tombol reset data kelas di modal hanya muncul bila ada kelas', function () {
    Livewire::test(ListMkUnits::class)
        ->mountTableAction('aturKoordinator', $this->mkUnit)
        ->assertMountedActionModalDontSee('Reset data kelas');

    tambahKelasUnit($this->mkUnit);

    Livewire::test(ListMkUnits::class)
        ->mountTableAction('aturKoordinator', $this->mkUnit)
        ->assertMountedActionModalSee('Reset data kelas');
});

it('tombol reset data kelas di modal menghapus kelas penawaran setelah konfirmasi', function () {
    tambahKelasUnit($this->mkUnit);

    Livewire::test(ListMkUnits::class)
        ->callAction([
            TestAction::make('aturKoordinator')->table($this->mkUnit),
            TestAction::make('resetDataKelas'),
        ])
        ->assertNotified();

    expect(KelasMk::query()->where('mk_unit_id', $this->mkUnit->id)->count())->toBe(0);
});

it('aksi pada penawaran prodi lain tidak bisa dijalankan dan data utuh', function () {
    $prodiLain = AcademicUnit::factory()->studyProgram($this->fakultas)->create();
    $kurLain = Kurikulum::query()->create(['academic_unit_id' => $prodiLain->id, 'nama' => 'Kur Lain', 'tahun' => 2026, 'is_active' => true]);
    $unitLain = MkUnit::factory()->forMk($this->induk)->forKurikulum($kurLain)->create();

    $gagal = false;

    try {
        Livewire::test(ListMkUnits::class)
            ->callTableAction('aturKoordinator', $unitLain, ['koordinator' => $this->dosenB->id]);
    } catch (Throwable) {
        $gagal = true;
    }

    expect($gagal)->toBeTrue();

    expect($unitLain->fresh()->mk_id)->toBe($this->induk->id)
        ->and($this->induk->salinans()->count())->toBe(0);
});

it('field mk_id pada edit penawaran terkunci', function () {
    Livewire::test(EditMkUnit::class, ['record' => $this->mkUnit->getRouteKey()])
        ->assertFormFieldIsDisabled('mk_id');
});
