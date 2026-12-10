<?php

namespace App\Modules\MK\Exceptions;

use App\Modules\CPL\Models\CplMk;
use DomainException;

class PemetaanSalinanDipakai extends DomainException
{
    /**
     * @param  list<string>  $namaProdi
     */
    public static function untuk(CplMk $cplMk, array $namaProdi): self
    {
        $cplMk->loadMissing(['mk', 'cplBok.cpl']);
        $kodeCpl = $cplMk->cplBok->cpl->kode;
        $namaMk = $cplMk->mk->nama;
        $prodi = implode(', ', array_unique($namaProdi));

        return new self(
            "Pemetaan {$kodeCpl} pada {$namaMk} tidak bisa dilepas: salinan MK di {$prodi} sudah memakainya untuk memetakan CPMK. "
            .'Minta prodi tersebut melepas pemetaan CPMK-nya lebih dulu.',
        );
    }
}
