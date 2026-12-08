@php
    /** @var \App\Modules\MK\Models\MkUnit $mkUnit */
    $mk = $mkUnit->mk;
    $milikUnitLain = $mk && ! $mk->adalahSalinan() && $mk->academic_unit_id !== $mkUnit->academic_unit_id;
    $adaBawaan = $mk && ($mk->adalahSalinan() || $milikUnitLain);
    $koordinator = $mk?->koordinatorMk?->full_name;
    $terbuka = $livewire->koordinatorTerbukaId === $mkUnit->id;
    $namaBawaan = $mk?->adalahSalinan()
        ? $mk->mkInduk?->koordinatorMk?->full_name
        : $koordinator;
    $terpilih = $milikUnitLain ? 'bawaan' : ($mk?->koordinator_mk_id ?? '');
@endphp

<div wire:key="koordinator-mk-{{ $mkUnit->id }}">
    <div>{{ $mk?->nama }}</div>

    <div style="display:flex;align-items:center;gap:6px;font-size:12px;margin-top:2px;">
        <button
            type="button"
            wire:click="toggleKoordinator('{{ $mkUnit->id }}')"
            class="silogy-tautan-aksi"
            style="appearance:none;border:0;background:transparent;padding:0;cursor:pointer;font-size:12px;"
            aria-expanded="{{ $terbuka ? 'true' : 'false' }}"
            aria-label="Atur koordinator MK"
        >{{ $terbuka ? '▾' : '▸' }}</button>

        @if ($koordinator)
            <span class="silogy-aksen-biru">Koordinator: {{ $koordinator }}@if ($mk->adalahSalinan()) · salinan @endif</span>
        @else
            <span class="silogy-teks-galat">Koordinator: belum ada</span>
        @endif
    </div>

    @if ($terbuka)
        <div class="silogy-permukaan-rincian" style="margin-top:8px;padding:10px 12px;border-radius:8px;" wire:click.stop>
            <label class="silogy-teks-redup" style="display:block;font-size:12px;margin-bottom:4px;">Pilih koordinator MK</label>
            <select
                class="silogy-isian"
                style="width:100%;max-width:360px;padding:6px 8px;border-radius:8px;font-size:13px;"
                wire:change="pilihKoordinator('{{ $mkUnit->id }}', $event.target.value)"
            >
                @if ($adaBawaan)
                    <option value="bawaan" @selected($terpilih === 'bawaan')>Koordinator bawaan ({{ $namaBawaan ?? 'belum ada' }})</option>
                @else
                    <option value="" @selected($terpilih === '')>— belum ada —</option>
                @endif
                @foreach ($opsiDosen as $id => $label)
                    <option value="{{ $id }}" @selected($terpilih === $id)>{{ $label }}</option>
                @endforeach
            </select>

            @if ($adaData)
                <div style="margin-top:8px;">
                    <button
                        type="button"
                        wire:click="mountAction('resetDataKelas', { mkUnitId: '{{ $mkUnit->id }}' })"
                        class="silogy-teks-galat"
                        style="appearance:none;border:0;background:transparent;padding:0;cursor:pointer;font-size:12px;text-decoration:underline;"
                    >Reset data kelas</button>
                </div>
            @endif
        </div>
    @endif
</div>
