<?php

use App\Domain\Customers\CustomerAccounts;
use App\Domain\Orders\OrderService;
use App\Enums\EnquiryStatus;
use App\Enums\OrderStatus;
use App\Enums\QuoteStatus;
use App\Enums\Role;
use App\Filament\Resources\Catalog\ReadyPieces\ReadyPieceResource;
use App\Filament\Resources\Inventory\StockMovements\Pages\ListStockMovements;
use App\Models\Artwork;
use App\Models\Frame;
use App\Models\Medium;
use App\Models\Order;
use App\Models\ReadyPiece;
use App\Models\State;
use App\Models\Substrate;
use App\Models\User;
use App\Notifications\OrderUpdated;
use App\Settings\CompanySettings;
use App\Settings\PricingSettings;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\StateSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;

/*
 * Ready-made pieces: finished paintings in stock with a fixed price, bought straight away ("Buy now").
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Notification::fake();
    Pdf::fake();
    $this->seed([StateSeeder::class, MasterDataSeeder::class, DemoCatalogSeeder::class]);
    $company = app(CompanySettings::class);
    $company->state_code = '27';
    $company->save();
    $rules = app(PricingSettings::class);
    $rules->order_token_amount = 500_000;
    $rules->save();

    $this->admin = User::factory()->staff()->create();
    $this->admin->assignRole(Role::SuperAdmin->value);
    $this->customer = app(CustomerAccounts::class)->create(['name' => 'Shop Buyer', 'email' => 'shop@example.com', 'password' => 'password', 'type' => 'individual'], verified: true);
    $this->address = $this->customer->addresses()->create(['kind' => 'delivery', 'line1' => '1 MG Road', 'city' => 'Pune', 'pin_code' => '411001',
        'state_id' => State::where('gst_code', '27')->value('id'), 'is_default' => true]);

    $this->artwork = Artwork::where('code', 'ART-0006')->firstOrFail();
    $this->piece = ReadyPiece::create([
        'artwork_id' => $this->artwork->id, 'code' => 'RM-0006-60x90', 'width_mm' => 600, 'height_mm' => 900,
        'medium_id' => Medium::where('name', 'Oil on canvas')->value('id'), 'substrate_id' => Substrate::where('name', 'Stretched canvas 38 mm')->value('id'),
        'frame_id' => Frame::where('code', 'FR-WAL-30')->value('id'), 'price' => 1_850_000, 'cost' => 920_000,
    ]);
    $this->piece->addMedia(UploadedFile::fake()->image('piece.jpg', 600, 900))->toMediaCollection('photos');
    $this->piece->stockItem->countAs(3);
    $this->actingAs($this->customer->user);
});

test('customers see pieces in stock under Ready to ship, with price, details and how many are left', function () {
    $this->get(route('portal.shop.index'))->assertOk()
        ->assertInertia(fn ($p) => $p->component('shop/index')->where('paintings.0.title', 'Terracotta Rhythm')
            ->where('paintings.0.from_price', 1_850_000)->where('paintings.0.options', 1));

    $this->get(route('portal.shop.show', $this->artwork))->assertOk()
        ->assertInertia(fn ($p) => $p->component('shop/show')
            ->where('pieces.0.size', '60 × 90 cm')->where('pieces.0.frame', 'Walnut 30 mm')->where('pieces.0.surface', 'Stretched canvas 38 mm')
            ->where('pieces.0.price', 1_850_000)->where('pieces.0.available', 3)->has('pieces.0.photos', 1)
            ->where('addresses.0.id', $this->address->id));

    // Sold out or switched off: not shown.
    $this->piece->stockItem->countAs(0);
    $this->get(route('portal.shop.index'))->assertInertia(fn ($p) => $p->where('paintings', []));
    $this->get(route('portal.shop.show', $this->artwork))->assertNotFound();
});

test('the Buy now preview adds packing & delivery and GST, and gives the minimum token', function () {
    $v = $this->postJson(route('portal.shop.preview', $this->piece), ['quantity' => 2, 'address_id' => $this->address->id])->assertOk()->json();

    expect($v['items'])->toBe(3_700_000)
        ->and($v['extras_total'])->toBeGreaterThan(0)
        ->and($v['taxable'])->toBe(3_700_000 + $v['extras_total'])
        ->and($v['intra_state'])->toBeTrue()
        ->and($v['cgst'] + $v['sgst'])->toBe((int) round($v['taxable'] * 0.18))
        ->and($v['total'])->toBe($v['taxable'] + $v['cgst'] + $v['sgst'])
        ->and($v['minimum_token'])->toBe(500_000)
        ->and($v['available'])->toBe(3);
});

test('Buy now places the order straight away: enquiry, approved quotation at the fixed price, order, stock reserved', function () {
    $this->post(route('portal.shop.buy', $this->piece), ['quantity' => 2, 'address_id' => $this->address->id, 'token_amount' => 6000])
        ->assertSessionHasNoErrors()->assertRedirect();

    $order = Order::sole();
    $quote = $order->quote;
    $enquiry = $order->enquiry;
    $line = $quote->lines()->sole();

    expect($enquiry->status)->toBe(EnquiryStatus::Approved)
        ->and($enquiry->reference)->toStartWith('ENQ-')
        ->and($enquiry->lines()->sole()->ready_piece_id)->toBe($this->piece->id)
        ->and($quote->status)->toBe(QuoteStatus::Approved)
        ->and($quote->response['buy_now'])->toBeTrue()
        ->and($line->quantity)->toBe(2)
        ->and($line->unit_price)->toBe(1_850_000)                    // the fixed price
        ->and($line->unit_cost)->toBe(920_000)                       // cost to make → profit
        ->and($line->spec)->toContain('Ready-made')->toContain('RM-0006-60x90')
        ->and($quote->items_total)->toBe(3_700_000)
        ->and($quote->total_cost)->toBe(1_840_000)
        ->and($order->status)->toBe(OrderStatus::Placed)
        ->and($order->token_amount)->toBe(600_000)
        ->and($order->grand_total)->toBe($quote->grand_total)
        ->and($this->piece->stockItem->fresh()->quantity)->toBe(1.0)     // 3 − 2
        ->and($quote->getFirstMedia('pdf'))->not->toBeNull();

    // Staff hear about it; the customer lands on their order with both payments.
    Notification::assertSentTo($this->admin, OrderUpdated::class, fn (OrderUpdated $n) => $n->event === 'placed');
    $this->get(route('portal.enquiries.show', $enquiry))->assertOk()
        ->assertInertia(fn ($p) => $p->where('orders.0.number', $order->number)->where('orders.0.payments.0.kind', 'token'));

    // Cancelled: the pieces go back on sale.
    app(OrderService::class)->setStatus($order, OrderStatus::Cancelled, $this->admin);
    expect($this->piece->stockItem->fresh()->quantity)->toBe(3.0);
});

test('Buy now refuses more than is in stock, another customer\'s address, a token below the minimum, and a piece off sale', function () {
    $buy = fn (array $data) => $this->post(route('portal.shop.buy', $this->piece), [...['quantity' => 1, 'address_id' => $this->address->id, 'token_amount' => 6000], ...$data]);

    $buy(['quantity' => 4])->assertSessionHasErrors(['quantity' => 'Only 3 left — please choose 3 or fewer.']);
    $buy(['token_amount' => 100])->assertSessionHasErrors('token_amount');

    $other = app(CustomerAccounts::class)->create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'password', 'type' => 'individual'], verified: true);
    $theirs = $other->addresses()->create(['kind' => 'delivery', 'line1' => 'X', 'city' => 'Y', 'pin_code' => '411001', 'state_id' => $this->address->state_id]);
    $buy(['address_id' => $theirs->id])->assertStatus(422);

    $this->piece->update(['is_active' => false]);
    $buy([])->assertSessionHasErrors(['piece' => 'This piece is no longer for sale.']);

    expect(Order::count())->toBe(0)->and($this->piece->stockItem->fresh()->quantity)->toBe(3.0);
});

test('staff manage ready-made pieces with price, cost, photos and stock', function () {
    $this->actingAs($this->admin);
    $this->get(ReadyPieceResource::getUrl('index'))->assertOk()
        ->assertSee('Terracotta Rhythm')->assertSee('RM-0006-60x90')->assertSee('60 × 90 cm')->assertSee('3 pieces');
});

test('stock history names a ready-made piece by its painting and size, and finds it by code or title', function () {
    $this->actingAs($this->admin);
    expect($this->piece->stockItem->fresh()->name())->toBe('Terracotta Rhythm · 60 × 90 cm');

    Livewire\Livewire::test(ListStockMovements::class)
        ->searchTable('RM-0006')->assertSee('Terracotta Rhythm · 60 × 90 cm')
        ->searchTable('terracotta')->assertSee('Terracotta Rhythm · 60 × 90 cm');
});
