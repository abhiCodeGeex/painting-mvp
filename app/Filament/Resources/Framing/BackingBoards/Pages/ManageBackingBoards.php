<?php

namespace App\Filament\Resources\Framing\BackingBoards\Pages;

use App\Filament\Resources\Framing\BackingBoards\BackingBoardResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageBackingBoards extends ManageRecords
{
    protected static string $resource = BackingBoardResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
