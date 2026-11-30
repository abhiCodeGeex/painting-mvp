<?php

namespace App\Domain\Pricing;

/**
 * Breakdown rows saved before the engine recorded its sums (quantity × rate = amount) only kept them as
 * text, e.g. "50 × 70 cm = 0.35 m² · edge … = 2.4 m" and "₹800.00/m² + ₹90.00/m of edge". This reads the
 * quantities and rates back from that saved text and pairs them up. They are used only when they add up
 * exactly to the saved amount, so a saved quote never shows different money.
 */
class BreakdownParts
{
    /**
     * @param  array<string, mixed>  $component  one saved breakdown row
     * @return list<array<string, mixed>> the row's sums, or [] when they cannot be read back exactly
     */
    public static function fromText(array $component): array
    {
        $key = (string) ($component['key'] ?? '');
        $measure = (string) ($component['measure'] ?? '');
        $rateText = (string) ($component['rate'] ?? '');
        $amount = (int) ($key === 'artwork' ? ($component['sell'] ?? 0) : ($component['cost'] ?? 0));

        // Rates: "₹800.00/m²", "₹90.00/m of edge", "₹50.00 cutting", "₹80.00 per piece", "Listed price ₹10,000.00".
        preg_match_all('/₹([\d,]+(?:\.\d+)?)\s*(\/m²|\/m|per piece| cutting)?/u', $rateText, $r, PREG_SET_ORDER);
        $rates = array_map(fn ($m) => [(int) round((float) str_replace(',', '', $m[1]) * 100), trim($m[2] ?? '')], $r);
        // An optional factor, e.g. " × 1.2 (Premium tier)".
        $factor = preg_match('/×\s*([\d.]+)\s*\(([^)]+)\)\s*$/u', $rateText, $f) ? [(float) $f[1], $f[2]] : null;

        // Quantities after "=": "= 0.35 m²", "= 2.8336 m"; frames keep only the final length (after waste).
        preg_match_all('/=\s*([\d,]+(?:\.\d+)?)\s*(m²|m)\b/u', $measure, $q, PREG_SET_ORDER);
        $qtys = array_map(fn ($m) => [(float) str_replace(',', '', $m[1]), $m[2]], $q);
        if (str_starts_with($key, 'frame') && $qtys !== []) {
            $qtys = [end($qtys)];
        }
        if ($qtys === [] && preg_match('/Perimeter\s*([\d.]+)\s*m\b/u', $measure, $p)) {
            $qtys = [[(float) $p[1], 'm']];
        }

        $parts = [];
        foreach ($rates as $i => [$rate, $unitText]) {
            if ($unitText === 'cutting') {
                $parts[] = PricingEngine::part(1, 'piece', $rate, 'cutting');
            } elseif ($unitText === 'per piece' || str_contains($rateText, 'Listed price')) {
                $parts[] = PricingEngine::part(1, 'piece', $rate);
            } elseif (isset($qtys[$i])) {
                [$qty, $unit] = $qtys[$i];
                $what = $unit === 'm' && str_contains($rateText, 'of edge') ? 'of edge' : (str_starts_with($key, 'frame') ? 'of moulding' : null);
                $parts[] = PricingEngine::part($qty, $unit, $rate, $what, null, $factor[0] ?? 1.0, $factor[1] ?? null);
            } else {
                return [];
            }
        }

        // One rate whose saved length/area was shown rounded (e.g. "2.834 m"): the exact quantity is the saved
        // amount ÷ rate, to the 4 decimals shown — kept only if it multiplies back to the saved amount.
        if (count($parts) === 1 && $parts[0]['unit'] !== 'piece' && $parts[0]['amount'] !== $amount && $parts[0]['rate'] > 0) {
            $p = $parts[0];
            $exact = PricingEngine::part($amount / ($p['rate'] * ($p['factor'] ?? 1.0)), $p['unit'], $p['rate'], $p['what'], $p['note'], $p['factor'] ?? 1.0, $p['factor_label']);
            $parts = [$exact];
        }

        // Mouldings: say what the length includes.
        if (str_starts_with($key, 'frame') && count($parts) === 1) {
            $parts[0]['note'] = 'incl. corners'.(preg_match('/([\d.]+)% waste/', $measure, $w) ? ' and '.(str_contains($w[1], '.') ? rtrim(rtrim($w[1], '0'), '.') : $w[1]).'% extra for cutting' : '');
        }

        return $parts !== [] && array_sum(array_column($parts, 'amount')) === $amount ? $parts : [];
    }
}
