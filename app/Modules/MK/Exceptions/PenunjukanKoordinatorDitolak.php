<?php

namespace App\Modules\MK\Exceptions;

use App\Modules\MK\Models\MkUnit;
use DomainException;

class PenunjukanKoordinatorDitolak extends DomainException
{
    /**
     * @param  array{kelas: int, mahasiswa: int, nilai: int}|null  $ringkasan
     */
    public static function adaKelas(MkUnit $mkUnit, ?array $ringkasan = null): self
    {
        $rincian = $ringkasan === null
            ? ''
            : sprintf(' (%d kelas, %d mahasiswa, %d nilai)', $ringkasan['kelas'], $ringkasan['mahasiswa'], $ringkasan['nilai']);

        return new self(
            "Penawaran {$mkUnit->kode} sudah punya kelas{$rincian}. Nilai mahasiswa masih terikat pada Sub-CPMK dan asesmen milik MK induk, "
            .'sehingga koordinator sendiri tidak bisa ditetapkan tanpa merusak nilai itu. '
            .'Buka Atur koordinator lalu pakai tombol "Reset data kelas" bila datanya memang boleh dihapus; tidak bisa dibatalkan.',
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
