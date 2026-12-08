@php
    /** @var \App\Modules\MK\Models\MkUnit $mkUnit */
    $mk = $mkUnit->mk;
    $koordinator = $mk?->koordinatorMk?->full_name;
    $bolehAtur = auth()->user()?->can('update', $mkUnit) ?? false;
    $label = $koordinator
        ? 'Koordinator: '.$koordinator.($mk->adalahSalinan() ? ' · salinan' : '')
        : 'Koordinator: belum ada';
    $kelas = $koordinator ? 'silogy-aksen-biru' : 'silogy-teks-galat';
@endphp

<div wire:key="koordinator-mk-{{ $mkUnit->id }}">
    <div>{{ $mk?->nama }}</div>

    <div style="font-size:12px;margin-top:2px;">
        @if ($bolehAtur)
            <button
                type="button"
                wire:click.prevent.stop="mountTableAction('aturKoordinator', '{{ $mkUnit->id }}')"
                class="{{ $kelas }}"
                style="appearance:none;border:0;background:transparent;padding:0;cursor:pointer;font-size:12px;text-decoration:underline;text-underline-offset:3px;"
                title="Set atau ganti koordinator MK"
            >{{ $label }}</button>
        @else
            <span class="{{ $kelas }}">{{ $label }}</span>
        @endif
    </div>
</div>
