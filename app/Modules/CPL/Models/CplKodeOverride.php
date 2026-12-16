<?php

namespace App\Modules\CPL\Models;

use App\Modules\CPL\Support\KodeCpl;
use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Simulasi\Models\Concerns\BerRanahSimulasi;
use App\Support\Concerns\LogsSilogyActivity;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kode CPL milik unit lain (universitas/fakultas), diseragamkan tampilan
 * kodenya khusus untuk satu prodi — tidak mengubah Cpl::kode asli.
 */
class CplKodeOverride extends Model
{
    use BerRanahSimulasi;

    public const RANAH_MODE = 'unit';

    public const RANAH_KOLOM = 'academic_unit_id';

    use HasUuids, LogsSilogyActivity;

    protected $table = 'cpl_kode_overrides';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['id'];

    protected $casts = [
        'urutan' => 'integer',
    ];

    /**
     * Kode disimpan dalam format baku CPL-NN (lihat KodeCpl).
     *
     * @return Attribute<string|null, string|null>
     */
    protected function kode(): Attribute
    {
        return Attribute::make(
            set: fn (?string $nilai): ?string => KodeCpl::normalisasi($nilai),
        );
    }

    /**
     * @return BelongsTo<AcademicUnit, $this>
     */
    public function academicUnit(): BelongsTo
    {
        return $this->belongsTo(AcademicUnit::class);
    }

    /**
     * @return BelongsTo<Cpl, $this>
     */
    public function cpl(): BelongsTo
    {
        return $this->belongsTo(Cpl::class);
    }
}
