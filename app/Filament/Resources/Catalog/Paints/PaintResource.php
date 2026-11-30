<?php

namespace App\Filament\Resources\Catalog\Paints;

use App\Filament\Resources\Catalog\Paints\Pages\ManagePaints;
use App\Filament\Support\MasterForm;
use App\Filament\Support\MasterResource;
use App\Filament\Support\MasterTable;
use App\Filament\Support\StockColumns;
use App\Models\MediumPaint;
use App\Models\Paint;
use App\Providers\Filament\AdminPanelProvider;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Paints and inks the machines use (one item per colour), stocked in ml. Which medium uses how much
 * of each per m² is set on the medium.
 */
class PaintResource extends MasterResource
{
    protected static ?string $model = Paint::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = AdminPanelProvider::GROUP_MATERIALS;

    protected static ?string $navigationLabel = 'Paint & ink';

    protected static ?string $modelLabel = 'paint / ink';

    protected static ?string $pluralModelLabel = 'paint & ink';

    protected static ?int $navigationSort = 25;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true)
                ->placeholder('e.g. Oil – Titanium white, Giclée ink – Cyan')
                ->columnSpanFull(),
            Textarea::make('description')->rows(2)->columnSpanFull(),
            ...MasterForm::status(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return StockColumns::apply(MasterTable::configure($table, [
            TextColumn::make('name')->searchable(),
            TextColumn::make('usedBy')->label('Used by')
                ->state(fn (Paint $record) => MediumPaint::where('paint_id', $record->id)->with('medium')->get()
                    ->map(fn ($u) => $u->medium?->name.' · '.rtrim(rtrim(number_format($u->ml_per_m2, 2), '0'), '.').' ml/m²')->all())
                ->listWithLineBreaks()
                ->placeholder('Not used by any medium'),
            ...StockColumns::columns(),
        ]));
    }

    public static function getPages(): array
    {
        return ['index' => ManagePaints::route('/')];
    }
}
