import { formatInr, formatInrRange } from '@/lib/units';
import type { EstimatePart, LineEstimate } from '@/types/portal';
import { Icon } from '@/ui/icon';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, effect, inject, input, signal, type Signal } from '@angular/core';
import { ChevronDown, Info, LoaderCircle } from 'lucide';

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * A live estimate; `invalid` when the server rejected the latest options (the price shown would be stale),
 * with the server's first message saying what to fix.
 */
export type LiveEstimate = LineEstimate & { invalid?: boolean; invalid_message?: string };

/**
 * Asks the server for a price whenever the line's options change (debounced).
 * Prices are always calculated on the server so rates and formulas stay private.
 * Call from a component constructor (injection context).
 */
export function liveEstimate(enquiryId: Signal<number>, payload: Signal<Record<string, unknown>>, enabled: Signal<boolean>) {
    const estimate = signal<LiveEstimate | null>(null);
    const loading = signal(false);
    let controller: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;
    /** The options of the price on screen: typing a title or notes doesn't change them, so no new request. */
    let lastBody: string | null = null;
    let retry: ReturnType<typeof setTimeout> | null = null;
    /** The price couldn't be updated: say so, and ask again in a few seconds (once per change). */
    const stale = (ctrl: AbortController) => {
        estimate.update((prev) => ({
            ...(prev ?? ({} as LineEstimate)),
            invalid: true,
            invalid_message: 'Couldn’t update the price — trying again…',
        }));
        const body = lastBody;
        lastBody = null;
        if (retry) clearTimeout(retry);
        retry = setTimeout(() => {
            if (controller === ctrl && body !== null && lastBody === null) {
                lastBody = null;
                bump.update((n) => n + 1);
            }
        }, 4000);
    };
    /** Re-runs the request effect for a retry. */
    const bump = signal(0);

    effect(() => {
        if (!enabled()) {
            // Closed: no request after the fact, and the next line doesn't open on this line's price.
            if (timer) clearTimeout(timer);
            controller?.abort();
            estimate.set(null);
            loading.set(false);
            lastBody = null;
            return;
        }
        const body = JSON.stringify(payload());
        const id = enquiryId();
        bump();
        if (body === lastBody) return;
        lastBody = body;
        if (timer) clearTimeout(timer);
        timer = setTimeout(async () => {
            controller?.abort();
            const ctrl = new AbortController();
            controller = ctrl;
            loading.set(true);
            try {
                const res = await fetch(route('portal.enquiries.estimate', id), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body,
                    signal: ctrl.signal,
                    credentials: 'same-origin',
                });
                if (res.ok) estimate.set(await res.json());
                // Rejected input (e.g. a size out of range): don't leave the last price standing as if it applied,
                // and say what to fix.
                else if (res.status === 422 && controller === ctrl) {
                    const json = (await res.json().catch(() => null)) as { errors?: Record<string, string[]>; message?: string } | null;
                    const first = json?.errors ? Object.values(json.errors)[0]?.[0] : json?.message;
                    estimate.update((prev) => ({ ...(prev ?? ({} as LineEstimate)), invalid: true, invalid_message: first }));
                } else if (controller === ctrl) {
                    // Busy, expired session or a server error: don't show the old price as current; try again.
                    stale(ctrl);
                }
            } catch {
                // Offline (an aborted request is a newer one taking over: nothing to do).
                if (!ctrl.signal.aborted && controller === ctrl) stale(ctrl);
            } finally {
                if (controller === ctrl) loading.set(false);
            }
        }, 350);
    });

    inject(DestroyRef).onDestroy(() => {
        if (timer) clearTimeout(timer);
        if (retry) clearTimeout(retry);
        controller?.abort();
    });

    return { estimate, loading };
}

