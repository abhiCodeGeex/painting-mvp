<?php

use App\Domain\Customers\CustomerAccounts;
use App\Domain\Orders\OrderStock;
use App\Domain\Quotes\QuoteBuilder;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Filament\Resources\Sales\Enquiries\Pages\ViewEnquiry;
use App\Filament\Resources\Sales\Orders\Pages\ViewOrder;
use App\Filament\Resources\Sales\Orders\Widgets\OrderMoneyOverview;
use App\Filament\Resources\Sales\Payments\Pages\ListPayments;
use App\Filament\Resources\Sales\Quotes\Pages\EditQuote;
use App\Models\Artist;
use App\Models\Artwork;
use App\Models\Customer;
use App\Models\Enquiry;
use App\Models\Frame;
use App\Models\Glazing;
use App\Models\Mat;
use App\Models\Medium;
use App\Models\Order;
use App\Models\State;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Substrate;
use App\Models\User;
use App\Settings\CompanySettings;
use App\Settings\PricingSettings;
use App\Support\Money;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\StateSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\LaravelPdf\Facades\Pdf;

/*
 * End-to-end audit: for every kind of artwork, medium, surface and frame, the whole journey through the
 * real customer routes and admin screens — enquiry → quote → approval → order (token) → payments →
 * statuses → delivery → full & final → completed (one is cancelled instead). Every step is checked and
 * written to storage/logs/lifecycle-report.md.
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

    $this->admin = User::factory()->staff()->create(['name' => 'Audit Admin']);
    $this->admin->assignRole(Role::SuperAdmin->value);
    $this->customer = app(CustomerAccounts::class)->create([
        'name' => 'Audit Buyer', 'email' => 'audit@example.com', 'password' => 'password', 'type' => 'individual', 'phone' => '98765 43210',
    ], verified: true);

    // Plenty of everything, except the gold moulding (1 m) to see a shortfall.
    foreach (StockItem::all() as $item) {
        $item->countAs(match ($item->unit->value) {
            'm' => 500, 'ml' => 50_000, 'm2' => 500, default => 500
        }, 'Audit opening stock');
    }
    Frame::where('code', 'FR-GLD-40')->first()->stockItem->countAs(1, 'Audit: almost out');
});

/** Ids by name / code, so the scenarios read like the screens. */
function ids(): array
{
    $m = fn (string $n) => Medium::where('name', $n)->value('id');
    $s = fn (string $n) => Substrate::where('name', $n)->value('id');
    $f = fn (string $c) => Frame::where('code', $c)->value('id');

    return [
        'giclee' => $m('Giclée print'), 'oil' => $m('Oil on canvas'), 'acrylic' => $m('Acrylic on canvas'), 'photo' => $m('Photographic print'),
        'water' => $m('Watercolour on paper'), 'oilHand' => $m('Oil on canvas – hand-painted by artist'),
        'paper' => $s('Fine-art paper 310 gsm'), 'canvas38' => $s('Stretched canvas 38 mm'), 'canvas20' => $s('Stretched canvas 20 mm'),
        'roll' => $s('Canvas roll (unstretched)'), 'panel' => $s('Wood panel 18 mm'),
        'oak' => $f('FR-OAK-25'), 'floater' => $f('FR-FLT-BLK'), 'walnut' => $f('FR-WAL-30'), 'gold' => $f('FR-GLD-40'),
        'alu' => $f('FR-ALU-15'), 'black' => $f('FR-BLK-20'), 'white' => $f('FR-WHT-20'),
        'ivory' => Mat::where('code', 'MAT-IVR')->value('id'), 'matWhite' => Mat::where('code', 'MAT-WHT')->value('id'), 'matBlack' => Mat::where('code', 'MAT-BLK')->value('id'),
        'float' => Glazing::where('name', 'Float glass 2 mm')->value('id'), 'uv' => Glazing::where('name', 'UV-protective acrylic')->value('id'),
        'museum' => Glazing::where('name', 'Museum glass (anti-reflective, UV)')->value('id'), 'clear' => Glazing::where('name', 'Clear acrylic 3 mm')->value('id'),
        'art' => fn (string $code) => Artwork::where('code', $code)->value('id'),
    ];
}

