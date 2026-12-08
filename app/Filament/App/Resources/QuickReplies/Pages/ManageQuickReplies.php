<?php

namespace App\Filament\App\Resources\QuickReplies\Pages;

use App\Filament\App\Resources\QuickReplies\QuickReplyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageQuickReplies extends ManageRecords
{
    protected static string $resource = QuickReplyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nova resposta rápida'),
        ];
    }
}
