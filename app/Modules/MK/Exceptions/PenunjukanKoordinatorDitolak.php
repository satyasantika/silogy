<?php

namespace App\Modules\MK\Exceptions;

use App\Modules\MK\Models\MkUnit;
use DomainException;

class PenunjukanKoordinatorDitolak extends DomainException
{
    public static function adaKelas(MkUnit $mkUnit): self
    {
        return new self(
            "Penawaran {$mkUnit->kode} sudah punya kelas. Reset data kelas dan nilainya lebih dulu sebelum mengalihkan mata kuliahnya.",
        );
    }

    public static function bentrokPenawaranInduk(MkUnit $mkUnit): self
    {
        return new self(
            "Kurikulum ini sudah punya penawaran lain ke mata kuliah induk yang sama, sehingga penawaran {$mkUnit->kode} tidak bisa dikembalikan ke koordinator bawaan.",
        );
    }

    public static function salinanDipakaiPenawaranLain(MkUnit $mkUnit): self
    {
        return new self(
            "Salinan mata kuliah penawaran {$mkUnit->kode} masih dipakai penawaran lain, sehingga tidak bisa dihapus.",
        );
    }
}
