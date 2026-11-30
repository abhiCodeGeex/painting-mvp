<?php

namespace App\Domain\Orders;

use App\Domain\Enquiries\EnquiryWorkflow;
use App\Domain\Pricing\GstCalculator;
use App\Domain\Pricing\PricingEngine;
use App\Domain\Quotes\QuoteBuilder;
use App\Domain\Support\DocumentNumber;
use App\Enums\EnquiryStatus;
use App\Enums\QuoteStatus;
use App\Models\Address;
use App\Models\Customer;
use App\Models\Enquiry;
use App\Models\EnquiryLine;
use App\Models\Order;
use App\Models\ReadyPiece;
use App\Models\StockItem;
use App\Models\User;
use App\Settings\PricingSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Buy now" for a ready-made piece: no quotation to prepare. The purchase is recorded the same way as any
 * order — an enquiry, its approved quotation at the piece's fixed price (plus the usual packing &
 * delivery and GST), and the order with the token the customer chose — so orders, payments, statuses,
 * stock and the admin screens all work as for any other order.
 */
class ReadyPieceSale
{
    public function __construct(
        private readonly QuoteBuilder $quotes,
        private readonly OrderService $orders,
        private readonly EnquiryWorkflow $workflow,
        private readonly GstCalculator $gst,
        private readonly PricingSettings $rules,
    ) {}

    /**
     * What buying $quantity would cost, before placing the order (for the Buy now dialog).
     *
     * @return array{unit_price: int, quantity: int, items: int, extras: list<array{name: string, amount: int}>, extras_total: int, taxable: int, tax: int, intra_state: bool, rate: float, cgst: int, sgst: int, igst: int, total: int, minimum_token: int, available: int}
     */
    public function preview(ReadyPiece $piece, Customer $customer, int $quantity, ?Address $address): array
    {
        $enquiry = $this->draftEnquiry($piece, $customer, max(1, $quantity), $address);
        $items = $piece->price * max(1, $quantity);
        $extras = QuoteBuilder::defaultExtras($enquiry);
        $extrasTotal = (int) array_sum(array_column($extras, 'amount'));
        $gst = $this->gst->calculate($items + $extrasTotal, $address?->state?->gst_code, (bool) $customer->tax_exempt);

        return [
            'unit_price' => $piece->price,
            'quantity' => max(1, $quantity),
            'items' => $items,
            'extras' => array_map(fn ($e) => ['name' => $e['name'], 'amount' => $e['amount']], $extras),
            'extras_total' => $extrasTotal,
            'taxable' => $gst['taxable'],
            'tax' => $gst['tax'],
            'intra_state' => $gst['intra_state'],
            'rate' => (float) $gst['rate'],
            'cgst' => $gst['cgst'],
            'sgst' => $gst['sgst'],
            'igst' => $gst['igst'],
            'total' => $gst['grand_total'],
            'minimum_token' => $this->orders->minimumToken($gst['grand_total']),
            'available' => $piece->available(),
        ];
    }

    /** Buys $quantity of the piece for the customer, delivered to $address, paying $token now. */
    public function buy(ReadyPiece $piece, Customer $customer, User $by, int $quantity, Address $address, ?int $token): Order
    {
        if (! $piece->is_active || $piece->trashed()) {
            throw ValidationException::withMessages(['piece' => 'This piece is no longer for sale.']);
        }
        if ($quantity < 1) {
            throw ValidationException::withMessages(['quantity' => 'Choose how many you would like.']);
        }
        if ($address->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['address_id' => 'Choose one of your delivery addresses.']);
        }

