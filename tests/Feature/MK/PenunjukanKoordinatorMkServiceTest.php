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
use App\Modules\MK\Exceptions\PemetaanSalinanDipakai;
use App\Modules\MK\Exceptions\PenunjukanKoordinatorDitolak;
use App\Modules\MK\Models\Cpmk;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkCpmk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\MK\Services\KoordinatorMkRoleSync;
use App\Modules\MK\Services\MkUnitTarikKontrakService;
use App\Modules\MK\Services\PenunjukanKoordinatorMkService;
use App\Modules\Penilaian\Models\Evaluasi;
use App\Modules\Penilaian\Services\PenilaianDosenService;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SemesterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

function punyaRoleKoordinator(User $user): bool
{
    return $user->fresh()->hasRole(KoordinatorMkRoleSync::ROLE);
}

beforeEach(function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(SemesterSeeder::class);

    $this->prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $this->fakultas = AcademicUnit::query()->where('type', 'faculty')->firstOrFail();
    $this->dosenA = User::query()->where('username', 'dosenfak')->firstOrFail();
    $this->dosenB = User::query()->where('username', 'dosen')->firstOrFail();
    $this->dosenC = User::query()->where('username', 'dosenjur')->firstOrFail();

    $this->kurFak = Kurikulum::query()->create([
        'academic_unit_id' => $this->fakultas->id, 'nama' => 'Kur Fak', 'tahun' => 2026, 'is_active' => true,
    ]);
    $this->kurProdi = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi', 'tahun' => 2026, 'is_active' => true,
    ]);

    $this->induk = Mk::factory()->forKurikulum($this->kurFak)->create([
        'nama' => 'Pendidikan Pancasila', 'koordinator_mk_id' => $this->dosenA->id,
    ]);
    $this->mkUnit = MkUnit::factory()->forMk($this->induk)->forKurikulum($this->kurProdi)->create();
    $this->layanan = app(PenunjukanKoordinatorMkService::class);
    $this->actingAs(User::query()->where('username', 'timkur')->firstOrFail());
});

function tambahKelas(MkUnit $mkUnit): KelasMk
{
    return KelasMk::query()->create([
        'mk_unit_id' => $mkUnit->id,
        'semester_id' => Semester::query()->where('status_aktif', true)->firstOrFail()->id,
        'kode_kelas' => 'A',
    ]);
}

it('tunjuk sendiri membuat salinan dan mengalihkan penawaran', function () {
    Cpmk::factory()->create(['mk_id' => $this->induk->id]);

    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    expect($this->mkUnit->fresh()->mk_id)->toBe($salinan->id)
        ->and($salinan->id)->not->toBe($this->induk->id)
        ->and($salinan->mk_induk_id)->toBe($this->induk->id)
        ->and($salinan->koordinator_mk_id)->toBe($this->dosenB->id)
        ->and($salinan->academic_unit_id)->toBe($this->induk->academic_unit_id)
        ->and($salinan->kurikulum_id)->toBe($this->kurFak->id)
        ->and($this->mkUnit->fresh()->academic_unit_id)->toBe($this->prodi->id)
        ->and($this->mkUnit->fresh()->kurikulum_id)->toBe($this->kurProdi->id)
        ->and($salinan->state)->toBe('draft')
        ->and($salinan->nama)->toBe('Pendidikan Pancasila')
        ->and($salinan->sks)->toBe($this->induk->sks)
        ->and($salinan->jenis)->toBe($this->induk->jenis)
        ->and($salinan->cpmks()->count())->toBe(0)
        ->and($this->induk->fresh()->koordinator_mk_id)->toBe($this->dosenA->id)
        ->and($this->induk->cpmks()->count())->toBe(1)
        ->and(punyaRoleKoordinator($this->dosenB))->toBeTrue();
});

it('tunjuk sendiri pada penawaran yang sudah memakai salinan hanya mengganti koordinator', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    tambahKelas($this->mkUnit);
    $jumlahMk = Mk::query()->count();

    $hasil = $this->layanan->tunjukSendiri($this->mkUnit->fresh(), $this->dosenC->id);

    expect($hasil->id)->toBe($salinan->id)
        ->and(Mk::query()->count())->toBe($jumlahMk)
        ->and($this->mkUnit->fresh()->mk_id)->toBe($salinan->id)
        ->and($salinan->fresh()->koordinator_mk_id)->toBe($this->dosenC->id);
});

