<?php

namespace App\Filament\Resources\Catalog\ReadyPieces\Pages;

use App\Filament\Resources\Catalog\ReadyPieces\ReadyPieceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageReadyPieces extends ManageRecords
{
    protected static string $resource = ReadyPieceResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->modalWidth('3xl')];
    }
}
