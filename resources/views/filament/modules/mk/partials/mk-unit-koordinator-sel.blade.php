@php
    $livewire = $getLivewire();
    $mkUnit = $getRecord();
    $terbuka = $livewire->koordinatorTerbukaId === $mkUnit->id;
@endphp

@include('filament.modules.mk.partials.mk-unit-koordinator', [
    'mkUnit' => $mkUnit,
    'livewire' => $livewire,
    'opsiDosen' => $terbuka ? \App\Modules\MK\Filament\Resources\MkResource::koordinatorMkOptions() : [],
    'adaData' => $terbuka && app(\App\Modules\MK\Services\MkUnitResetService::class)->adaData($mkUnit),
])
