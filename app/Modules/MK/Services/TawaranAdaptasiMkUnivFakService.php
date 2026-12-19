<?php

namespace App\Modules\MK\Services;

use App\Modules\Institusi\Models\AcademicUnit;
use App\Modules\Kurikulum\Models\Kurikulum;
use Illuminate\Support\Facades\DB;

/**
 * Tawaran menarik (mengadaptasi) seluruh MK universitas/fakultas ke prodi
 * jenjang D3/D4/S1. Pasangan CPL×BoK univ/fak baru terlihat oleh prodi
 * setelah MK-nya diadaptasi, jadi tim kurikulum perlu diingatkan sebelum
 * mengisi CPL/BoK/MK.
 */
class TawaranAdaptasiMkUnivFakService
{
    public const JENJANG = ['D3', 'D4', 'S1'];

    public function __construct(private readonly AdaptasiMkMassalService $adaptasi) {}

    /**
     * @return array{jumlah: int, context: array<string, mixed>}|null null bila tidak ada tawaran
     */
    public function tawaran(?Kurikulum $kurikulum): ?array
    {
        $prodi = $kurikulum?->academicUnit;

        if (! $prodi instanceof AcademicUnit || ! $prodi->isProdi() || ! in_array($prodi->jenjang, self::JENJANG, true)) {
            return null;
        }

        $prodi->loadMissing('parent.parent');

        $context = [
            'adaptasi_unit_id' => $prodi->id,
            'kurikulum_univ_id' => $this->adaptasi->defaultKurikulumIdUntukAncestor($prodi, 'university'),
            'kurikulum_fakultas_id' => $this->adaptasi->defaultKurikulumIdUntukAncestor($prodi, 'faculty'),
            'kurikulum_prodi_id' => null,
        ];

        if ($context['kurikulum_univ_id'] === null && $context['kurikulum_fakultas_id'] === null) {
            return null;
        }

        $jumlah = collect($this->adaptasi->resolveBaris($context))->where('status', 'baru')->count();

        return $jumlah > 0 ? ['jumlah' => $jumlah, 'context' => $context] : null;
    }

    /**
     * Tarik semua MK univ/fak yang belum ditawarkan. MK yang sudah ditawarkan dilewati.
     *
     * @param  array<string, mixed>  $context
     * @return array{dibuat: int, diperbarui: int, dilewati: int, gagal: list<string>}
     */
    public function tarikSemua(array $context): array
    {
        $rows = $this->adaptasi->resolveBaris($context);

        return DB::transaction(fn (): array => $this->adaptasi->jalankan($rows, 'lewati', $context));
    }
}