        return DB::transaction(function () use ($piece, $customer, $by, $quantity, $address, $token): Order {
            // Lock the stock so two buyers cannot take the last piece twice.
            $stock = StockItem::query()->whereMorphedTo('stockable', $piece)->lockForUpdate()->first();
            $available = (int) floor($stock?->quantity ?? 0);
            if ($available < $quantity) {
                throw ValidationException::withMessages(['quantity' => $available > 0
                    ? "Only {$available} left — please choose {$available} or fewer."
                    : 'Sorry, this piece has just sold out.']);
            }

            $enquiry = $this->draftEnquiry($piece, $customer, $quantity, $address);
            $lines = $enquiry->getRelation('lines');
            $enquiry->unsetRelation('lines');
            $enquiry->reference = DocumentNumber::next('ENQ');
            $enquiry->save();
            $enquiry->lines()->saveMany($lines);
            $line = $enquiry->lines()->sole();

            $quote = $enquiry->quotes()->create([
                'number' => DocumentNumber::next('Q'),
                'version' => 1,
                'status' => QuoteStatus::Draft,
                'lead_time' => 'Ready to ship',
                'payment_terms' => $this->rules->default_payment_terms,
                'terms' => $this->rules->default_quote_terms,
            ]);
            $quote->lines()->create([
                'enquiry_line_id' => $line->id,
                'position' => 1,
                'title' => $piece->artwork->title,
                'spec' => 'Ready-made · '.$piece->summary().' · '.$piece->code,
                'quantity' => $quantity,
                'unit_cost' => $piece->cost,
                'labour_amount' => 0,
                'margin_amount' => max(0, $piece->price - $piece->cost),
                'calculated_unit_price' => $piece->price,
                'unit_price' => $piece->price,
                'breakdown' => self::breakdown($piece),
            ]);
            foreach (QuoteBuilder::defaultExtras($enquiry) as $i => $extra) {
                $quote->extras()->create([...$extra, 'position' => $i + 1, 'inclusion' => 'charged']);
            }
            $this->quotes->recalculate($quote);

            // Bought as it is: the quotation is approved by the purchase itself.
            $quote->refresh()->fill([
                'status' => QuoteStatus::Approved,
                'issue_date' => today(),
                'valid_until' => today(),
                'sent_at' => now(),
                'sent_via' => ['portal'],
                'responded_at' => now(),
                'responded_by' => $by->id,
                'customer_snapshot' => ['name' => $customer->displayName()],
                'response' => ['action' => 'approved', 'name' => $by->name, 'buy_now' => true, 'grand_total' => $quote->grand_total],
            ])->save();
            $quote->addMediaFromString($this->quotes->renderPdf($quote))
                ->usingFileName(str($quote->displayNumber())->slug().'.pdf')
                ->usingName($quote->displayNumber())
                ->toMediaCollection('pdf');

            $this->workflow->recordOrderEvent($enquiry, $by, "Bought ready-made: {$piece->artwork->title} ({$piece->summary()}) × {$quantity} at "
                .Money::format($piece->price).' each.');

            return $this->orders->place($quote, $by, $token);
        });
    }

    /** One breakdown row: the ready-made price; the stock it takes is the piece itself. */
    public static function breakdown(ReadyPiece $piece): array
    {
        return [
            'components' => [[
                'key' => 'ready_piece', 'label' => 'Ready-made piece '.$piece->code, 'measure' => $piece->summary(),
                'rate' => 'Cost to make '.Money::format($piece->cost), 'marked_up' => false, 'cost' => $piece->cost, 'sell' => 0,
                'parts' => [PricingEngine::part(1, 'piece', $piece->cost, 'cost to make')],
            ]],
            'materials' => [['type' => 'ready_piece', 'id' => $piece->id, 'pieces' => 1]],
            'pending' => [],
            'unit_cost' => $piece->cost,
            'unit_price' => $piece->price,
        ];
    }

    /** The enquiry for this purchase (not saved yet), with its one line. */
    private function draftEnquiry(ReadyPiece $piece, Customer $customer, int $quantity, ?Address $address): Enquiry
    {
        $enquiry = new Enquiry([
            'customer_id' => $customer->id,
            'project_name' => 'Ready-made: '.$piece->artwork->title,
            'delivery_address_id' => $address?->id,
            'installation_needed' => false,
            'status' => EnquiryStatus::Approved,
            'reference' => null,
            'submitted_at' => now(),
            'last_customer_activity_at' => now(),
        ]);
        $enquiry->setRelation('lines', collect([new EnquiryLine([
            'position' => 1,
            'source_type' => 'catalog',
            'artwork_id' => $piece->artwork_id,
            'ready_piece_id' => $piece->id,
            'title' => $piece->artwork->title,
            'unit' => 'cm',
            'size_reference' => 'outer',
            'width_mm' => $piece->width_mm,
            'height_mm' => $piece->height_mm,
            'quantity' => $quantity,
            'medium_id' => $piece->medium_id,
            'substrate_id' => $piece->substrate_id,
            'frame_id' => $piece->frame_id,
            'mat_id' => $piece->mat_id,
            'glazing_id' => $piece->glazing_id,
        ])]));

        return $enquiry;
    }
}
