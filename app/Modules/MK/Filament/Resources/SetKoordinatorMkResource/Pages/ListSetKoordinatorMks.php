<?php

namespace App\Modules\MK\Filament\Resources\SetKoordinatorMkResource\Pages;

use App\Modules\MK\Filament\Resources\SetKoordinatorMkResource;
use Filament\Resources\Pages\ListRecords;

class ListSetKoordinatorMks extends ListRecords
{
    protected static string $resource = SetKoordinatorMkResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
