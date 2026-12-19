<div>
    @include(\App\Modules\Kurikulum\Filament\Support\BannerKurikulumDikerjakan::VIEW, [
        'kurikulum' => $kurikulum,
        'hierarki' => $hierarki,
        'catatan' => $catatan,
        'sebagaiHeaderPanel' => $sebagaiHeaderPanel ?? false,
        'peringatan' => $peringatan,
        'arahan' => $arahan,
        'aksi' => $kurikulum ? $this->gantiAction : ($adaOpsi ? $this->pilihAction : null),
    ])

    @if ($tawaranMk)
        <div class="silogy-tone-warning" data-silogy="tawaran-mk-univ-fak" style="padding:12px 16px;border-bottom:1px solid #fcd34d;">
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                @svg('heroicon-o-information-circle', ['style' => 'width:22px;height:22px;flex:0 0 auto;'])
                <div style="flex:1 1 260px;min-width:0;font-size:13px;line-height:1.55;">
                    <div style="font-weight:700;">{{ $tawaranMk['jumlah'] }} MK universitas/fakultas tersedia, belum ditawarkan ke prodi ini.</div>
                    <div style="opacity:.9;">Tarik sekarang agar CPL dan BoK universitas/fakultas dapat diinteraksikan dengan MK saat Anda mengisi profil, CPL, BoK, dan MK.</div>
                </div>
                <div style="flex:0 0 auto;display:flex;gap:6px;align-items:center;">
                    {{ $this->tarikMkUnivFakAction }}
                    <x-filament::button size="sm" color="gray" wire:click="sembunyikanTawaranMk">Nanti</x-filament::button>
                </div>
            </div>
        </div>
    @endif

    <x-filament-actions::modals />
</div>