function scenarios(): array
{
    $i = ids();
    $base = ['unit' => 'cm', 'size_reference' => 'image', 'wall_colour' => '#EDE8E1'];
    $cat = fn (string $code) => ['source_type' => 'catalog', 'artwork_id' => $i['art']($code)];

    return [
        'S1 catalogue · Giclée · paper · oak · ivory mat · float glass · ×2' => [...$base, ...$cat('ART-0004'), 'width_mm' => 600, 'height_mm' => 400, 'quantity' => 2,
            'medium_id' => $i['giclee'], 'substrate_id' => $i['paper'], 'frame_id' => $i['oak'], 'mat_id' => $i['ivory'], 'glazing_id' => $i['float']],
        'S2 catalogue · Oil (machine) · canvas 38 · floater' => [...$base, ...$cat('ART-0006'), 'width_mm' => 900, 'height_mm' => 900, 'quantity' => 1,
            'medium_id' => $i['oil'], 'substrate_id' => $i['canvas38'], 'frame_id' => $i['floater']],
        'S3 catalogue · Acrylic · canvas 20 · walnut split with gold + black frame around' => [...$base, ...$cat('ART-0005'), 'width_mm' => 500, 'height_mm' => 700, 'quantity' => 1,
            'medium_id' => $i['acrylic'], 'substrate_id' => $i['canvas20'],
            'frame_layers' => [['frame_id' => $i['walnut'], 'split' => ['frame_id' => $i['black'], 'mode' => 'top_bottom_sides']], ['frame_id' => $i['white']]]],
        'S4 catalogue · Photographic · paper · aluminium · white mat · UV acrylic · ×3' => [...$base, ...$cat('ART-0001'), 'width_mm' => 300, 'height_mm' => 400, 'quantity' => 3,
            'medium_id' => $i['photo'], 'substrate_id' => $i['paper'], 'frame_id' => $i['alu'], 'mat_id' => $i['matWhite'], 'glazing_id' => $i['uv']],
        'S5 catalogue · Watercolour (hand-painted) · paper · white frame · museum glass' => [...$base, ...$cat('ART-0002'), 'width_mm' => 400, 'height_mm' => 300, 'quantity' => 1,
            'medium_id' => $i['water'], 'substrate_id' => $i['paper'], 'frame_id' => $i['white'], 'glazing_id' => $i['museum']],
        'S6 new artwork by an artist · Oil hand-painted · stretched canvas 38 · no frame' => [...$base, 'source_type' => 'custom_creation', 'width_mm' => 800, 'height_mm' => 600, 'quantity' => 1,
            'brief' => ['description' => 'A calm sea at dawn in soft blues.', 'usage_rights' => 'private_display'],
            'references' => [UploadedFile::fake()->image('sketch.jpg', 800, 600)],
            'medium_id' => $i['oilHand'], 'substrate_id' => $i['canvas38']],
        'S7 own artwork · frame only · gold (1 m in stock) · black mat · clear acrylic' => [...$base, 'source_type' => 'own_artwork', 'width_mm' => 500, 'height_mm' => 400, 'quantity' => 1,
            'own' => ['service' => 'frame_only'], 'rights_confirmed' => true, 'artwork_photo' => UploadedFile::fake()->image('mine.jpg', 800, 640),
            'frame_id' => $i['gold'], 'mat_id' => $i['matBlack'], 'glazing_id' => $i['clear']],
        'S8 own artwork · reproduce & frame · Acrylic (machine) · wood panel · black frame' => [...$base, 'source_type' => 'own_artwork', 'width_mm' => 600, 'height_mm' => 600, 'quantity' => 1,
            'own' => ['service' => 'reproduce_and_frame'], 'rights_confirmed' => true, 'artwork_photo' => UploadedFile::fake()->image('mine2.jpg', 1200, 1200),
            'medium_id' => $i['acrylic'], 'substrate_id' => $i['panel'], 'frame_id' => $i['black']],
        'S9 catalogue · Giclée · canvas 38 · floater — cancelled after the token' => [...$base, ...$cat('ART-0004'), 'width_mm' => 600, 'height_mm' => 400, 'quantity' => 1,
            'medium_id' => $i['giclee'], 'substrate_id' => $i['canvas38'], 'frame_id' => $i['floater']],
    ];
}