/** "Estimated price" box under the preview in the artwork editor. */
@Component({
    selector: 'price-estimate-box',
    imports: [Icon],
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        @if (estimate()?.mode !== 'hidden') {
            <div [class]="inline() ? 'relative' : 'bg-background rounded-lg border p-3'">
                <div [class]="'flex justify-between gap-3 ' + (inline() ? 'items-center sm:justify-start sm:gap-4' : 'items-start')">
                    <div class="min-w-0">
                        <div class="text-muted-foreground flex items-center gap-1.5 text-xs">
                            {{ inline() ? 'Estimated price · before GST' : 'Estimated price' }}
                            @if (loading()) {
                                <svg [icon]="LoaderCircle" class="size-3 animate-spin" />
                            }
                        </div>
                        @if (invalid()) {
                            <div class="text-sm text-amber-700 dark:text-amber-400">{{ invalidText() }}</div>
                        } @else if (e(); as est) {
                            <div class="text-lg font-semibold tabular-nums">
                                {{ range(est.unit_low, est.unit_high) }}
                                @if (qty() > 1) {
                                    <span class="text-muted-foreground text-sm font-normal"> each</span>
                                }
                            </div>
                            @if (qty() > 1) {
                                <div [class]="inline() ? 'hidden text-sm tabular-nums sm:block' : 'text-sm tabular-nums'">
                                    {{ qty() }} pieces: <strong>{{ range(est.line_low, est.line_high) }}</strong>
                                    @if (est.quantity_discount_percent) {
                                        <span class="ml-1 text-xs text-green-700 dark:text-green-400"
                                            >incl. {{ est.quantity_discount_percent }}% quantity discount</span
                                        >
                                    }
                                </div>
                            }
                        } @else {
                            <div class="text-muted-foreground text-sm">
                                {{ loading() ? 'Calculating…' : 'Choose an artwork and size to see a price.' }}
                            </div>
                        }
                    </div>
                    @if (!invalid() && e()?.items?.length) {
                        <button
                            type="button"
                            class="text-muted-foreground hover:text-foreground flex shrink-0 items-center gap-1 text-xs"
                            (click)="open.set(!open())"
                        >
                            Details <svg [icon]="ChevronDown" [class]="'size-3.5 transition' + (open() ? ' rotate-180' : '')" />
                        </button>
                    }
                </div>

                @if (!invalid() && e(); as est) {
                    @if (open()) {
                        <div
                            data-test="estimate-breakdown"
                            [class]="
                                inline()
                                    ? 'bg-popover text-popover-foreground absolute bottom-full left-0 z-20 mb-3 max-h-[70vh] w-[26rem] max-w-[calc(100vw-3rem)] overflow-y-auto rounded-lg border p-3 text-xs shadow-lg'
                                    : 'mt-2 border-t pt-2 text-xs'
                            "
                        >
                            <div class="text-muted-foreground mb-1 font-medium">How one piece is priced · before GST</div>
                            <ul class="divide-y">
                                @if (est.artist_fee_low != null) {
                                    <li class="py-1.5">
                                        <div class="flex justify-between gap-3 font-medium">
                                            <span>Artist's fee</span>
                                            <span class="tabular-nums"
                                                >{{ money(est.artist_fee_low) }} – {{ money(est.artist_fee_high ?? est.artist_fee_low) }}</span
                                            >
                                        </div>
                                        <div class="text-muted-foreground">
                                            Lowest to highest of our artists; we confirm your artist in the quotation.
                                        </div>
                                    </li>
                                }
                                @for (item of est.items; track item.label) {
                                    <li class="py-1.5">
                                        <div class="flex justify-between gap-3 font-medium">
                                            <span>{{ item.label }}</span><span class="tabular-nums">{{ money(item.amount) }}</span>
                                        </div>
                                        @for (part of item.parts ?? []; track $index) {
                                            <div class="text-muted-foreground tabular-nums">{{ sum(part) }} = {{ money(part.amount) }}</div>
                                            @if (part.note) {
                                                <div class="text-muted-foreground/80 italic">{{ part.note }}</div>
                                            }
                                        }
                                    </li>
                                }
                            </ul>

                            <div class="mt-1 space-y-1 border-t pt-1.5">
                                @if (est.artist_fee_low != null) {
                                    @let addedLow = (est.subtotal ?? 0) + est.artist_fee_low;
                                    @let addedHigh = (est.subtotal ?? 0) + (est.artist_fee_high ?? est.artist_fee_low);
                                    @if (addedLow !== est.unit_low || addedHigh !== est.unit_high) {
                                        <div class="flex justify-between gap-3">
                                            <span>Rows added up</span>
                                            <span class="tabular-nums">{{ money(addedLow) }} – {{ money(addedHigh) }}</span>
                                        </div>
                                        <div class="text-muted-foreground flex justify-between gap-3">
                                            <span>{{
                                                est.quantity_discount_percent || est.rush_fee_percent
                                                    ? 'With the ' +
                                                      (est.quantity_discount_percent ? est.quantity_discount_percent + '% quantity discount' : '') +
                                                      (est.quantity_discount_percent && est.rush_fee_percent ? ' and ' : '') +
                                                      (est.rush_fee_percent ? est.rush_fee_percent + '% rush fee' : '') +
                                                      ', rounded to the rupee'
                                                    : 'Rounded to the rupee'
                                            }}</span>
                                        </div>
                                    }
                                    <div class="flex justify-between gap-3 font-semibold">
                                        <span>Total per piece</span>
                                        <span class="tabular-nums">{{ money(est.unit_low ?? 0) }} – {{ money(est.unit_high ?? 0) }}</span>
                                    </div>
                                } @else {
                                    <div class="flex justify-between gap-3" [class.font-semibold]="!est.adjustments?.length">
                                        <span>{{ est.adjustments?.length ? 'Rows added up' : 'Total per piece' }}</span>
                                        <span class="tabular-nums">{{ money(est.subtotal ?? 0) }}</span>
                                    </div>
                                    @for (a of est.adjustments ?? []; track a.label) {
                                        <div class="text-muted-foreground flex justify-between gap-3">
                                            <span>{{ a.label }}</span><span class="tabular-nums"
                                                >{{ a.amount < 0 ? '−' : '+' }}{{ money(abs(a.amount)) }}</span
                                            >
                                        </div>
                                    }
                                    @if (est.adjustments?.length) {
                                        <div class="flex justify-between gap-3 font-semibold">
                                            <span>Total per piece</span><span class="tabular-nums">{{ money(est.unit_price ?? 0) }}</span>
                                        </div>
                                    }
                                }
                                @if (qty() > 1 && !est.is_range) {
                                    <div class="flex justify-between gap-3">
                                        <span>{{ qty() }} pieces × {{ money(est.unit_price ?? 0) }}</span
                                        ><span class="tabular-nums">{{ money(est.line_total ?? 0) }}</span>
                                    </div>
                                }
                            </div>

                            @if (est.is_range) {
                                <p class="bg-muted mt-2 rounded-md p-2 leading-snug">
                                    @if (est.range_percent) {
                                        Your estimate {{ range(est.unit_low, est.unit_high) }} is {{ money(est.unit_price ?? 0) }} ±
                                        {{ est.range_percent }}%, to allow for final details. The exact price is in your quotation.
                                    } @else {
                                        Your estimate {{ range(est.unit_low, est.unit_high) }} uses our lowest and highest artist's fee. The exact
                                        price is in your quotation.
                                    }
                                </p>
                            }
                        </div>
                    }
                    @if (pendingText(est); as pending) {
                        <p [class]="'text-muted-foreground mt-2 text-xs' + (inline() ? ' hidden sm:block' : '')">Not included yet: {{ pending }}.</p>
                    }
                    @if (artistPending(est)) {
                        <p [class]="'text-muted-foreground mt-2 text-xs' + (inline() ? ' hidden sm:block' : '')">
                            Includes the range of our artists' fees; we confirm your artist in the quotation.
                        </p>
                    }
                }

                @if (!inline()) {
                    <p class="text-muted-foreground mt-2 flex items-start gap-1 text-[11px] leading-snug">
                        <svg [icon]="Info" class="mt-px size-3 shrink-0" /> Indicative estimate before GST — the final price is in your quotation.
                    </p>
                }
            </div>
        }
    `,
})
export class PriceEstimateBox {
    readonly estimate = input<LineEstimate | null>(null);
    readonly loading = input(false);
    /** Borderless, single-line version for a dialog footer; the breakdown opens as a popover above it. */
    readonly inline = input(false);
    protected open = signal(false);
    protected invalid = computed(() => !!(this.estimate() as LiveEstimate | null)?.invalid);
    /** The server's message in plain words ("The width mm field…" → "The width…"), else a general hint. */
    protected invalidText = computed(() => {
        const m = (this.estimate() as LiveEstimate | null)?.invalid_message;
        return m
            ? m
                  .replace(/ mm field/g, '')
                  .replace(/ id field/g, '')
                  .replace(/_/g, ' ')
            : 'Check the size and options';
    });
    protected e = computed(() => (this.estimate()?.available ? this.estimate() : null));
    protected qty = computed(() => this.estimate()?.quantity ?? 1);
    protected readonly LoaderCircle = LoaderCircle;
    protected readonly ChevronDown = ChevronDown;
    protected readonly Info = Info;
    protected readonly inr = formatInr;
    protected readonly range = formatInrRange;
    protected readonly abs = Math.abs;
    /** Exact money: whole rupees, or to the paisa when there are paise, so every sum adds up as read. */
    protected money = (paise: number) => formatInr(paise, paise % 100 !== 0);

    /** "0.35 m² × ₹1,280 per m²", "2.834 m of moulding × ₹608 per m", "1 piece × ₹130", "₹9,000 listed price × 1" */
    protected sum(p: EstimatePart): string {
        const n = (x: number) => Number(x.toFixed(4)).toLocaleString('en-IN', { maximumFractionDigits: 4 });
        const per: Record<string, string> = { 'm²': ' per m²', m: ' per m', ml: ' per ml' };
        const unit = p.unit === 'piece' ? (p.qty === 1 ? 'piece' : 'pieces') : p.unit;
        const lhs =
            p.unit === '×'
                ? `${this.money(p.rate)} listed price × ${n(p.qty)}`
                : `${n(p.qty)} ${unit}${p.what ? ' ' + p.what : ''} × ${this.money(p.rate)}${per[p.unit] ?? ''}`;
        return lhs + (p.factor ? ` × ${n(p.factor)}${p.factor_label ? ' (' + p.factor_label + ')' : ''}` : '');
    }

    /** Our team picks the artist for a new creation; the estimate already spans our artists' fees. */
    private static readonly ARTIST = 'Choose an artist';

    protected pendingText(est: LineEstimate): string {
        return (est.pending ?? [])
            .filter((p) => p !== PriceEstimateBox.ARTIST)
            .join(', ')
            .toLowerCase();
    }

    protected artistPending(est: LineEstimate): boolean {
        return (est.pending ?? []).includes(PriceEstimateBox.ARTIST);
    }
}

/** Small price line on an artwork card. */
@Component({
    selector: 'line-estimate-tag',
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        @if (show()) {
            <div class="mt-1 text-sm">
                <span class="text-muted-foreground text-xs">Estimate </span>
                <span class="font-medium tabular-nums">{{ range(estimate()!.line_low, estimate()!.line_high) }}</span>
                @if ((estimate()!.quantity ?? 1) > 1) {
                    <span class="text-muted-foreground text-xs"> for {{ estimate()!.quantity }}</span>
                }
                @if (notIncluded(); as missing) {
                    <div class="text-xs text-amber-700 dark:text-amber-400">Not included yet: {{ missing }}</div>
                }
            </div>
        }
    `,
})
export class LineEstimateTag {
    /** What the estimate leaves out (e.g. a frame still to be advised), so a low figure isn't read as the price. */
    protected notIncluded = computed(() =>
        (this.estimate()?.pending ?? [])
            .filter((p) => p !== 'Choose an artist')
            .join(', ')
            .toLowerCase(),
    );
    readonly estimate = input<LineEstimate | undefined>(undefined);
    protected show = computed(() => {
        const e = this.estimate();
        return !!e && e.mode !== 'hidden' && !!e.available;
    });
    protected readonly range = formatInrRange;
}
