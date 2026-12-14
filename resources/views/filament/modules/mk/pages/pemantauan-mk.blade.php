@php
    $semesters = $this->dataSemester();
    $tindakLanjut = $this->perluTindakLanjut($semesters);
    $statusLabel = [
        'belum' => ['Belum mulai', 'danger'],
        'sebagian' => ['Sebagian', 'warning'],
        'lengkap' => ['Lengkap', 'success'],
        'asesmen_belum_siap' => ['Asesmen belum siap', 'gray'],
        'tanpa_mahasiswa' => ['Belum ada mahasiswa', 'gray'],
        'tanpa_asesmen' => ['Belum ada asesmen terpetakan', 'gray'],
    ];
@endphp

<x-filament-panels::page>
    <div style="max-width:420px;">
        <label for="pemantauan-mk-pilih" style="display:block;font-size:13px;margin-bottom:4px;">Mata kuliah</label>
        <select id="pemantauan-mk-pilih" wire:model.live="mkId" class="fi-input" style="width:100%;padding:6px 10px;">
            @foreach ($this->opsiMk() as $id => $nama)
                <option value="{{ $id }}">{{ $nama }}</option>
            @endforeach
        </select>
    </div>

    @if ($semesters === [])
        <x-filament::section>
            Belum ada semester yang dipakai mata kuliah ini (belum ada kelas maupun isian CPMK).
        </x-filament::section>
    @endif

    <x-filament::section
        icon="heroicon-o-exclamation-triangle"
        heading="Perlu ditindaklanjuti: dosen yang belum lengkap menilai"
        description="Nilai dihitung ketat: sel mahasiswa × asesmen yang sudah terisi dibanding yang seharusnya terisi."
    >
        @if ($tindakLanjut === [])
            <p>Tidak ada kelas yang tertunda.</p>
        @else
            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <thead>
                        <tr style="text-align:left;">
                            <th style="padding:6px 8px;">Semester</th>
                            <th style="padding:6px 8px;">Kelas</th>
                            <th style="padding:6px 8px;">Dosen pengampu</th>
                            <th style="padding:6px 8px;">Terisi</th>
                            <th style="padding:6px 8px;">Status</th>
                            <th style="padding:6px 8px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($tindakLanjut as $k)
                            <tr wire:key="tl-{{ $k['id'] }}" style="border-top:1px solid rgba(128,128,128,.25);">
                                <td style="padding:6px 8px;">{{ $k['semester'] }}</td>
                                <td style="padding:6px 8px;">{{ $k['penawaran'] }} · {{ $k['kode_kelas'] }}</td>
                                <td style="padding:6px 8px;">{{ $k['dosen'] }}</td>
                                <td style="padding:6px 8px;white-space:nowrap;">
                                    <progress max="100" value="{{ $k['persen'] }}" style="vertical-align:middle;width:90px;"></progress>
                                    {{ $k['persen'] }}% ({{ $k['terisi'] }}/{{ $k['total'] }})
                                </td>
                                <td style="padding:6px 8px;">
                                    <x-filament::badge :color="$statusLabel[$k['status']][1]">{{ $statusLabel[$k['status']][0] }}</x-filament::badge>
                                </td>
                                <td style="padding:6px 8px;">
                                    <x-filament::button size="xs" color="gray" wire:click="ingatkan('{{ $k['id'] }}')">
                                        Ingatkan dosen
                                    </x-filament::button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @foreach ($semesters as $s)
        <x-filament::section
            wire:key="sem-{{ $s['semester_id'] }}"
            :heading="'Semester '.$s['kode'].($s['aktif'] ? ' (aktif)' : '')"
            icon="heroicon-o-calendar-days"
        >
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px;">
                @if ($s['kendala'] === null)
                    <x-filament::badge color="success">Isian siap dinilai</x-filament::badge>
                @else
                    <x-filament::badge color="warning">Isian belum siap</x-filament::badge>
                @endif
                <span style="font-size:13px;">
                    {{ $s['isian']['cpmk'] }} CPMK · {{ $s['isian']['subcpmk'] }} Sub-CPMK · {{ $s['isian']['asesmen'] }} asesmen · {{ $s['isian']['pemetaan'] }} pemetaan
                </span>
            </div>
            @if ($s['kendala'] !== null)
                <p class="silogy-aksen-amber" style="font-size:13px;margin-bottom:10px;">{{ $s['kendala'] }}</p>
            @endif

            <p style="font-weight:600;font-size:13px;margin-bottom:4px;">Penarikan mahasiswa (Sintesys/Simak)</p>
            <table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:10px;">
                <tbody>
                    @foreach ($s['penawaran'] as $p)
                        <tr style="border-top:1px solid rgba(128,128,128,.25);">
                            <td style="padding:5px 8px;">{{ $p['kode'] }}</td>
                            <td style="padding:5px 8px;">{{ $p['kelas'] }} kelas · {{ $p['mahasiswa'] }} mahasiswa</td>
                            <td style="padding:5px 8px;">
                                @if ($p['status'] === 'sudah')
                                    <x-filament::badge color="success">Sudah ditarik</x-filament::badge>
                                    <span style="font-size:12px;">terakhir {{ \Illuminate\Support\Carbon::parse($p['terakhir'])->translatedFormat('d M Y H:i') }}</span>
                                @elseif ($p['status'] === 'tanpa_mahasiswa')
                                    <x-filament::badge color="warning">Kelas ada, belum ada mahasiswa</x-filament::badge>
                                @else
                                    <x-filament::badge color="danger">Belum ditarik</x-filament::badge>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if ($s['kelas'] !== [])
                <p style="font-weight:600;font-size:13px;margin-bottom:4px;">Kelengkapan nilai per kelas</p>
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <tbody>
                        @foreach ($s['kelas'] as $k)
                            <tr style="border-top:1px solid rgba(128,128,128,.25);">
                                <td style="padding:5px 8px;">{{ $k['penawaran'] }} · {{ $k['kode_kelas'] }}</td>
                                <td style="padding:5px 8px;">{{ $k['dosen'] }}</td>
                                <td style="padding:5px 8px;white-space:nowrap;">{{ $k['persen'] }}% ({{ $k['terisi'] }}/{{ $k['total'] }})</td>
                                <td style="padding:5px 8px;">
                                    <x-filament::badge :color="$statusLabel[$k['status']][1] ?? 'gray'">{{ $statusLabel[$k['status']][0] ?? $k['status'] }}</x-filament::badge>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
