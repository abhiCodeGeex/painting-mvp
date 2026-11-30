<?php

namespace App\Filament\Resources\Catalog\ReadyPieces;

use App\Filament\Resources\Catalog\ReadyPieces\Pages\ManageReadyPieces;
use App\Filament\Support\MasterForm;
use App\Filament\Support\MasterResource;
use App\Filament\Support\MasterTable;
use App\Filament\Support\MoneyInput;
use App\Filament\Support\StockColumns;
use App\Models\ReadyPiece;
use App\Providers\Filament\AdminPanelProvider;
use App\Support\Money;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Finished pieces ready to sell. Each is one painting in one fixed size, medium, surface and frame, with
 * its own price, cost to make, photos and stock in pieces. Customers see them under "Ready to ship"
 * and buy them straight away.
 */
class ReadyPieceResource extends MasterResource
{
    protected static ?string $model = ReadyPiece::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = AdminPanelProvider::GROUP_CATALOG;

    protected static ?string $navigationLabel = 'Ready-made pieces';

    protected static ?string $modelLabel = 'ready-made piece';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'code';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('artwork_id')->label('Painting')->relationship('artwork', 'title')->searchable()->preload()->required()
                ->columnSpanFull(),
            TextInput::make('code')->label('Code (SKU)')->required()->maxLength(50)->unique(ignoreRecord: true)->placeholder('e.g. RM-0012-60x90-WAL'),
            Section::make('Finished size (as it hangs, frame included)')->columns(2)->columnSpanFull()->schema([
                MasterForm::cm('width_mm', 'Width')->required(),
                MasterForm::cm('height_mm', 'Height')->required(),
            ]),
            Section::make('How it is made')->columns(2)->columnSpanFull()->schema([
                Select::make('medium_id')->relationship('medium', 'name')->native(false),
                Select::make('substrate_id')->label('Surface')->relationship('substrate', 'name')->native(false),
                Select::make('frame_id')->relationship('frame', 'name')->placeholder('No frame')->native(false),
                Select::make('mat_id')->relationship('mat', 'name')->placeholder('No mat')->native(false),
                Select::make('glazing_id')->label('Glass')->relationship('glazing', 'name')->placeholder('No glass')->native(false),
            ]),
            Section::make('Price')->columns(2)->columnSpanFull()->schema([
                MoneyInput::make('price')->label('Selling price (before GST)')->required()->live(onBlur: true),
                MoneyInput::make('cost')->label('Cost to make (staff only)')->required()->default(0)->live(onBlur: true)
                    ->helperText(fn (Get $get) => self::marginHint($get)),
            ]),
            SpatieMediaLibraryFileUpload::make('photos')->label('Photos of the real piece')->collection('photos')
                ->image()->multiple()->reorderable()->maxFiles(5)->maxSize(20480)->required()
                ->helperText('1–5 photos. The first one is shown on the card.')
                ->columnSpanFull(),
            Textarea::make('description')->rows(2)->columnSpanFull(),
            ...MasterForm::status(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return StockColumns::apply(MasterTable::configure($table, [
            SpatieMediaLibraryImageColumn::make('photos')->collection('photos')->conversion('thumb')->label('')->limit(1)->square(),
            TextColumn::make('artwork.title')->label('Painting')->searchable()->weight('medium')
                ->description(fn (ReadyPiece $record) => $record->code),
            TextColumn::make('details')->label('Size · medium · surface · frame')
                ->state(fn (ReadyPiece $record) => $record->summary())->wrap(),
            TextColumn::make('price')->label('Price')->formatStateUsing(fn ($state) => Money::format((int) $state))->alignEnd()->sortable()
                ->description(fn (ReadyPiece $record) => 'cost '.Money::format($record->cost)),
            ...StockColumns::columns(),
        ], [
            SelectFilter::make('artwork')->label('Painting')->relationship('artwork', 'title')->searchable()->preload(),
        ]))->modifyQueryUsing(fn (Builder $query) => $query->with(['artwork', 'medium', 'substrate', 'frame', 'mat', 'glazing', 'media']));
    }

    private static function marginHint(Get $get): ?string
    {
        $price = Money::toPaise((string) ($get('price') ?: 0));
        $cost = Money::toPaise((string) ($get('cost') ?: 0));

        return $price > 0 ? 'Profit '.Money::format($price - $cost).' per piece ('.round(($price - $cost) / $price * 100, 1).'%)' : null;
    }

    public static function getPages(): array
    {
        return ['index' => ManageReadyPieces::route('/')];
    }
}