it('tunjuk sendiri pada mk milik prodi sendiri tidak membuat salinan', function () {
    $mkProdi = Mk::factory()->forKurikulum($this->kurProdi)->create(['koordinator_mk_id' => null]);
    $unitProdi = MkUnit::factory()->forMk($mkProdi)->forKurikulum($this->kurProdi)->create();
    $jumlahMk = Mk::query()->count();

    $hasil = $this->layanan->tunjukSendiri($unitProdi, $this->dosenB->id);

    expect($hasil->id)->toBe($mkProdi->id)
        ->and(Mk::query()->count())->toBe($jumlahMk)
        ->and($unitProdi->fresh()->mk_id)->toBe($mkProdi->id)
        ->and($mkProdi->fresh()->koordinator_mk_id)->toBe($this->dosenB->id);
});

it('pakaiBawaan mengembalikan penawaran ke induk dan menghapus salinan beserta CPMK-nya', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $cpmk = Cpmk::factory()->create(['mk_id' => $salinan->id]);

    $this->layanan->pakaiBawaan($this->mkUnit->fresh());

    expect(Mk::query()->find($salinan->id))->toBeNull()
        ->and(Cpmk::query()->find($cpmk->id))->toBeNull()
        ->and($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and(MkUnit::query()->find($this->mkUnit->id))->not->toBeNull();
});

it('pakaiBawaan pada penawaran bawaan tidak mengubah apa pun', function () {
    $jumlahMk = Mk::query()->count();

    $this->layanan->pakaiBawaan($this->mkUnit);

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and(Mk::query()->count())->toBe($jumlahMk);
});

it('membuat salinan ditolak bila penawaran punya kelas', function () {
    tambahKelas($this->mkUnit);

    expect(fn () => $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id))
        ->toThrow(PenunjukanKoordinatorDitolak::class);

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and($this->induk->salinans()->count())->toBe(0);
});

it('reset ke bawaan ditolak bila penawaran punya kelas', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    tambahKelas($this->mkUnit);

    expect(fn () => $this->layanan->pakaiBawaan($this->mkUnit->fresh()))
        ->toThrow(PenunjukanKoordinatorDitolak::class);

    expect($this->mkUnit->fresh()->mk_id)->toBe($salinan->id)
        ->and(Mk::query()->find($salinan->id))->not->toBeNull();
});

it('reset ditolak bila prodi sudah punya penawaran lain ke mk induk yang sama', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    MkUnit::factory()->forMk($this->induk)->forKurikulum($this->kurProdi)->create();

    expect(fn () => $this->layanan->pakaiBawaan($this->mkUnit->fresh()))
        ->toThrow(PenunjukanKoordinatorDitolak::class);

    expect(Mk::query()->find($salinan->id))->not->toBeNull()
        ->and($this->mkUnit->fresh()->mk_id)->toBe($salinan->id);
});

it('role koordinator dicabut dari koordinator salinan setelah reset bila tak ada penugasan lain', function () {
    $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    expect(punyaRoleKoordinator($this->dosenB))->toBeTrue();

    $this->layanan->pakaiBawaan($this->mkUnit->fresh());

    expect(punyaRoleKoordinator($this->dosenB))->toBeFalse();
});

it('role koordinator tetap ada bila koordinator salinan masih koordinator mk lain', function () {
    Mk::factory()->forKurikulum($this->kurProdi)->create(['koordinator_mk_id' => $this->dosenB->id]);
    $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    $this->layanan->pakaiBawaan($this->mkUnit->fresh());

    expect(punyaRoleKoordinator($this->dosenB))->toBeTrue();
});

it('setiap tindakan tercatat di log aktivitas', function () {
    $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $this->layanan->pakaiBawaan($this->mkUnit->fresh());

    expect(Activity::query()->where('description', 'tunjuk koordinator MK sendiri')->count())->toBe(1)
        ->and(Activity::query()->where('description', 'kembali ke koordinator MK bawaan')->count())->toBe(1);
});

