<?php

namespace App\Console\Commands;

use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\SinkronPemetaanSalinanService;
use Illuminate\Console\Command;

/**
 * Backfill satu-kali: samakan pemetaan CPL-MK salinan prodi dengan MK
 * induknya. Tanpa --terapkan hanya melaporkan selisih, jadi aman dijalankan
 * lebih dulu pada data produksi.
 */
class SinkronPemetaanSalinanMk extends Command
{
    protected $signature = 'mk:sinkron-pemetaan-salinan
                            {--mk= : Batasi ke satu MK induk (UUID)}
                            {--terapkan : Terapkan perubahan; tanpa flag ini hanya laporan}';

    protected $description = 'Laporkan (atau samakan) pemetaan CPL-MK salinan prodi dengan MK induknya';

    public function handle(SinkronPemetaanSalinanService $service): int
    {
        $terapkan = (bool) $this->option('terapkan');
        $mkId = $this->option('mk');

        $induks = Mk::query()
            ->whereNull('mk_induk_id')
            ->whereHas('salinans')
            ->when(is_string($mkId) && $mkId !== '', fn ($q) => $q->whereKey($mkId))
            ->orderBy('nama')
            ->get();

        if ($induks->isEmpty()) {
            $this->info('Tidak ada MK induk yang punya salinan.');

            return self::SUCCESS;
        }

        $rows = [];
        $total = ['tambah' => 0, 'ubah' => 0, 'hapus' => 0, 'tertahan' => 0];

        foreach ($induks as $induk) {
            $hasil = $service->sinkronkan($induk, $terapkan);

            if (array_sum($hasil) === 0) {
                continue;
            }

            $rows[] = [$induk->nama, $hasil['tambah'], $hasil['ubah'], $hasil['hapus'], $hasil['tertahan']];

            foreach ($hasil as $kunci => $jumlah) {
                $total[$kunci] += $jumlah;
            }
        }

        if ($rows === []) {
            $this->info('Semua salinan sudah sama dengan induknya.');

            return self::SUCCESS;
        }

        $this->table(['MK induk', 'Tambah', 'Ubah bobot', 'Hapus', 'Tertahan (dipakai CPMK)'], $rows);
        $this->line($terapkan
            ? sprintf('Diterapkan: %d tambah, %d ubah, %d hapus; %d tertahan karena sudah dipakai CPMK.', $total['tambah'], $total['ubah'], $total['hapus'], $total['tertahan'])
            : 'Hanya laporan. Jalankan dengan --terapkan untuk menyamakan.');

        return self::SUCCESS;
    }
}
