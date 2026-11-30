import { AddressDialog } from '@/components/address-dialog';
import { GalleryWall } from '@/components/enquiry/gallery-wall';
import { LineCard } from '@/components/enquiry/line-card';
import { LineEditor } from '@/components/enquiry/line-editor';
import { InertiaForm } from '@/inertia/form';
import { InertiaHead } from '@/inertia/head';
import { pageProps } from '@/inertia/page';
import { InertiaRouter } from '@/inertia/router';
import { AppLayout } from '@/layouts/app-layout';
import { formatDate, formatInrRange } from '@/lib/units';
import type { Address, CatalogOptions, EnquiryDetail, EnquiryEstimate, EnquiryLine, ProjectOptions } from '@/types/portal';
import { UiCheckbox } from '@/ui/checkbox';
import { Confirm } from '@/ui/confirm';
import { FormField } from '@/ui/field';
import { Icon } from '@/ui/icon';
import { UI } from '@/ui/primitives';
import { InputError } from '@/ui/text';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, effect, inject, input, output, signal, untracked, viewChild } from '@angular/core';
import { ArrowLeft, ArrowRight, Check, Copy, LayoutGrid, LoaderCircle, Pencil, Plus, Send, Trash2, UserCog } from 'lucide';

interface Props {
    enquiry: EnquiryDetail;
    options: CatalogOptions;
    projectOptions: ProjectOptions;
    addresses: Address[];
    estimate: EnquiryEstimate;
    /** Set when a staff member is editing the enquiry for the customer. */
    staff: StaffContext | null;
}

interface StaffContext {
    customer_name: string;
    customer_email: string | null;
    admin_url: string;
    admin_list_url: string;
    is_draft: boolean;
    status_label: string;
}

/* ---------------------------- estimate total ---------------------------- */