it('reset ditolak bila salinan masih dipakai penawaran lain, supaya cascade tidak menghapusnya', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $kurLain = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi 2', 'tahun' => 2027, 'is_active' => true,
    ]);
    $unitLain = MkUnit::factory()->forMk($salinan)->forKurikulum($kurLain)->create();

    expect(fn () => $this->layanan->pakaiBawaan($this->mkUnit->fresh()))
        ->toThrow(PenunjukanKoordinatorDitolak::class);

    expect(Mk::query()->find($salinan->id))->not->toBeNull()
        ->and(MkUnit::query()->find($unitLain->id))->not->toBeNull()
        ->and($this->mkUnit->fresh()->mk_id)->toBe($salinan->id);
});

it('reset berhasil walau prodi menawarkan mk induk yang sama di kurikulum lain', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $kurLain = Kurikulum::query()->create([
        'academic_unit_id' => $this->prodi->id, 'nama' => 'Kur Prodi 2', 'tahun' => 2027, 'is_active' => true,
    ]);
    MkUnit::factory()->forMk($this->induk)->forKurikulum($kurLain)->create();

    $this->layanan->pakaiBawaan($this->mkUnit->fresh());

    expect($this->mkUnit->fresh()->mk_id)->toBe($this->induk->id)
        ->and(Mk::query()->find($salinan->id))->toBeNull();
});

it('akanMembuatSalinan hanya benar untuk mk milik unit lain yang belum disalin', function () {
    expect($this->layanan->akanMembuatSalinan($this->mkUnit))->toBeTrue();

    $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    expect($this->layanan->akanMembuatSalinan($this->mkUnit->fresh()))->toBeFalse();

    $mkProdi = Mk::factory()->forKurikulum($this->kurProdi)->create();
    $unitProdi = MkUnit::factory()->forMk($mkProdi)->forKurikulum($this->kurProdi)->create();
    expect($this->layanan->akanMembuatSalinan($unitProdi))->toBeFalse();
});

it('salinan mewarisi pemetaan CPL-MK induk dengan bobot yang sama', function () {
    $cpl = Cpl::factory()->forKurikulum($this->kurFak)->create();
    $bok = Bok::factory()->forKurikulum($this->kurFak)->create();
    $cplBok = CplBok::query()->create(['cpl_id' => $cpl->id, 'bok_id' => $bok->id, 'bobot' => 100]);
    CplMk::query()->create(['cpl_bok_id' => $cplBok->id, 'mk_id' => $this->induk->id, 'bobot' => 100]);

    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    $warisan = CplMk::query()->where('mk_id', $salinan->id)->get();

    expect($warisan)->toHaveCount(1)
        ->and($warisan->first()->cpl_bok_id)->toBe($cplBok->id)
        ->and((float) $warisan->first()->bobot)->toBe(100.0)
        ->and(CplMk::query()->where('mk_id', $this->induk->id)->count())->toBe(1);
});

it('tarik data ditahan sampai tim kurikulum menetapkan koordinator, lalu dibuka oleh pilihan sendiri maupun bawaan', function () {
    expect($this->layanan->perluKeputusanKoordinator($this->mkUnit))->toBeTrue()
        ->and($this->layanan->penghalangTarikData($this->mkUnit))->toContain('belum ditetapkan Tim Kurikulum');

    $this->layanan->pakaiBawaan($this->mkUnit);

    expect($this->layanan->penghalangTarikData($this->mkUnit->fresh()))->toBeNull();

    $unitLain = MkUnit::factory()->forMk(Mk::factory()->forKurikulum($this->kurFak)->create())->forKurikulum($this->kurProdi)->create();

    $this->layanan->tunjukSendiri($unitLain, $this->dosenB->id);

    expect($this->layanan->penghalangTarikData($unitLain->fresh()))->toBeNull();
});

it('mk milik unit penawaran sendiri tidak ditahan', function () {
    $mkProdi = Mk::factory()->forKurikulum($this->kurProdi)->create();
    $unit = MkUnit::factory()->forMk($mkProdi)->forKurikulum($this->kurProdi)->create();

    expect($this->layanan->penghalangTarikData($unit))->toBeNull();
});

