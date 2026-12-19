<?php

namespace App\Modules\Kelas\Models;

use App\Models\User;
use App\Modules\Kalender\Models\Semester;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\Mahasiswa\Models\Mahasiswa;
use App\Modules\MK\Models\MkUnit;
use App\Modules\Penilaian\Models\KomponenPenilaian;
use App\Modules\Penilaian\Models\ValidasiNilaiKelas;
use App\Modules\Simulasi\Models\Concerns\BerRanahSimulasi;
use App\Modules\Simulasi\Support\RanahSimulasiScope;
use App\Support\Concerns\LogsSilogyActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class KelasMk extends Model
{
    use BerRanahSimulasi;

    public const RANAH_MODE = 'mk_unit';

    public const RANAH_KOLOM = 'mk_unit_id';

    use HasUuids, LogsSilogyActivity;

    protected $table = 'kelas_mk';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'kapasitas' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<MkUnit, $this>
     */
    public function mkUnit(): BelongsTo
    {
        return $this->belongsTo(MkUnit::class);
    }

    /** Validasi nilai wajib bila kurikulum kelas ada dan switch-nya aktif. */
    public function validasiDiwajibkan(): bool
    {
        // Dibaca tanpa scope ranah simulasi: data yang tersembunyi dari ranah
        // aktif tidak boleh membuat gerbang cetak terbuka (fail-open).
        $kurikulumId = MkUnit::withoutGlobalScope(RanahSimulasiScope::class)
            ->whereKey($this->mk_unit_id)->value('kurikulum_id');

        if ($kurikulumId === null) {
            return false;
        }

        return (bool) Kurikulum::withoutGlobalScope(RanahSimulasiScope::class)
            ->whereKey($kurikulumId)->value('validasi_nilai_aktif');
    }

    /**
     * @return BelongsTo<Semester, $this>
     */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function dosenPengampu(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dosen_pengampu_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function koordinatorMk(): BelongsTo
    {
        return $this->belongsTo(User::class, 'koordinator_mk_id');
    }

    /**
     * @return HasMany<KelasMkMahasiswa, $this>
     */
    public function kelasMkMahasiswas(): HasMany
    {
        return $this->hasMany(KelasMkMahasiswa::class);
    }

    /**
     * Penugasan dianggap selesai ketika koordinator MK sudah menyusun
     * komponen penilaian dengan total bobot 100% dan setiap komponen
     * terpetakan ke minimal satu Sub-CPMK — prasyarat dosen menilai.
     */
    public function penugasanSelesai(): bool
    {
        return $this->kendalaPenugasan() === null;
    }

    /**
     * Alasan asesmen kelas ini belum siap dinilai, atau null bila sudah siap.
     * Disebut spesifik (MK, semester, angka) supaya dosen dan koordinator tahu
     * apa yang masih kurang, bukan sekadar "menunggu".
     */
    public function kendalaPenugasan(): ?string
    {
        $this->loadMissing(['mkUnit.mk', 'semester']);

        $mk = $this->mkUnit?->mk;

        if ($mk === null) {
            return 'Penawaran kelas ini belum terhubung ke mata kuliah.';
        }

        $semesterId = (string) $this->semester_id;
        $semesterKode = (string) ($this->semester->kode ?? '—');
        $namaMk = $mk->nama.($mk->adalahSalinan() ? ' (salinan prodi)' : '');

        // Bobot maupun pemetaan Sub-CPMK disaring per semester: satu Asesmen
        // boleh dipakai ulang di semester lain dengan bobot dan pemetaan
        // berbeda, jadi menghitung lintas semester akan salah.
        $komponens = KomponenPenilaian::query()
            ->where('mk_id', $mk->id)
            ->untukSemester($semesterId)
            ->withCount([
                'subcpmkKomponens' => fn ($query) => $query->where('semester_id', $semesterId),
            ])
            ->get();

        if ($komponens->isEmpty()) {
            return "Belum ada asesmen untuk {$namaMk} pada semester {$semesterKode}. "
                .'Koordinator menyusun asesmen pada MK dan semester ini.';
        }

        $totalBobot = $komponens->sum(
            fn (KomponenPenilaian $komponen): float => $komponen->bobotUntukSemester($semesterId),
        );

        // Toleransi kecil, bukan perbandingan float ketat: sum() atas nilai
        // decimal:2 lewat operator + PHP bisa menghasilkan double seperti
        // 99.99999999999998 walau totalnya genuinely 100.00, sehingga
        // rencana yang sebenarnya sudah selesai bisa salah terblokir.
        if (abs((float) $totalBobot - 100.0) > 0.005) {
            return 'Total bobot asesmen '.rtrim(rtrim(number_format((float) $totalBobot, 2, ',', ''), '0'), ',')
                ."% pada semester {$semesterKode} (harus 100%).";
        }

        $belumDipetakan = $komponens
            ->filter(fn ($komponen): bool => $komponen->subcpmk_komponens_count === 0)
            ->map(fn (KomponenPenilaian $komponen): string => (string) ($komponen->kode ?: $komponen->nama))
            ->values();

        if ($belumDipetakan->isNotEmpty()) {
            return 'Asesmen belum dipetakan ke Sub-CPMK pada semester '.$semesterKode.': '
                .$belumDipetakan->implode(', ').'.';
        }

        return null;
    }

    /**
     * @return BelongsToMany<Mahasiswa, $this, KelasMkMahasiswa>
     */
    public function mahasiswas(): BelongsToMany
    {
        return $this->belongsToMany(Mahasiswa::class, 'kelas_mk_mahasiswa')
            ->using(KelasMkMahasiswa::class)
            ->withPivot(['nilai_angka', 'nilai_huruf', 'urutan'])
            ->withTimestamps();
    }

    /**
     * @return HasOne<ValidasiNilaiKelas, $this>
     */
    public function validasiNilai(): HasOne
    {
        return $this->hasOne(ValidasiNilaiKelas::class);
    }
}
