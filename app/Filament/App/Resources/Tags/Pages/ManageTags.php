<?php

namespace App\Filament\App\Resources\Tags\Pages;

use App\Filament\App\Resources\Tags\TagResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTags extends ManageRecords
{
    protected static string $resource = TagResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nova etiqueta'),
        ];
    }
}
