<?php

namespace App\Filament\Resources\Framing\BackingBoards;

use App\Filament\Resources\Framing\BackingBoards\Pages\ManageBackingBoards;
use App\Filament\Support\MasterForm;
use App\Filament\Support\MasterResource;
use App\Filament\Support\MasterTable;
use App\Filament\Support\MoneyInput;
use App\Filament\Support\StockColumns;
use App\Models\BackingBoard;
use App\Models\Substrate;
use App\Providers\Filament\AdminPanelProvider;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Boards behind framed pictures (MDF, foam board…). We choose the board, not the customer: each surface
 * that needs one names its board; the default board is used for the customer's own artwork framed as it is.
 */
class BackingBoardResource extends MasterResource
{
    protected static ?string $model = BackingBoard::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = AdminPanelProvider::GROUP_FRAMING;

    protected static ?string $navigationLabel = 'Backing boards';

    protected static ?string $modelLabel = 'backing board';

    protected static ?int $navigationSort = 25;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255)->unique(ignoreRecord: true)->placeholder('e.g. MDF 3 mm'),
            TextInput::make('thickness_mm')->label('Thickness')->numeric()->step(0.5)->minValue(0.5)->suffix('mm'),
            Section::make('Cost & sheet size')
                ->description('The board is cut to the frame\'s inside size; sheets are counted by how many pieces fit on one.')
                ->columns(3)
                ->columnSpanFull()
                ->schema([
                    MoneyInput::make('cost_per_m2')->label('Cost per m²')->required(),
                    MasterForm::mm('max_sheet_width_mm', 'Sheet width'),
                    MasterForm::mm('max_sheet_height_mm', 'Sheet height'),
                ]),
            Toggle::make('is_default')
                ->label('Default board')
                ->helperText('Used when we frame a customer\'s own artwork as it is.')
                ->columnSpanFull(),
            Textarea::make('description')->rows(2)->columnSpanFull(),
            ...MasterForm::status(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return StockColumns::apply(MasterTable::configure($table, [
            TextColumn::make('name')->searchable(),
            MasterTable::money('cost_per_m2', 'Cost / m²'),
            TextColumn::make('sheet')->label('Sheet')
                ->state(fn (BackingBoard $record) => $record->max_sheet_width_mm && $record->max_sheet_height_mm
                    ? round($record->max_sheet_width_mm / 10).' × '.round($record->max_sheet_height_mm / 10).' cm'
                    : null)
                ->placeholder('—'),
            TextColumn::make('usedFor')->label('Used for')
                ->state(fn (BackingBoard $record) => [
                    ...Substrate::where('backing_board_id', $record->id)->orderBy('sort_order')->pluck('name')->all(),
                    ...($record->is_default ? ['Customer\'s own artwork, framed as it is'] : []),
                ])
                ->listWithLineBreaks()
                ->placeholder('Not used yet'),
            ...StockColumns::columns(),
        ]));
    }

    public static function getPages(): array
    {
        return ['index' => ManageBackingBoards::route('/')];
    }
}