@Component({
    selector: 'estimate-total',
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        @if (estimate().mode !== 'hidden' && estimate().subtotal_high) {
            <div class="bg-muted/40 ml-auto w-full max-w-sm space-y-1 rounded-xl border p-4 text-sm">
                @if (estimate().extras_total) {
                    <div class="flex justify-between gap-4">
                        <span class="text-muted-foreground">Packing &amp; delivery</span>
                        <span class="tabular-nums">{{ inr(estimate().extras_total!) }}</span>
                    </div>
                }
                <div class="flex justify-between gap-4">
                    <span class="text-muted-foreground">Estimated subtotal</span>
                    <span class="tabular-nums">{{ range(estimate().subtotal_low, estimate().subtotal_high) }}</span>
                </div>
                @if (withTax()) {
                    <div class="flex justify-between gap-4">
                        <span class="text-muted-foreground">{{
                            estimate().intra_state ? 'CGST ' + half() + '% + SGST ' + half() + '%' : 'IGST ' + estimate().tax_rate + '%'
                        }}</span>
                        <span class="tabular-nums">{{ range(estimate().tax_low, estimate().tax_high) }}</span>
                    </div>
                    <div class="flex justify-between gap-4 border-t pt-1 font-semibold">
                        <span>Estimated total</span>
                        <span class="tabular-nums">{{ range(estimate().total_low, estimate().total_high) }}</span>
                    </div>
                }
                <p class="text-muted-foreground pt-1 text-xs">
                    Indicative only{{ withTax() ? '' : ', before GST' }}. Delivery, packing and installation are added in your quotation, which is
                    final.
                </p>
            </div>
        }
    `,
})
export class EstimateTotal {
    readonly estimate = input.required<EnquiryEstimate>();
    readonly withTax = input(false);
    protected half = computed(() => (this.estimate().tax_rate ?? 0) / 2);
    protected readonly range = formatInrRange;
    protected inr = (paise: number) => formatInrRange(paise, paise);
}

/* ---------------------------- step 1: project ---------------------------- */

@Component({
    selector: 'project-step',
    imports: [UI, FormField, UiCheckbox, Icon, InputError, AddressDialog],
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        <form class="space-y-6 rounded-xl border p-5 md:p-6" (submit)="submit($event)">
            <div>
                <h2 class="text-lg font-semibold">Tell us about your project</h2>
                <p class="text-muted-foreground text-sm">This helps us prepare the right quotation.</p>
            </div>

            <div class="grid gap-5 md:grid-cols-2">
                <div class="grid gap-1.5">
                    <label ui-label>Project name</label>
                    <input ui-input placeholder="e.g. New apartment, Hotel lobby" required [form]="form" field="project_name" />
                    <input-error [message]="form.error('project_name')" />
                </div>
                <div class="grid gap-1.5">
                    <label ui-label>Type of space</label>
                    <select ui-select [form]="form" field="project_type">
                        @for (o of projectOptions().project_types; track o.value) {
                            <option [value]="o.value">{{ o.label }}</option>
                        }
                    </select>
                    <input-error [message]="form.error('project_type')" />
                </div>

                <div class="md:col-span-2">
                    <div class="grid gap-1.5">
                        <label ui-label>Delivery address</label>
                        @if (addresses().length > 0) {
                            <div class="grid gap-2 sm:grid-cols-2">
                                @for (a of addresses(); track a.id) {
                                    <button
                                        type="button"
                                        [class]="
                                            'rounded-lg border p-3 text-left text-sm transition ' +
                                            (form.data().delivery_address_id === '' + a.id ? 'border-primary ring-primary ring-2' : 'hover:bg-muted')
                                        "
                                        (click)="form.set('delivery_address_id', '' + a.id)"
                                    >
                                        <div class="font-medium">{{ a.label || a.city }}</div>
                                        <div class="text-muted-foreground text-xs">{{ a.one_line }}</div>
                                    </button>
                                }
                                <button
                                    type="button"
                                    class="text-muted-foreground hover:bg-muted flex items-center justify-center gap-2 rounded-lg border border-dashed p-3 text-sm"
                                    (click)="addressOpen.set(true)"
                                >
                                    <svg [icon]="Plus" class="size-4" /> Add another address
                                </button>
                            </div>
                        } @else {
                            <div>
                                <button ui-button type="button" variant="outline" (click)="addressOpen.set(true)">
                                    <svg [icon]="Plus" class="size-4" /> Add a delivery address
                                </button>
                            </div>
                        }
                        <input-error [message]="form.error('delivery_address_id')" />
                    </div>
                </div>

                <div class="grid gap-1.5">
                    <label ui-label>When do you need it? (optional)</label>
                    <input ui-input type="date" [form]="form" field="required_by" />
                    <input-error [message]="form.error('required_by')" />
                </div>
                <div class="grid gap-1.5">
                    <label ui-label>Budget (optional)</label>
                    <select ui-select [form]="form" field="budget_range">
                        <option value="">Prefer not to say</option>
                        @for (o of projectOptions().budget_ranges; track o.value) {
                            <option [value]="o.value">{{ o.label }}</option>
                        }
                    </select>
                    <input-error [message]="form.error('budget_range')" />
                </div>
                <div class="grid gap-1.5">
                    <label ui-label>How should we contact you?</label>
                    <select ui-select [form]="form" field="preferred_contact">
                        @for (o of projectOptions().preferred_contacts; track o.value) {
                            <option [value]="o.value">{{ o.label }}</option>
                        }
                    </select>
                    <input-error [message]="form.error('preferred_contact')" />
                </div>
                <label class="flex items-center gap-2 self-end pb-2 text-sm">
                    <ui-checkbox [checked]="form.data().installation_needed" (checkedChange)="form.set('installation_needed', $event)" />
                    Please include installation in the quote
                </label>
                <div class="md:col-span-2">
                    <div class="grid gap-1.5">
                        <label ui-label>Notes for our team (optional)</label>
                        <textarea ui-textarea rows="3" placeholder="Deadlines, site access, style ideas…" [form]="form" field="notes"></textarea>
                        <input-error [message]="form.error('notes')" />
                    </div>
                </div>
            </div>

            <div class="flex justify-end">
                <button ui-button type="submit" [disabled]="form.processing()">
                    @if (form.processing()) {
                        <svg [icon]="LoaderCircle" class="size-4 animate-spin" />
                    }
                    Save & continue <svg [icon]="ArrowRight" class="size-4" />
                </button>
            </div>

            <address-dialog [(open)]="addressOpen" [address]="null" [states]="projectOptions().states" [storeUrl]="addressStoreUrl()" />
        </form>
    `,
})
export class ProjectStep {
    readonly enquiry = input.required<EnquiryDetail>();
    readonly projectOptions = input.required<ProjectOptions>();
    readonly addresses = input.required<Address[]>();
    readonly done = output<void>();
    /** The project details were saved in the background (the page shows the new name at once). */
    readonly autosaved = output<string>();

