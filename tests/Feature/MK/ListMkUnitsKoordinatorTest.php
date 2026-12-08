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

it('baris koordinator menulis nama berteks biru dan belum ada berteks merah', function () {
    Livewire::test(ListMkUnits::class)
        ->assertSee('Koordinator: belum ada')
        ->assertSeeHtml('silogy-teks-galat');

    $this->induk->update(['koordinator_mk_id' => $this->dosenA->id]);

    Livewire::test(ListMkUnits::class)
        ->assertSee('Koordinator: '.$this->dosenA->full_name)
        ->assertSeeHtml('silogy-aksen-biru');
});

it('segitiga membuka dan menutup akordeon berisi pilihan dosen', function () {
    Livewire::test(ListMkUnits::class)
        ->assertSet('koordinatorTerbukaId', null)
        ->call('toggleKoordinator', $this->mkUnit->id)
        ->assertSet('koordinatorTerbukaId', $this->mkUnit->id)
        ->assertSee('Koordinator bawaan')
        ->call('toggleKoordinator', $this->mkUnit->id)
        ->assertSet('koordinatorTerbukaId', null);
});

it('pilihan pertama pada mk induk meminta konfirmasi dan belum menyimpan', function () {
    Livewire::test(ListMkUnits::class)
        ->call('pilihKoordinator', $this->mkUnit->id, $this->dosenB->id)
        ->assertActionMounted('konfirmasiSalinan');

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and($this->induk->salinans()->count())->toBe(0);
});

it('konfirmasi membuat salinan dengan koordinator pilihan', function () {
    Livewire::test(ListMkUnits::class)
        ->callAction('konfirmasiSalinan', arguments: [
            'mkUnitId' => $this->mkUnit->id,
            'koordinatorId' => $this->dosenB->id,
        ])
        ->assertNotified();

    $salinan = $this->mkUnit->fresh()->mk;

    expect($salinan->mk_induk_id)->toBe($this->induk->id)
        ->and($salinan->koordinator_mk_id)->toBe($this->dosenB->id);
});

it('mengganti koordinator pada salinan langsung tersimpan tanpa konfirmasi', function () {
    $salinan = app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    Livewire::test(ListMkUnits::class)
        ->call('pilihKoordinator', $this->mkUnit->id, $this->dosenA->id)
        ->assertActionNotMounted('konfirmasiSalinan');

    expect($salinan->fresh()->koordinator_mk_id)->toBe($this->dosenA->id);
});

it('mk milik prodi sendiri langsung tersimpan tanpa konfirmasi', function () {
    $mkProdi = Mk::factory()->forKurikulum($this->kurProdi)->create(['koordinator_mk_id' => null]);
    $unitProdi = MkUnit::factory()->forMk($mkProdi)->forKurikulum($this->kurProdi)->create();

    Livewire::test(ListMkUnits::class)
        ->call('pilihKoordinator', $unitProdi->id, $this->dosenB->id)
        ->assertActionNotMounted('konfirmasiSalinan');

    expect($mkProdi->fresh()->koordinator_mk_id)->toBe($this->dosenB->id)
        ->and($unitProdi->fresh()->mk_id)->toBe($mkProdi->id);
});

it('pilihan bawaan mengembalikan penawaran ke induk', function () {
    $salinan = app(PenunjukanKoordinatorMkService::class)->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    Livewire::test(ListMkUnits::class)->call('pilihKoordinator', $this->mkUnit->id, 'bawaan');

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and(Mk::query()->find($salinan->id))->toBeNull();
});

it('penawaran berkelas menolak pengalihan dengan notifikasi dan data utuh', function () {
    tambahKelasUnit($this->mkUnit);

    Livewire::test(ListMkUnits::class)
        ->callAction('konfirmasiSalinan', arguments: [
            'mkUnitId' => $this->mkUnit->id,
            'koordinatorId' => $this->dosenB->id,
        ])
        ->assertNotified();

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and($this->induk->salinans()->count())->toBe(0);
});

it('memanggil method untuk penawaran prodi lain ditolak dan tidak mengubah data', function () {
    $prodiLain = AcademicUnit::factory()->studyProgram($this->fakultas)->create();
    $kurLain = Kurikulum::query()->create(['academic_unit_id' => $prodiLain->id, 'nama' => 'Kur Lain', 'tahun' => 2026, 'is_active' => true]);
    $unitLain = MkUnit::factory()->forMk($this->induk)->forKurikulum($kurLain)->create();

    Livewire::test(ListMkUnits::class)
        ->call('pilihKoordinator', $unitLain->id, $this->dosenB->id)
        ->assertForbidden();

    expect($unitLain->fresh()->mk_id)->toBe($this->induk->id)
        ->and($this->induk->salinans()->count())->toBe(0);
});

it('reset data kelas menghapus kelas setelah konfirmasi dan hanya muncul bila ada kelas', function () {
    Livewire::test(ListMkUnits::class)
        ->call('toggleKoordinator', $this->mkUnit->id)
        ->assertDontSee('Reset data kelas');

    tambahKelasUnit($this->mkUnit);

    Livewire::test(ListMkUnits::class)
        ->call('toggleKoordinator', $this->mkUnit->id)
        ->assertSee('Reset data kelas')
        ->callAction('resetDataKelas', arguments: ['mkUnitId' => $this->mkUnit->id])
        ->assertNotified();

    expect(KelasMk::query()->where('mk_unit_id', $this->mkUnit->id)->count())->toBe(0);
});

it('field mk_id pada edit penawaran terkunci', function () {
    Livewire::test(EditMkUnit::class, ['record' => $this->mkUnit->getRouteKey()])
        ->assertFormFieldIsDisabled('mk_id');
});
