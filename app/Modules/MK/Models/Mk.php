<?php

namespace App\Modules\MK\Models;

use App\Models\User;
use App\Modules\CPL\Models\CplMk;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Services\MkUnitResetService;
use App\Modules\Simulasi\Models\Concerns\BerRanahSimulasi;
use App\Support\Concerns\LogsSilogyActivity;
use Database\Factories\MkFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @use HasFactory<MkFactory>
 *
 * @property-read int $total_sks
 */
#[UseFactory(MkFactory::class)]
class Mk extends Model
{
    use BerRanahSimulasi;

    public const RANAH_MODE = 'unit';

    public const RANAH_KOLOM = 'academic_unit_id';

    /** @use HasFactory<MkFactory> */
    use HasFactory, HasUuids, LogsSilogyActivity;

    protected $table = 'mk';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Penawaran, CPMK, komponen asesmen, pemetaan, dan seluruh kontrak
        // kelas + nilai ikut terhapus lewat cascade DB; agregat CPL per unit
        // tidak bertaut FK, jadi dibangun ulang di sini.
        static::deleting(fn (self $mk) => app(MkUnitResetService::class)->catatSebelumHapusMk($mk));
        static::deleted(fn (self $mk) => app(MkUnitResetService::class)->selesaikanSetelahHapusMk($mk));
    }

    protected function casts(): array
    {
        return [
            'sks' => 'integer',
            'sks_teori' => 'integer',
            'sks_praktik' => 'integer',
            'sks_lapangan' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return Attribute<int, never>
     */
    protected function totalSks(): Attribute
    {
        return Attribute::get(
            fn (): int => (int) $this->sks_teori + (int) $this->sks_praktik + (int) $this->sks_lapangan,
        );
    }

    /**
     * @return BelongsTo<Kurikulum, $this>
     */
    public function kurikulum(): BelongsTo
    {
        return $this->belongsTo(Kurikulum::class);
    }

    /**
     * @return BelongsTo<AcademicUnit, $this>
     */
    public function academicUnit(): BelongsTo
    {
        return $this->belongsTo(AcademicUnit::class);
    }

    /**
     * Koordinator MK ditetapkan tim kurikulum pemilik MK; menjadi default
     * koordinator saat kelas MK dibuat.
     *
     * @return BelongsTo<User, $this>
     */
    public function koordinatorMk(): BelongsTo
    {
        return $this->belongsTo(User::class, 'koordinator_mk_id');
    }

    /**
     * MK asal bila baris ini salinan milik prodi (dibuat saat prodi menunjuk
     * koordinator sendiri pada penawaran).
     *
     * @return BelongsTo<Mk, $this>
     */
    public function mkInduk(): BelongsTo
    {
        return $this->belongsTo(self::class, 'mk_induk_id');
    }

    /**
     * @return HasMany<Mk, $this>
     */
    public function salinans(): HasMany
    {
        return $this->hasMany(self::class, 'mk_induk_id');
    }

    public function adalahSalinan(): bool
    {
        return filled($this->mk_induk_id);
    }

    /**
     * @return HasMany<MkUnit, $this>
     */
    public function mkUnits(): HasMany
    {
        return $this->hasMany(MkUnit::class);
    }

    /**
     * @return HasMany<Cpmk, $this>
     */
    public function cpmks(): HasMany
    {
        return $this->hasMany(Cpmk::class);
    }

    /**
     * @return HasManyThrough<MkCpmk, Cpmk, $this>
     */
    public function mkCpmks(): HasManyThrough
    {
        return $this->hasManyThrough(MkCpmk::class, Cpmk::class);
    }

    /**
     * @return HasMany<CplMk, $this>
     */
    public function cplMks(): HasMany
    {
        return $this->hasMany(CplMk::class);
    }

    public function belumDiinteraksikan(): bool
    {
        return ! $this->mkUnits()->exists()
            && ! $this->cpmks()->exists()
            && ! $this->cplMks()->exists();
    }
}
