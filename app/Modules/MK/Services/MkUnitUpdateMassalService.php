<?php

namespace App\Modules\MK\Services;

use App\Modules\Kurikulum\Models\Kurikulum;
use App\Modules\MK\Models\MkUnit;

class MkUnitUpdateMassalService
{
    /**
     * @param  array<string, string>  $data
     * @param  array<string, mixed>  $context
     * @return array{status: string, keterangan: string, existing_id?: ?string, dedup?: ?string}
     */
    public function resolveBaris(array $data, array $context): array
    {
        $unitId = $this->unitIdDariKonteks($context);
        $kurikulumId = $context['import_kurikulum_id'] ?? null;

        if (blank($unitId) || blank($kurikulumId)) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Kurikulum prodi yang dikerjakan belum ditetapkan.',
            ];
        }

        if (! ctype_digit($data['semester_ke'])) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Semester ke- harus angka bulat.',
            ];
        }

        $semester = (int) $data['semester_ke'];

        if ($semester < 1 || $semester > 14) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Semester ke- harus antara 1 dan 14.',
            ];
        }

        $namaNormal = mb_strtolower(trim($data['nama']));

        $mkUnit = MkUnit::query()
            ->where('academic_unit_id', $unitId)
            ->where('kurikulum_id', $kurikulumId)
            ->whereHas('mk', fn ($query) => $query->whereRaw('LOWER(TRIM(nama)) = ?', [$namaNormal]))
            ->first();

        if (! $mkUnit) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Penawaran MK tidak ditemukan untuk nama mata kuliah ini.',
                'dedup' => $namaNormal,
            ];
        }

        $kode = trim($data['kode']);

        if ($kode === '') {
            return [
                'status' => 'invalid',
                'keterangan' => 'Kode wajib diisi.',
                'dedup' => $namaNormal,
            ];
        }

        if (mb_strlen($kode) > 20) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Kode maksimal 20 karakter.',
                'dedup' => $namaNormal,
            ];
        }

        $kodeBatch = $context['kode_batch'] ?? null;

        if (is_array($kodeBatch) && ($kodeBatch['kembar'][mb_strtolower($kode)] ?? 0) > 1) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Kode dipakai lebih dari satu baris pada data yang ditempel.',
                'dedup' => $namaNormal,
            ];
        }

        $pemegangKode = MkUnit::query()
            ->with('mk:id,nama')
            ->where('academic_unit_id', $unitId)
            ->where('kurikulum_id', $kurikulumId)
            ->where('kode', $kode)
            ->whereKeyNot($mkUnit->id)
            ->first();

        // Kode yang masih dipegang penawaran lain boleh dipakai bila penawaran
        // itu sendiri pindah ke kode lain pada tempelan yang sama (geser/tukar).
        $kodeBentrok = $pemegangKode !== null
            && ! $this->pemegangPindah($pemegangKode, $kode, $kodeBatch);

        if ($kodeBentrok) {
            return [
                'status' => 'invalid',
                'keterangan' => 'Kode sudah dipakai penawaran MK lain pada prodi ini.',
                'dedup' => $namaNormal,
            ];
        }

        $kodeSama = $mkUnit->kode === $kode;
        $semesterSama = (int) $mkUnit->semester_ke === $semester;

        if ($kodeSama && $semesterSama) {
            return [
                'status' => 'duplikat',
                'keterangan' => 'Kode dan semester sudah sama; tidak ada perubahan.',
                'existing_id' => $mkUnit->id,
                'dedup' => $namaNormal,
            ];
        }

        return [
            'status' => 'baru',
            'keterangan' => 'Siap diperbarui.',
            'existing_id' => $mkUnit->id,
            'dedup' => $namaNormal,
        ];
    }

    /**
     * @param  array<string, string>  $data
     * @param  array<string, mixed>  $context
     */
    public function perbaruiPenawaran(MkUnit $mkUnit, array $data): void
    {
        $kode = trim($data['kode']);

        // Pemegang kode lama (lolos pratinjau karena akan pindah pada baris
        // lain) diparkir dulu agar indeks unik tidak bentrok di tengah impor.
        MkUnit::query()
            ->where('academic_unit_id', $mkUnit->academic_unit_id)
            ->where('kurikulum_id', $mkUnit->getAttribute('kurikulum_id'))
            ->where('kode', $kode)
            ->whereKeyNot($mkUnit->id)
            ->get()
            ->each(fn (MkUnit $pemegang) => $pemegang->update([
                'kode' => '~'.substr(str_replace('-', '', (string) $pemegang->id), 0, 18),
            ]));

        $mkUnit->update([
            'kode' => $kode,
            'semester_ke' => (int) $data['semester_ke'],
        ]);
    }

    /**
     * Peta isi tempelan: nama MK (huruf kecil) → kode tujuan, plus hitungan
     * pemakaian tiap kode untuk mendeteksi kode kembar antarbaris.
     *
     * @return array{tujuan: array<string, string>, kembar: array<string, int>}
     */
    public function petaKodeBatch(string $raw): array
    {
        $tujuan = [];
        $kembar = [];

        foreach (preg_split('/\r\n|\r|\n/', trim($raw)) ?: [] as $baris) {
            $baris = trim($baris);

            if ($baris === '') {
                continue;
            }

            $bagian = array_map('trim', explode(str_contains($baris, "\t") ? "\t" : '|', $baris));
            $nama = mb_strtolower($bagian[0] ?? '');
            $kode = $bagian[1] ?? '';

            if ($nama === '' || $kode === '') {
                continue;
            }

            $tujuan[$nama] ??= $kode;
            $kembar[mb_strtolower($kode)] = ($kembar[mb_strtolower($kode)] ?? 0) + 1;
        }

        return ['tujuan' => $tujuan, 'kembar' => $kembar];
    }

    /**
     * @param  array{tujuan: array<string, string>, kembar: array<string, int>}|mixed  $kodeBatch
     */
    private function pemegangPindah(MkUnit $pemegang, string $kode, mixed $kodeBatch): bool
    {
        if (! is_array($kodeBatch)) {
            return false;
        }

        $tujuan = $kodeBatch['tujuan'][mb_strtolower(trim((string) $pemegang->mk?->nama))] ?? null;

        return $tujuan !== null && mb_strtolower($tujuan) !== mb_strtolower($kode);
    }

    public function cariPenawaran(string $unitId, string $kurikulumId, string $nama): ?MkUnit
    {
        $namaNormal = mb_strtolower(trim($nama));

        return MkUnit::query()
            ->where('academic_unit_id', $unitId)
            ->where('kurikulum_id', $kurikulumId)
            ->whereHas('mk', fn ($query) => $query->whereRaw('LOWER(TRIM(nama)) = ?', [$namaNormal]))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function unitIdDariKonteks(array $context): ?string
    {
        $kurikulumId = $context['import_kurikulum_id'] ?? null;

        if (blank($kurikulumId)) {
            return null;
        }

        $kurikulum = Kurikulum::query()->with('academicUnit')->find($kurikulumId);

        if (! $kurikulum?->academicUnit?->isProdi()) {
            return null;
        }

        return $kurikulum->academic_unit_id;
    }
}