    private router = inject(InertiaRouter);
    protected addressOpen = signal(false);
    /** New addresses belong to the enquiry's customer (also when staff edit it for them). */
    protected addressStoreUrl = computed(() => route('portal.enquiries.addresses.store', this.enquiry().id));
    protected form = new InertiaForm({
        project_name: '',
        project_type: 'home',
        delivery_address_id: '',
        required_by: '',
        budget_range: '',
        installation_needed: false,
        preferred_contact: 'email',
        notes: '',
    });
    protected readonly Plus = Plus;
    protected readonly ArrowRight = ArrowRight;
    protected readonly LoaderCircle = LoaderCircle;

    constructor() {
        let initialised = false;
        effect(() => {
            const e = this.enquiry();
            const addresses = this.addresses();
            if (initialised) return;
            initialised = true;
            // What the server has. Only an address that is still listed counts (one deleted in Settings can't
            // be shown or saved).
            const onServer = {
                project_name: e.project_name,
                project_type: e.project_type ?? 'home',
                delivery_address_id: addresses.some((a) => a.id === e.delivery_address_id) ? String(e.delivery_address_id) : '',
                required_by: e.required_by ?? '',
                budget_range: e.budget_range ?? '',
                installation_needed: e.installation_needed,
                preferred_contact: e.preferred_contact ?? 'email',
                notes: e.notes ?? '',
            };
            this.saved = JSON.stringify(onServer);
            // With no address yet, the first one is pre-selected and, being a change, saved too.
            untracked(() =>
                this.form.setAll({
                    ...onServer,
                    delivery_address_id: onServer.delivery_address_id || (addresses[0] ? String(addresses[0].id) : ''),
                }),
            );
        });

        // "Saved automatically as you go": a moment after the last change, the project details are saved
        // (only once they are valid enough to save — a name is required).
        let autosave: ReturnType<typeof setTimeout> | null = null;
        effect(() => {
            const data = this.form.data();
            if (!this.saved || JSON.stringify(data) === this.saved || !data.project_name.trim()) return;
            if (autosave) clearTimeout(autosave);
            autosave = setTimeout(() => void this.quietSave(), 1200);
        });
        // Closing or reloading the tab with changes not saved yet: the browser asks first.
        const beforeUnload = (e: BeforeUnloadEvent) => {
            if (this.saved && JSON.stringify(this.form.data()) !== this.saved) e.preventDefault();
        };
        window.addEventListener('beforeunload', beforeUnload);
        inject(DestroyRef).onDestroy(() => {
            window.removeEventListener('beforeunload', beforeUnload);
            if (autosave) clearTimeout(autosave);
            // Leaving the step or the page (a link, another step): what was typed is still saved.
            void this.quietSave();
        });

        // A newly added address is selected automatically.
        effect(() => {
            const id = (this.router.page().props as { flash?: { created_address_id?: number | null } }).flash?.created_address_id;
            // Only a delivery address that is listed here (never one that wouldn't show as selected).
            if (id && this.addresses().some((a) => a.id === id)) untracked(() => this.form.set('delivery_address_id', String(id)));
        });
    }

    /** The form as last saved: leaving the step with changes saves them first. */
    private saved = '';

    submit(event: Event): void {
        event.preventDefault();
        this.saveThen(() => this.done.emit(), true);
    }

