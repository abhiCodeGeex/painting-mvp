<?php

namespace App\Domain\Pricing;

use App\Domain\Quotes\QuoteBuilder;
use App\Models\Enquiry;
use App\Models\EnquiryLine;
use App\Settings\PricingSettings;

/**
 * The customer-facing version of the pricing engine: selling prices only (never costs or margins),
 * shown as an exact figure or a range depending on the "customer_estimate" setting.
 */
class CustomerEstimate
{
    public function __construct(
        private readonly PricingEngine $engine,
        private readonly GstCalculator $gst,
        private readonly PricingSettings $rules,
    ) {}

    public function mode(): string
    {
        return in_array($this->rules->customer_estimate, ['exact', 'range', 'hidden'], true) ? $this->rules->customer_estimate : 'range';
    }

    /**
     * @return array<string, mixed>
     */
    public function forLine(LineConfig $config, ?Enquiry $enquiry = null): array
    {
        if ($this->mode() === 'hidden') {
            return ['mode' => 'hidden'];
        }

        $r = $this->engine->price($config, $enquiry?->required_by);
        $isRange = $this->mode() === 'range' || $r['estimate']['unit_low'] !== $r['estimate']['unit_high'] && ! $r['complete'];

        return [
            'mode' => $this->mode(),
            'is_range' => $isRange,
            'available' => $r['unit_sell'] > 0,
            'complete' => $r['complete'],
            'pending' => $r['pending'],
            'quantity' => $r['quantity'],
            'unit_price' => $r['unit_price'],
            'line_total' => $r['line_total'],
            'unit_low' => $isRange ? $r['estimate']['unit_low'] : $r['unit_price'],
            'unit_high' => $isRange ? $r['estimate']['unit_high'] : $r['unit_price'],
            'line_low' => $isRange ? $r['estimate']['line_low'] : $r['line_total'],
            'line_high' => $isRange ? $r['estimate']['line_high'] : $r['line_total'],
            'quantity_discount_percent' => $r['quantity_discount_percent'],
            'rush_fee_percent' => $r['rush_fee_percent'],
            // Each row with its sums at selling rates (quantity × rate = amount), never our costs.
            'items' => array_map(fn ($c) => ['label' => $c['key'] === 'backing' ? 'Backing board (estimate)' : $c['label'], 'amount' => $c['sell'], 'parts' => array_map(
                fn ($p) => array_intersect_key($p, array_flip(['qty', 'unit', 'what', 'rate', 'factor', 'factor_label', 'note', 'amount'])),
                $c['sell_parts'] ?? [],
            )], $r['components']),
            // Rows add up to this; then quantity discount, rush fee and rounding give the price per piece.
            'subtotal' => $r['unit_sell'],
            'adjustments' => array_map(fn ($a) => ['label' => $a['label'], 'amount' => $a['amount']], $r['adjustments']),
            // How the range is made: ± this % around the price (null when it comes from the artists' fees).
            'range_percent' => $isRange && $r['artist_fee_range'] === null ? (float) $this->rules->estimate_range_percent : null,
            // A new creation before we choose the artist: their fee is a range across our artists.
            'artist_fee_low' => $r['artist_fee_range'][0] ?? null,
            'artist_fee_high' => $r['artist_fee_range'][1] ?? null,
            'outer_size' => ['width_mm' => $r['dimensions']['outer_w'], 'height_mm' => $r['dimensions']['outer_h']],
        ];
    }

    /**
     * Every line plus the enquiry total with GST for the delivery state.
     *
     * @return array<string, mixed>
     */
    public function forEnquiry(Enquiry $enquiry): array
    {
        if ($this->mode() === 'hidden') {
            return ['mode' => 'hidden', 'lines' => []];
        }

        $enquiry->loadMissing(['lines.finishings', 'deliveryAddress.state', 'customer']);
        $lines = $enquiry->lines->mapWithKeys(fn (EnquiryLine $l) => [$l->id => $this->forLine(LineConfig::fromLine($l), $enquiry)]);

        // Packing, crate, delivery (and installation if asked for), as the quote will add them.
        $extras = QuoteBuilder::defaultExtras($enquiry);
        $extrasTotal = (int) array_sum(array_column($extras, 'amount'));
        $low = (int) $lines->sum('line_low') + $extrasTotal;
        $high = (int) $lines->sum('line_high') + $extrasTotal;
        $state = $enquiry->deliveryAddress?->state?->gst_code;
        $exempt = (bool) $enquiry->customer?->tax_exempt;
        $gstLow = $this->gst->calculate($low, $state, $exempt);
        $gstHigh = $this->gst->calculate($high, $state, $exempt);

        return [
            'mode' => $this->mode(),
            'lines' => $lines->all(),
            'is_range' => $low !== $high,
            'complete' => $lines->every(fn ($l) => $l['complete']),
            'extras' => array_map(fn ($e) => ['name' => $e['name'], 'amount' => $e['amount']], $extras),
            'extras_total' => $extrasTotal,
            'subtotal_low' => $low,
            'subtotal_high' => $high,
            'tax_rate' => $gstLow['rate'],
            'intra_state' => $gstLow['intra_state'],
            'tax_low' => $gstLow['tax'],
            'tax_high' => $gstHigh['tax'],
            'total_low' => $gstLow['grand_total'],
            'total_high' => $gstHigh['grand_total'],
        ];
    }
}
