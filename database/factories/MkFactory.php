<?php

namespace Database\Factories;

use App\Modules\MK\Models\Mk;
use Database\Factories\Concerns\BelongsToKurikulumFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Mk>
 */
class MkFactory extends Factory
{
    use BelongsToKurikulumFactory;

    protected $model = Mk::class;

    public function definition(): array
    {
        $sksTeori = fake()->numberBetween(1, 3);
        $sksPraktik = fake()->numberBetween(0, 2);
        $sksLapangan = fake()->numberBetween(0, 1);

        return [
            'state' => 'draft',
            'nama' => fake()->words(4, true),
            'sks_teori' => $sksTeori,
            'sks_praktik' => $sksPraktik,
            'sks_lapangan' => $sksLapangan,
            'sks' => $sksTeori + $sksPraktik + $sksLapangan,
            'jenis' => fake()->randomElement(['wajib', 'pilihan', 'praktikum']),
            'is_active' => true,
        ];
    }

    /**
     * Salinan milik prodi: menunjuk induknya dan membawa nama, SKS, serta jenisnya.
     */
    public function salinanDari(Mk $induk): static
    {
        return $this->state(fn (): array => [
            'mk_induk_id' => $induk->id,
            'nama' => $induk->nama,
            'sks' => $induk->sks,
            'sks_teori' => $induk->sks_teori,
            'sks_praktik' => $induk->sks_praktik,
            'sks_lapangan' => $induk->sks_lapangan,
            'jenis' => $induk->jenis,
        ]);
    }
}