    /** Saves changes (if any) and then moves on; on a validation error the step stays open with the errors. */
    saveThen(next: () => void, always = false): void {
        if (!always && JSON.stringify(this.form.data()) === this.saved) {
            next();
            return;
        }
        // Remember exactly what was sent: anything typed while it saves still counts as not saved.
        const sent = JSON.stringify(this.form.data());
        this.form.put(route('portal.enquiries.update', this.enquiry().id), {
            preserveScroll: true,
            onSuccess: () => {
                this.saved = sent;
                next();
            },
        });
    }

    /**
     * Background save as you type: a plain request (not a page visit), so it never cancels a link the
     * customer clicks, shows no "Saved." message, and still runs while the page is being left.
     * Resolves false when the details are not valid yet (the errors are shown).
     */
    async quietSave(): Promise<boolean> {
        // One save at a time; one that finishes saves again if the form changed meanwhile (even back to
        // what was saved before the save started).
        if (this.saving) return this.saving.then(() => this.quietSave());
        this.saving = this.sendQuietSave();
        try {
            return await this.saving;
        } finally {
            this.saving = null;
        }
    }

    private saving: Promise<boolean> | null = null;

    private async sendQuietSave(): Promise<boolean> {
        const data = this.form.data();
        const sent = JSON.stringify(data);
        if (!this.saved || sent === this.saved) return true;
        if (!data.project_name.trim()) return false;
        try {
            const xsrf = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '');
            const res = await fetch(route('portal.enquiries.update', this.enquiry().id), {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrf,
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Autosave': '1',
                },
                body: sent,
                credentials: 'same-origin',
                keepalive: true,
            });
            if (res.ok) {
                this.saved = sent;
                this.form.clearErrors();
                this.autosaved.emit(data.project_name);
                // Typed while it saved: save that too (the change watcher may have seen "no change" meanwhile).
                if (JSON.stringify(this.form.data()) !== sent) setTimeout(() => void this.quietSave(), 0);
                return true;
            }
            if (res.status === 422) {
                const json = (await res.json().catch(() => null)) as { errors?: Record<string, string[]> } | null;
                const errors = Object.fromEntries(Object.entries(json?.errors ?? {}).map(([k, v]) => [k, v[0]]));
                this.form.errors.set(errors as never);
            }
        } catch {
            /* offline: the next change (or leaving) tries again */
        }
        return false;
    }
}

/* ---------------------------- the page ---------------------------- */