it('pesan penolakan karena kelas merinci jumlah kelas, mahasiswa, dan nilai', function () {
    tambahKelas($this->mkUnit);

    expect(fn () => $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id))
        ->toThrow(PenunjukanKoordinatorDitolak::class, '1 kelas, 0 mahasiswa, 0 nilai');
});

it('tarik kontrak sintesys ditolak dengan notifikasi informatif sebelum koordinator ditetapkan', function () {
    $semester = Semester::query()->where('status_aktif', true)->firstOrFail();

    $hasil = app(MkUnitTarikKontrakService::class)->tarik($this->mkUnit, $semester, [['kelas' => 'A']]);

    expect($hasil['status'])->toBe('validasi')
        ->and($hasil['judul'])->toContain('koordinator MK belum ditetapkan')
        ->and($hasil['pesan'])->toContain('Atur koordinator')
        ->and(KelasMk::query()->count())->toBe(0);
});

it('migrasi memulihkan cakupan salinan lama dari prodi ke unit asal', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $salinan->forceFill(['academic_unit_id' => $this->prodi->id, 'kurikulum_id' => $this->kurProdi->id])->save();

    (require database_path('migrations/2026_12_10_000002_pulihkan_cakupan_salinan_mk_ke_unit_asal.php'))->up();

    expect($salinan->fresh()->academic_unit_id)->toBe($this->induk->academic_unit_id)
        ->and($salinan->fresh()->kurikulum_id)->toBe($this->kurFak->id)
        ->and($this->mkUnit->fresh()->mk_id)->toBe($salinan->id);
});

function pemetaanInduk(object $uji, string $kode = 'CPL-X', float $bobot = 100): CplMk
{
    $cpl = Cpl::factory()->forKurikulum($uji->kurFak)->create(['kode' => $kode]);
    $bok = Bok::factory()->forKurikulum($uji->kurFak)->create();
    $cplBok = CplBok::query()->create(['cpl_id' => $cpl->id, 'bok_id' => $bok->id, 'bobot' => 100]);

    return CplMk::query()->create(['cpl_bok_id' => $cplBok->id, 'mk_id' => $uji->induk->id, 'bobot' => $bobot]);
}

it('perubahan pemetaan induk mengalir ke salinan: tambah, ubah bobot, lalu lepas', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    $baris = pemetaanInduk($this, 'CPL-A', 60);
    $salinanBaris = fn () => CplMk::query()->where('mk_id', $salinan->id)->where('cpl_bok_id', $baris->cpl_bok_id)->first();

    expect((float) $salinanBaris()->bobot)->toBe(60.0);

    $baris->update(['bobot' => 40]);

    expect((float) $salinanBaris()->bobot)->toBe(40.0);

    $baris->delete();

    expect($salinanBaris())->toBeNull();
});

it('induk tidak boleh melepas pemetaan yang sudah dipakai salinan untuk memetakan cpmk', function () {
    $baris = pemetaanInduk($this, 'CPL-B');
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $barisSalinan = CplMk::query()->where('mk_id', $salinan->id)->where('cpl_bok_id', $baris->cpl_bok_id)->firstOrFail();
    $cpmk = Cpmk::query()->create(['mk_id' => $salinan->id, 'kode' => 'CPMK-1', 'deskripsi' => 'x']);
    MkCpmk::query()->create(['cpl_mk_id' => $barisSalinan->id, 'cpmk_id' => $cpmk->id, 'bobot' => 100]);

    expect(fn () => $baris->delete())->toThrow(PemetaanSalinanDipakai::class, 'CPL-B');

    expect(CplMk::query()->whereKey($baris->id)->exists())->toBeTrue()
        ->and(CplMk::query()->whereKey($barisSalinan->id)->exists())->toBeTrue();
});

it('perubahan pada pemetaan salinan sendiri tidak mengubah induk', function () {
    $baris = pemetaanInduk($this, 'CPL-C', 70);
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    CplMk::query()->where('mk_id', $salinan->id)->firstOrFail()->update(['bobot' => 10]);

    expect((float) $baris->fresh()->bobot)->toBe(70.0);
});

