<?php

namespace App\Modules\MK\Models;

use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kelas\Models\KelasMk;
use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Services\MkUnitResetService;
use App\Modules\Simulasi\Models\Concerns\BerRanahSimulasi;
use App\Support\Concerns\LogsSilogyActivity;
use Database\Factories\MkUnitFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @use HasFactory<MkUnitFactory>
 */
#[UseFactory(MkUnitFactory::class)]
class MkUnit extends Model
{
    use BerRanahSimulasi;

    public const RANAH_MODE = 'unit';

    public const RANAH_KOLOM = 'academic_unit_id';

    /** @use HasFactory<MkUnitFactory> */
    use HasFactory, HasUuids, LogsSilogyActivity;

    protected $table = 'mk_units';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Relasi (kelas, nilai, hasil kalkulasi) ikut terhapus lewat cascade DB;
        // agregat CPL per unit tidak bertaut FK, jadi dibersihkan di sini.
        static::deleting(fn (self $mkUnit) => app(MkUnitResetService::class)->catatSebelumHapus($mkUnit));
        static::deleted(fn (self $mkUnit) => app(MkUnitResetService::class)->selesaikanSetelahHapus($mkUnit));
    }

    protected function casts(): array
    {
        return [
            'semester_ke' => 'integer',
            'is_active' => 'boolean',
            'koordinator_ditetapkan_pada' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Mk, $this>
     */
    public function mk(): BelongsTo
    {
        return $this->belongsTo(Mk::class);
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
     * @return HasMany<KelasMk, $this>
     */
    public function kelasMks(): HasMany
    {
        return $this->hasMany(KelasMk::class);
    }
}