/** Stock on hand per item, for before/after. */
function stockSnapshot(): array
{
    return StockItem::all()->mapWithKeys(fn (StockItem $s) => [$s->id => $s->quantity])->all();
}

test('lifecycle audit: every artwork source, medium, surface and frame from enquiry to delivered order', function () {
    $report = ['# Lifecycle audit — '.now()->format('d M Y H:i'), ''];
    $problems = [];
    $check = function (bool $ok, string $what) use (&$problems, &$report) {
        $report[] = ($ok ? '- ✅ ' : '- ❌ ').$what;
        if (! $ok) {
            $problems[] = $what;
        }
    };
    $asha = Artist::where('name', 'Asha Menon')->firstOrFail();
    $state = State::where('gst_code', '27')->value('id');

    foreach (scenarios() as $name => $line) {
        $report[] = '';
        $report[] = "## {$name}";
        $cancel = str_starts_with($name, 'S9');

        // ---------- 1. Customer: enquiry with one artwork, submitted ----------
        $this->actingAs($this->customer->user);
        $address = $this->customer->addresses()->create(['kind' => 'delivery', 'line1' => '1 MG Road', 'city' => 'Pune', 'pin_code' => '411001', 'state_id' => $state, 'is_default' => true]);
        $enquiry = $this->customer->enquiries()->create(['project_name' => $name, 'delivery_address_id' => $address->id]);
        $res = $this->post(route('portal.enquiries.lines.store', $enquiry), $line);
        $errors = session('errors')?->getBag('default')->all() ?? [];
        $check($errors === [], 'Customer adds the artwork'.($errors ? ': '.implode(' | ', $errors) : ''));
        if ($errors) {
            continue;
        }
        $this->post(route('portal.enquiries.submit', $enquiry))->assertSessionHasNoErrors();
        $enquiry->refresh();
        $est = $enquiry->estimate_snapshot;
        $check($enquiry->status->value === 'submitted', "Enquiry {$enquiry->reference} submitted");
        $report[] = '- Estimate shown to the customer: '.(($est['mode'] ?? null) === 'hidden' ? 'hidden' : Money::format($est['total_low'] ?? 0).' – '.Money::format($est['total_high'] ?? 0).' incl. GST');

        // ---------- 2. Admin: quote from the enquiry, artist (new artwork), labour + margin, send ----------
        $this->actingAs($this->admin);
        Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getKey()])->callAction('createQuote')->assertHasNoActionErrors();
        $quote = $enquiry->quotes()->firstOrFail();
        $page = Livewire::test(EditQuote::class, ['record' => $quote->getKey()]);
        $key = array_key_first($page->get('data.lines'));
        if ($line['source_type'] === 'custom_creation') {
            $page->set("data.lines.{$key}.artist_id", $asha->id);
        }
        $page->set("data.lines.{$key}.labour_amount", '500')->set("data.lines.{$key}.margin_amount", '3000')->call('save')->assertHasNoFormErrors();
        $ql = $quote->lines()->firstOrFail();
        $b = $ql->breakdown;
        $keys = collect($b['components'])->pluck('key')->all();
        $report[] = '- Cost breakdown per piece: '.collect($b['components'])->map(fn ($c) => $c['key'].' '.Money::format((int) ($c['key'] === 'artwork' ? $c['sell'] : $c['cost'])))->implode(' · ');
        $report[] = '- Cost '.Money::format($ql->unit_cost).' + labour ₹500 + margin ₹3,000 = price '.Money::format($ql->unit_price).' × '.$ql->quantity;

        $medium = isset($line['medium_id']) ? Medium::find($line['medium_id']) : null;
        $frameOnly = ($line['own']['service'] ?? null) === 'frame_only';
        $machine = $medium?->isMachine() && ! $frameOnly;
        $check(in_array('paint', $keys, true) === $machine && in_array('machine', $keys, true) === $machine,
            $machine ? 'Machine medium: paint/ink and machine time are costed' : 'No paint or machine cost (hand-painted / frame only)');
        $check($ql->unit_cost === QuoteBuilder::costOf($b), 'Cost per piece = artwork + materials (+ paint + machine)');
        $check($ql->unit_price === $ql->unit_cost + 50_000 + 300_000, 'Price = cost + labour + margin');
        $check($b['pending'] === [], 'Nothing left to advise'.($b['pending'] ? ': '.implode(', ', $b['pending']) : ''));

        Livewire::test(EditQuote::class, ['record' => $quote->getKey()])->callAction('send', data: ['channels' => ['portal']])->assertHasNoActionErrors();
        $quote->refresh();
        $check($quote->status->value === 'sent', "Quote {$quote->displayNumber()} sent");
        $check($quote->taxable === $quote->items_total + $quote->extras_total - $quote->discount_amount && $quote->grand_total === $quote->taxable + $quote->tax_total,
            'Totals: '.Money::format($quote->items_total).' artworks + '.Money::format($quote->extras_total).' extras = '.Money::format($quote->taxable).' + GST '.Money::format($quote->tax_total).' = '.Money::format($quote->grand_total));
        $check($quote->total_cost === ($ql->unit_cost + $ql->labour_amount) * $ql->quantity, 'Quote cost (for profit) = (cost + labour) × qty = '.Money::format($quote->total_cost));

        // ---------- 3. Customer: approve, place the order with a ₹6,000 token ----------
        $this->actingAs($this->customer->user);
        $this->post(route('portal.enquiries.quotes.approve', [$enquiry, $quote]), ['name' => 'Audit Buyer', 'accept_terms' => true])->assertSessionHasNoErrors();
        $before = stockSnapshot();
        $this->post(route('portal.enquiries.quotes.order', [$enquiry, $quote]), ['token_amount' => 6000])->assertSessionHasNoErrors();
        $order = Order::where('quote_id', $quote->id)->firstOrFail();
        $check($order->grand_total === $quote->grand_total && $order->token_amount === 600_000 && $order->status === OrderStatus::Placed,
            "Order {$order->number} placed: ".Money::format($order->grand_total).', token ₹6,000, balance '.Money::format($order->grand_total - 600_000));

        // Stock taken = what the engine says each piece uses.
        $after = stockSnapshot();
        $moved = StockMovement::where('order_id', $order->id)->with('stockItem.stockable')->get();
        $report[] = '- Stock taken: '.($moved->isEmpty() ? 'nothing' : $moved->map(fn ($m) => $m->stockItem->name().' '.StockItem::formatQuantity(-$m->change, $m->stockItem->unit).($m->shortfall > 0 ? ' (SHORT '.StockItem::formatQuantity($m->shortfall, $m->stockItem->unit).')' : ''))->implode(' · '));
        $expected = app(OrderStock::class)->needs($order);
        $match = collect($expected)->every(fn ($n, $id) => abs(($before[$id] - $after[$id]) - min($n['quantity'], $before[$id])) < 0.011);
        $check($match && $moved->count() === count($expected), 'Every stocked material taken exactly once, in its unit');
        $check(collect($after)->every(fn ($q) => $q >= 0), 'No stock below zero');
        $check(collect($expected)->keys()->diff($moved->pluck('stock_item_id'))->isEmpty(), 'Each movement is linked to the order');
        $paintNeeded = collect($expected)->filter(fn ($n) => $n['item']->unit->value === 'ml');
        $check($paintNeeded->isNotEmpty() === $machine, $machine ? 'Paint/ink taken in ml' : 'No paint/ink taken');

        // ---------- 4. Token: customer sends it, admin confirms → Confirmed ----------
        $this->post(route('portal.enquiries.payments.pay', [$enquiry, $order->tokenPayment]), ['method' => 'upi', 'reference' => 'UPI-'.$order->id, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($this->admin);
        Livewire::test(ListPayments::class)->assertSet('activeTab', 'to_check')
            ->callAction(TestAction::make('receive')->table($order->tokenPayment->fresh()), data: ['method' => 'upi', 'reference' => 'UPI-'.$order->id, 'paid_on' => today()->toDateString()])
            ->assertHasNoActionErrors();
        $order->refresh();
        $check($order->status === OrderStatus::Confirmed && $order->amountPaid() === 600_000, 'Token confirmed → order Confirmed, paid ₹6,000');

        if ($cancel) {
            Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('status', data: ['status' => 'cancelled'])->assertHasNoActionErrors();
            $back = stockSnapshot();
            $check($order->fresh()->status === OrderStatus::Cancelled, 'Order cancelled by staff');
            $check(collect($before)->every(fn ($q, $id) => abs($q - $back[$id]) < 0.011), 'Cancel: every material back in stock');
            $this->actingAs($this->customer->user);
            $this->post(route('portal.enquiries.payments.pay', [$enquiry, $order->finalPayment]), ['method' => 'upi', 'reference' => 'X', 'paid_on' => today()->toDateString()])
                ->assertSessionHasErrors('payment');
            $check(true, 'Cancelled order takes no more payments');
            $report[] = '- Note: ₹6,000 token was received before cancelling — refund is handled outside the app.';

            continue;
        }

        // ---------- 5. Statuses up to delivery ----------
        foreach ([OrderStatus::InProduction, OrderStatus::Dispatched, OrderStatus::Delivered] as $status) {
            Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('status', data: ['status' => $status->value])->assertHasNoActionErrors();
        }
        $order->refresh();
        $check($order->status === OrderStatus::Delivered && $order->delivered_at !== null, 'In production → Dispatched → Delivered (date recorded)');

        // ---------- 6. Full & final: customer sends, admin confirms → Completed ----------
        $this->actingAs($this->customer->user);
        $this->post(route('portal.enquiries.payments.pay', [$enquiry, $order->finalPayment]), ['method' => 'cheque', 'reference' => 'CHQ-'.$order->id, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($this->admin);
        Livewire::test(ListPayments::class)
            ->callAction(TestAction::make('receive')->table($order->finalPayment->fresh()), data: ['method' => 'cheque', 'reference' => 'CHQ-'.$order->id, 'paid_on' => today()->toDateString()])
            ->assertHasNoActionErrors();
        $order->refresh()->load('payments');
        $check($order->status === OrderStatus::Completed && $order->balanceDue() === 0 && $order->amountPaid() === $order->grand_total,
            'Full & final confirmed → Completed, paid '.Money::format($order->amountPaid()).', balance ₹0');
        $check($order->payments->every(fn ($p) => $p->status === PaymentStatus::Received && $p->received_by === $this->admin->id), 'Both payments received, by whom recorded');

        // The thread tells the customer each step.
        $notes = $enquiry->messages()->where('kind', 'system')->pluck('body');
        foreach (['placed', 'Payment received', 'Being made', 'Dispatched', 'Delivered'] as $word) {
            $check($notes->contains(fn ($n) => str_contains($n, $word)), "Thread note: “{$word}”");
        }
        $check($notes->doesntContain(fn ($n) => str_contains($n, 'Not enough stock')), 'Stock shortfalls never shown to the customer');

        // The customer's view at the end.
        $this->actingAs($this->customer->user);
        $this->get(route('portal.enquiries.show', $enquiry))->assertInertia(fn ($p) => $p
            ->where('orders.0.status', 'completed')->where('orders.0.balance', 0)
            ->where('orders.0.payments.0.status', 'received')->where('orders.0.payments.1.status', 'received'));
        $check(true, 'Customer sees the order completed, both payments paid');
    }

    // ---------- Totals across all orders ----------
    $t = OrderMoneyOverview::totals();
    $report[] = '';
    $report[] = '## Totals (Orders / Payments pages; cancelled S9 left out)';
    $report[] = "- {$t['orders']} orders · value ".Money::format($t['value']).' · expenses '.Money::format($t['expenses']).' · received '.Money::format($t['received']).' · profit '.Money::format($t['profit']);
    $completed = Order::where('status', 'completed')->get();
    $check($t['received'] === (int) $completed->sum('grand_total'), 'Received = sum of completed orders');

    $report[] = '';
    $report[] = $problems === [] ? '**No problems found.**' : '**Problems: '.count($problems).'**';
    file_put_contents(storage_path('logs/lifecycle-report.md'), implode("\n", $report)."\n");

    expect($problems)->toBe([]);
});
