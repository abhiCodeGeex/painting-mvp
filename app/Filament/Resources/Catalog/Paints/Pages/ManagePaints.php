<?php

namespace App\Filament\Resources\Catalog\Paints\Pages;

use App\Filament\Resources\Catalog\Paints\PaintResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePaints extends ManageRecords
{
    protected static string $resource = PaintResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
