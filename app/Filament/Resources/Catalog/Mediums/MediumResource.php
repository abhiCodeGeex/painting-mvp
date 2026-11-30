<?php

namespace App\Filament\Resources\Catalog\Mediums;

use App\Enums\MediumKind;
use App\Enums\MediumMethod;
use App\Filament\Resources\Catalog\Mediums\Pages\ManageMediums;
use App\Filament\Support\MasterForm;
use App\Filament\Support\MasterResource;
use App\Filament\Support\MasterTable;
use App\Filament\Support\MoneyInput;
use App\Models\Medium;
use App\Models\Paint;
use App\Providers\Filament\AdminPanelProvider;
use App\Support\Money;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class MediumResource extends MasterResource
{
    protected static ?string $model = Medium::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSwatch;

    protected static string|UnitEnum|null $navigationGroup = AdminPanelProvider::GROUP_MATERIALS;

    protected static ?string $navigationLabel = 'Mediums';

    protected static ?int $navigationSort = 20;

    // Laravel pluralises "medium" to "media"; keep readable labels and URL.
    protected static ?string $slug = 'catalog/mediums';

    protected static ?string $modelLabel = 'medium';

    protected static ?string $pluralModelLabel = 'mediums';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true)
                ->placeholder('e.g. Oil on canvas, Giclée print'),
            Select::make('kind')
                ->options(MediumKind::class)
                ->required()
                ->native(false)
                ->live(),
            Select::make('method')
                ->label('Made by')
                ->options(MediumMethod::class)
                ->default(MediumMethod::HandPainted->value)
                ->required()
                ->native(false)
                ->live()
                ->helperText('Machine: priced from paint and machine cost per m², paints taken from stock. Hand-painted: the artist\'s fee prices it.'),
            Section::make('Machine production')
                ->description('Starting values are estimates: paint or print 1 m², measure what it used, and enter your own figures. Machine cost per m² = monthly machine costs ÷ m² produced per month.')
                ->visible(fn (Get $get): bool => self::isMachine($get('method')))
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    MoneyInput::make('paint_cost_per_m2')->label('Paint / ink cost per m²')->required()->default(0),
                    MoneyInput::make('machine_cost_per_m2')->label('Machine cost per m²')->required()->default(0),
                    Repeater::make('paintUsages')
                        ->relationship('paintUsages')
                        ->label('Paint / ink used per m² (taken from stock on each order)')
                        ->table([
                            TableColumn::make('Paint / ink')->markAsRequired(),
                            TableColumn::make('ml per m²')->width('10rem')->markAsRequired(),
                        ])
                        ->compact()
                        ->schema([
                            Select::make('paint_id')
                                ->options(fn () => Paint::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id'))
                                ->required()
                                ->searchable()
                                ->distinct()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            TextInput::make('ml_per_m2')->numeric()->minValue(0.01)->step(0.01)->required()->suffix('ml'),
                        ])
                        ->addActionLabel('Add a paint / ink')
                        ->defaultItems(0)
                        ->columnSpanFull(),
                ]),
            TextInput::make('min_resolution_ppi')
                ->label('Minimum print resolution')
                ->integer()
                ->minValue(50)
                ->suffix('ppi')
                ->helperText('Customer uploads below this get a quality warning.')
                ->visible(fn (Get $get): bool => self::isPrint($get('kind'))),
            CheckboxList::make('substrates')
                ->label('Allowed substrates')
                ->relationship('substrates', 'name')
                ->columns(2)
                ->columnSpanFull()
                ->helperText('Only these substrates can be chosen with this medium.'),
            Textarea::make('description')->rows(2)->columnSpanFull(),
            ...MasterForm::status(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return MasterTable::configure($table, [
            TextColumn::make('name')->searchable(),
            TextColumn::make('kind')->badge()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('method')->label('Made by')->badge(),
            TextColumn::make('costs')->label('Paint + machine / m²')
                ->state(fn (Medium $record) => $record->isMachine()
                    ? Money::format($record->paint_cost_per_m2).' + '.Money::format($record->machine_cost_per_m2)
                    : '—')
                ->alignEnd(),
            // All substrates shown, wrapping onto new lines (Filament's "Show more" toggle didn't respond).
            TextColumn::make('substrates.name')->label('Substrates')->badge()->wrap(),
        ], [
            SelectFilter::make('kind')->options(MediumKind::class),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMediums::route('/'),
        ];
    }

    private static function isMachine(mixed $method): bool
    {
        return ($method instanceof MediumMethod ? $method : MediumMethod::tryFrom((string) $method)) === MediumMethod::Machine;
    }

    private static function isPrint(mixed $kind): bool
    {
        $kind = $kind instanceof MediumKind ? $kind : MediumKind::tryFrom((string) $kind);

        return $kind === MediumKind::Print;
    }
}