it('perintah sinkron melaporkan selisih lalu menyamakannya dengan --terapkan', function () {
    $baris = pemetaanInduk($this, 'CPL-D', 100);
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    CplMk::query()->where('mk_id', $salinan->id)->delete();

    $this->artisan('mk:sinkron-pemetaan-salinan')->assertSuccessful();
    expect(CplMk::query()->where('mk_id', $salinan->id)->count())->toBe(0);

    $this->artisan('mk:sinkron-pemetaan-salinan', ['--terapkan' => true])->assertSuccessful();
    expect(CplMk::query()->where('mk_id', $salinan->id)->where('cpl_bok_id', $baris->cpl_bok_id)->count())->toBe(1);
});

it('migrasi sinkron menyamakan pemetaan salinan lama dan membiarkan yang sudah dipakai cpmk', function () {
    $barisA = pemetaanInduk($this, 'CPL-M1', 60);
    $barisB = pemetaanInduk($this, 'CPL-M2', 40);
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);

    // Simulasi data lama yang menyimpang: A bobotnya beda, B hilang, ada pemetaan lebih (C dipakai CPMK, D tidak).
    CplMk::query()->where('mk_id', $salinan->id)->where('cpl_bok_id', $barisA->cpl_bok_id)->update(['bobot' => 10]);
    CplMk::query()->where('mk_id', $salinan->id)->where('cpl_bok_id', $barisB->cpl_bok_id)->delete();

    $lebih = fn (string $kode) => CplMk::query()->create([
        'mk_id' => $salinan->id,
        'cpl_bok_id' => CplBok::query()->create([
            'cpl_id' => Cpl::factory()->forKurikulum($this->kurFak)->create(['kode' => $kode])->id,
            'bok_id' => Bok::factory()->forKurikulum($this->kurFak)->create()->id,
            'bobot' => 100,
        ])->id,
        'bobot' => 5,
    ]);
    $dipakai = $lebih('CPL-M3');
    $bebas = $lebih('CPL-M4');
    MkCpmk::query()->create([
        'cpl_mk_id' => $dipakai->id,
        'cpmk_id' => Cpmk::query()->create(['mk_id' => $salinan->id, 'kode' => 'CPMK-M', 'deskripsi' => 'x'])->id,
        'bobot' => 100,
    ]);

    $jalankan = fn () => (require database_path('migrations/2026_12_10_000003_sinkronkan_pemetaan_cpl_salinan_mk.php'))->up();
    $jalankan();
    $jalankan();

    $bobot = fn ($cplBokId) => CplMk::query()->where('mk_id', $salinan->id)->where('cpl_bok_id', $cplBokId)->value('bobot');

    expect((float) $bobot($barisA->cpl_bok_id))->toBe(60.0)
        ->and((float) $bobot($barisB->cpl_bok_id))->toBe(40.0)
        ->and(CplMk::query()->whereKey($dipakai->id)->exists())->toBeTrue()
        ->and(CplMk::query()->whereKey($bebas->id)->exists())->toBeFalse()
        ->and(CplMk::query()->where('mk_id', $salinan->id)->count())->toBe(3);
});

it('kelas pada salinan menyebut kendala asesmen yang spesifik, bukan sekadar menunggu', function () {
    $salinan = $this->layanan->tunjukSendiri($this->mkUnit, $this->dosenB->id);
    $kelas = tambahKelas($this->mkUnit->fresh());
    $kelas->update(['dosen_pengampu_id' => $this->dosenC->id]);

    expect($kelas->fresh()->kendalaPenugasan())
        ->toContain('Belum ada asesmen')
        ->toContain('salinan prodi');

    $evaluasi = Evaluasi::query()->firstOrCreate(['kode' => 'uts'], ['nama' => 'UTS']);
    komponenUntukSemester($salinan->id, $kelas->semester_id, ['evaluasi_id' => $evaluasi->id, 'nama' => 'UTS', 'bobot' => 60]);

    expect($kelas->fresh()->kendalaPenugasan())->toContain('60')->toContain('harus 100%');

    $baris = PenilaianDosenService::barisKelasUntukUnit($this->prodi, $this->dosenC, $kelas->semester_id);

    expect($baris->first()['asesmen_siap'])->toBeFalse()
        ->and($baris->first()['kendala'])->toContain('harus 100%');
});
