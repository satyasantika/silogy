<?php

use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kelas\Support\PesertaKelasRekonsiliasi;
use App\Modules\Mahasiswa\Models\Mahasiswa;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Models\MkUnit;
use App\Modules\Penilaian\Services\PenilaianMatrixService;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\SemesterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('urutan peserta kelas mengikuti urutan daftar sumber, bukan alfabet', function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(SemesterSeeder::class);

    $prodi = AcademicUnit::query()->where('type', 'study_program')->firstOrFail();
    $mk = Mk::factory()->create(['academic_unit_id' => $prodi->id]);
    $mkUnit = MkUnit::factory()->forMk($mk)->forAcademicUnit($prodi)->create();
    $kelas = KelasMk::query()->create([
        'mk_unit_id' => $mkUnit->id,
        'semester_id' => Semester::query()->where('status_aktif', true)->firstOrFail()->id,
        'kode_kelas' => 'A',
    ]);

    $zaki = Mahasiswa::factory()->create(['academic_unit_id' => $prodi->id, 'nama' => 'Zaki']);
    $budi = Mahasiswa::factory()->create(['academic_unit_id' => $prodi->id, 'nama' => 'Budi']);
    $adi = Mahasiswa::factory()->create(['academic_unit_id' => $prodi->id, 'nama' => 'Adi']);

    PesertaKelasRekonsiliasi::terapkan($kelas, [$zaki->id, $budi->id, $adi->id]);

    $urut = fn (): array => array_column(app(PenilaianMatrixService::class)->barisUntukKelas($kelas), 'nama');

    expect($urut())->toBe(['Zaki', 'Budi', 'Adi']);

    // Impor ulang dengan urutan baru memperbarui urutan; mahasiswa manual menyusul di akhir.
    $eko = Mahasiswa::factory()->create(['academic_unit_id' => $prodi->id, 'nama' => 'Eko']);
    $kelas->mahasiswas()->attach($eko->id);
    PesertaKelasRekonsiliasi::terapkan($kelas, [$adi->id, $zaki->id, $budi->id, $eko->id]);

    expect($urut())->toBe(['Adi', 'Zaki', 'Budi', 'Eko']);
});