@Component({
    imports: [InertiaHead, AppLayout, UI, Icon, InputError, LineCard, LineEditor, ProjectStep, EstimateTotal, GalleryWall],
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        <app-layout [breadcrumbs]="breadcrumbs()">
            <inertia-head [title]="staff() ? 'Enquiry for ' + staff()!.customer_name : 'New enquiry'" />
            <div class="mx-auto w-full max-w-5xl space-y-6 p-4 md:p-6">
                @if (staff(); as s) {
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-100"
                        role="status"
                    >
                        <div class="flex items-start gap-2">
                            <svg [icon]="UserCog" class="mt-0.5 size-4 shrink-0" />
                            <div>
                                <div>
                                    Editing for <strong>{{ s.customer_name }}</strong>
                                    @if (s.customer_email) {
                                        <span class="opacity-75">({{ s.customer_email }})</span>
                                    }
                                    as staff
                                </div>
                                <div class="text-xs opacity-75">
                                    @if (s.is_draft) {
                                        Changes are saved to the customer's draft. “Send enquiry” sends it on their behalf.
                                    } @else {
                                        Status: {{ s.status_label }}. Changes to artworks and project details are saved straight away.
                                    }
                                </div>
                            </div>
                        </div>
                        <a ui-button variant="outline" size="sm" [href]="s.admin_url"> <svg [icon]="ArrowLeft" class="size-4" /> Back to admin </a>
                    </div>
                }
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 class="text-2xl font-semibold tracking-tight">{{ projectName() ?? enquiry().project_name }}</h1>
                        <p class="text-muted-foreground text-sm">
                            @if (isDraft()) {
                                Draft — saved automatically as you go. Nothing is sent until you press “Send enquiry”.
                            } @else {
                                {{ enquiry().display_reference }} — already sent. Edits are saved as you go.
                            }
                        </p>
                    </div>
                    @if (isDraft()) {
                        <button ui-button variant="ghost" size="sm" type="button" class="text-muted-foreground" (click)="deleteDraft()">
                            <svg [icon]="Trash2" class="size-4" /> Delete draft
                        </button>
                    }
                </div>

                <ol class="grid grid-cols-3 gap-2">
                    @for (label of steps; track label; let i = $index) {
                        <li>
                            <button
                                type="button"
                                [class]="
                                    'flex w-full items-center gap-2 rounded-lg border px-3 py-2 text-left text-sm transition ' +
                                    (i === step() ? 'border-primary bg-primary/5 font-medium' : 'text-muted-foreground hover:bg-muted')
                                "
                                (click)="goStep(i)"
                            >
                                <span
                                    [class]="
                                        'flex size-6 shrink-0 items-center justify-center rounded-full text-xs ' +
                                        (i < step() ? 'bg-green-600 text-white' : i === step() ? 'bg-primary text-primary-foreground' : 'bg-muted')
                                    "
                                >
                                    @if (i < step()) {
                                        <svg [icon]="Check" class="size-3.5" />
                                    } @else {
                                        {{ i + 1 }}
                                    }
                                </span>
                                <span class="truncate">{{ label }}</span>
                            </button>
                        </li>
                    }
                </ol>

                @switch (step()) {
                    @case (0) {
                        <project-step
                            [enquiry]="enquiry()"
                            [projectOptions]="props().projectOptions"
                            [addresses]="props().addresses"
                            (done)="step.set(1)"
                            (autosaved)="projectName.set($event)"
                        />
                    }
                    @case (1) {
                        <div class="space-y-4">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h2 class="text-lg font-semibold">Artworks in this enquiry</h2>
                                    <p class="text-muted-foreground text-sm">
                                        Add every piece you need — each can be a catalog artwork, a new creation or your own artwork.
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @if (enquiry().lines.length > 1) {
                                        <button ui-button variant="outline" type="button" (click)="galleryOpen.set(true)">
                                            <svg [icon]="LayoutGrid" class="size-4" /> See all on one wall
                                        </button>
                                    }
                                    <button ui-button type="button" (click)="openEditor(null)">
                                        <svg [icon]="Plus" class="size-4" /> Add artwork
                                    </button>
                                </div>
                            </div>

                            @if (enquiry().lines.length === 0) {
                                <button
                                    type="button"
                                    class="text-muted-foreground hover:bg-muted flex w-full flex-col items-center gap-2 rounded-xl border border-dashed p-10"
                                    (click)="openEditor(null)"
                                >
                                    <svg [icon]="Plus" class="size-8" />
                                    <span class="font-medium">Add your first artwork</span>
                                    <span class="text-xs">You'll see a live preview on a wall as you choose.</span>
                                </button>
                            } @else {
                                <div class="grid gap-3 lg:grid-cols-2">
                                    @for (line of enquiry().lines; track line.id; let i = $index) {
                                        <line-card [line]="line" [options]="props().options" [index]="i" [estimate]="lineEstimate(line.id)">
                                            <button ui-button size="sm" variant="outline" type="button" (click)="openEditor(line)">
                                                <svg [icon]="Pencil" class="size-3.5" /> Edit
                                            </button>
                                            <button ui-button size="sm" variant="ghost" type="button" (click)="duplicate(line)">
                                                <svg [icon]="Copy" class="size-3.5" /> Duplicate
                                            </button>
                                            <button ui-button size="sm" variant="ghost" type="button" class="text-red-600" (click)="removeLine(line)">
                                                <svg [icon]="Trash2" class="size-3.5" /> Remove
                                            </button>
                                        </line-card>
                                    }
                                </div>
                            }

                            @if (enquiry().lines.length > 0) {
                                <estimate-total [estimate]="props().estimate" />
                            }

                            <div class="flex justify-between pt-2">
                                <button ui-button variant="outline" type="button" (click)="step.set(0)">
                                    <svg [icon]="ArrowLeft" class="size-4" /> Project
                                </button>
                                <button ui-button type="button" [disabled]="enquiry().lines.length === 0" (click)="step.set(2)">
                                    Review <svg [icon]="ArrowRight" class="size-4" />
                                </button>
                            </div>

                            <line-editor [(open)]="editorOpen" [enquiryId]="enquiry().id" [line]="editing()" [options]="props().options" />
                            <gallery-wall [(open)]="galleryOpen" [lines]="enquiry().lines" [options]="props().options" />
                        </div>
                    }
                    @case (2) {
                        <div class="space-y-5">
                            <div class="grid gap-4 rounded-xl border p-5 md:grid-cols-2">
                                @for (s of summary(); track s.label) {
                                    <div class="flex items-start justify-between gap-2">
                                        <div>
                                            <div class="text-muted-foreground text-xs">{{ s.label }}</div>
                                            <div class="text-sm">{{ s.value }}</div>
                                        </div>
                                        <button
                                            type="button"
                                            class="text-muted-foreground hover:text-foreground"
                                            title="Change"
                                            (click)="step.set(0)"
                                        >
                                            <svg [icon]="Pencil" class="size-3.5" />
                                        </button>
                                    </div>
                                }
                            </div>

                            <div class="space-y-3">
                                <div class="flex items-center justify-between">
                                    <h2 class="text-lg font-semibold">
                                        {{ enquiry().lines.length }} {{ enquiry().lines.length === 1 ? 'artwork' : 'artworks' }}
                                    </h2>
                                    <button ui-button variant="ghost" size="sm" type="button" (click)="step.set(1)">
                                        <svg [icon]="Pencil" class="size-3.5" /> Change
                                    </button>
                                </div>
                                <div class="grid gap-3 lg:grid-cols-2">
                                    @for (line of enquiry().lines; track line.id; let i = $index) {
                                        <line-card [line]="line" [options]="props().options" [index]="i" [estimate]="lineEstimate(line.id)" />
                                    }
                                </div>
                                <estimate-total [estimate]="props().estimate" [withTax]="!!enquiry().delivery_address" />
                            </div>

                            @if (missing().length > 0 || errorList().length > 0) {
                                <div
                                    class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                                >
                                    @if (missing().length > 0) {
                                        <p>Before sending, please add {{ missing().join(' and ') }}.</p>
                                    }
                                    @for (e of errorList(); track e) {
                                        <input-error [message]="e" />
                                    }
                                </div>
                            }

                            <div class="flex flex-col-reverse justify-between gap-3 border-t pt-4 sm:flex-row sm:items-center">
                                <button ui-button variant="outline" type="button" (click)="step.set(1)">
                                    <svg [icon]="ArrowLeft" class="size-4" /> Artworks
                                </button>
                                @if (isDraft()) {
                                    <div class="flex flex-col items-end gap-1">
                                        <button ui-button size="lg" type="button" [disabled]="sending() || missing().length > 0" (click)="send()">
                                            @if (sending()) {
                                                <svg [icon]="LoaderCircle" class="size-4 animate-spin" />
                                            } @else {
                                                <svg [icon]="Send" class="size-4" />
                                            }
                                            {{ staff() ? 'Send enquiry for customer' : 'Send enquiry' }}
                                        </button>
                                        <span class="text-muted-foreground text-xs">
                                            @if (staff()) {
                                                Sent on the customer's behalf. They get the usual confirmation email.
                                            } @else {
                                                We'll review it and reply, usually within one working day.
                                            }
                                        </span>
                                    </div>
                                } @else if (staff(); as s) {
                                    <a ui-button size="lg" [href]="s.admin_url"><svg [icon]="Check" class="size-4" /> Done — back to admin</a>
                                }
                            </div>
                        </div>
                    }
                }
            </div>
        </app-layout>
    `,
})
export default class EditEnquiry {
    protected props = pageProps<Props>();
    private router = inject(InertiaRouter);
    protected enquiry = computed(() => this.props().enquiry);
    protected step = signal(this.props().enquiry.lines.length > 0 ? 1 : 0);
    private projectStep = viewChild(ProjectStep);
    /** The project name as just saved in the background (the page props catch up on the next visit). */
    protected projectName = signal<string | null>(null);

    /** Step tabs: leaving the project step saves its changes first (it says "saved automatically as you go"). */
    protected goStep(i: number): void {
        const project = this.projectStep();
        // Leaving the project step: save it quietly first; with an error the step stays open showing it.
        if (this.step() === 0 && i !== 0 && project) {
            void project.quietSave().then((ok) => {
                if (ok) this.step.set(i);
            });
        } else this.step.set(i);
    }
    protected readonly steps = ['Project', 'Artworks', 'Review & send'];
    protected editing = signal<EnquiryLine | null>(null);
    protected editorOpen = signal(false);
    protected sending = signal(false);

    protected readonly Trash2 = Trash2;
    protected readonly Check = Check;
    protected readonly Plus = Plus;
    protected readonly LayoutGrid = LayoutGrid;
    protected galleryOpen = signal(false);
    protected readonly Pencil = Pencil;
    protected readonly Copy = Copy;
    protected readonly ArrowLeft = ArrowLeft;
    protected readonly ArrowRight = ArrowRight;
    protected readonly Send = Send;
    protected readonly LoaderCircle = LoaderCircle;

    protected staff = computed(() => this.props().staff ?? null);
    protected isDraft = computed(() => this.enquiry().status === 'draft');
    protected readonly UserCog = UserCog;

    // Staff have no "My enquiries" list in the portal: they get back via the banner's admin link.
    protected breadcrumbs = computed(() => {
        const s = this.staff();
        const current = { title: this.enquiry().display_reference, href: route('portal.enquiries.edit', this.enquiry().id) };
        return s
            ? [{ title: s.customer_name, href: current.href }, current]
            : [{ title: 'My enquiries', href: route('portal.enquiries.index') }, current];
    });

    protected summary = computed(() => {
        const e = this.enquiry();
        const rows = [
            { label: 'Project', value: `${e.project_name} · ${e.project_type_label ?? ''}` },
            { label: 'Deliver to', value: e.delivery_address?.one_line ?? 'Not chosen yet' },
            { label: 'Needed by', value: e.required_by ? formatDate(e.required_by) : 'Flexible' },
            { label: 'Budget', value: e.budget_range_label ?? 'Not given' },
            { label: 'Installation', value: e.installation_needed ? 'Yes, please quote it' : 'No' },
        ];
        if (e.notes) rows.push({ label: 'Notes', value: e.notes });
        return rows;
    });

    protected missing = computed(() => {
        const m: string[] = [];
        if (!this.enquiry().delivery_address) m.push('a delivery address (step 1)');
        if (this.enquiry().lines.length === 0) m.push('at least one artwork (step 2)');
        return m;
    });
    protected errorList = computed(() => Object.values(this.props().errors ?? {}));

    protected lineEstimate(id: number) {
        return this.props().estimate.lines[id];
    }

    openEditor(line: EnquiryLine | null): void {
        this.editing.set(line);
        this.editorOpen.set(true);
    }

    duplicate(line: EnquiryLine): void {
        this.router.post(route('portal.enquiries.lines.duplicate', [this.enquiry().id, line.id]), {}, { preserveScroll: true });
    }

    private confirm = inject(Confirm);

    async removeLine(line: EnquiryLine): Promise<void> {
        const ok = await this.confirm.ask({
            title: 'Remove this artwork?',
            message: line.display_title + ' will be taken out of this enquiry.',
            confirm: 'Remove',
            destructive: true,
        });
        if (ok) this.router.delete(route('portal.enquiries.lines.destroy', [this.enquiry().id, line.id]), { preserveScroll: true });
    }

    async deleteDraft(): Promise<void> {
        const ok = await this.confirm.ask({
            title: 'Delete this draft?',
            message: 'The draft and all its artworks will be deleted. This can’t be undone.',
            confirm: 'Delete draft',
            destructive: true,
        });
        if (ok) this.router.delete(route('portal.enquiries.destroy', this.enquiry().id));
    }

    send(): void {
        this.sending.set(true);
        this.router.post(route('portal.enquiries.submit', this.enquiry().id), {}, { onFinish: () => this.sending.set(false) });
    }
}
