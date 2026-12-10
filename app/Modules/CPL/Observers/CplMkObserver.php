<?php

namespace App\Modules\CPL\Observers;

use App\Modules\CPL\Models\CplMk;
use App\Modules\MK\Services\SinkronPemetaanSalinanService;

/**
 * Meneruskan perubahan pemetaan CPL-MK MK induk ke salinan prodi. Perubahan
 * pada baris milik salinan sendiri tidak diteruskan ke mana pun.
 */
class CplMkObserver
{
    public function __construct(private readonly SinkronPemetaanSalinanService $sinkron) {}

    public function saved(CplMk $cplMk): void
    {
        $this->sinkron->terapkan($cplMk);
    }

    public function deleting(CplMk $cplMk): void
    {
        $this->sinkron->pastikanBolehDilepas($cplMk);
    }

    public function deleted(CplMk $cplMk): void
    {
        $this->sinkron->lepas($cplMk);
    }
}
