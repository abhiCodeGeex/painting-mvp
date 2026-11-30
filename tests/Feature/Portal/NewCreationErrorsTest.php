<?php

use App\Domain\Customers\CustomerAccounts;
use App\Models\Frame;
use App\Models\Medium;
use App\Models\Substrate;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\StateSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * A new creation with a style, mood words and a sketch saves; a sketch the server cannot take is
 * reported against the sketches field with a plain message (the editor shows it there and in its footer).
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    $this->seed([StateSeeder::class, MasterDataSeeder::class, DemoCatalogSeeder::class]);
    $this->customer = app(CustomerAccounts::class)->create(['name' => 'Brief Buyer', 'email' => 'brief@example.com', 'password' => 'password', 'type' => 'individual'], verified: true);
    $this->enquiry = $this->customer->enquiries()->create(['project_name' => 'Family tree']);
    $this->actingAs($this->customer->user);
});

function newCreation(array $overrides = []): array
{
    return [
        'source_type' => 'custom_creation', 'unit' => 'cm', 'size_reference' => 'image', 'width_mm' => 500, 'height_mm' => 700, 'quantity' => 1,
        'brief' => ['description' => 'A family tree with portraits.', 'style' => 'Canvas Paintings', 'mood' => ['calm'], 'usage_rights' => 'private_display'],
        'references' => [UploadedFile::fake()->image('family-tree-template.jpg', 900, 1200)],
        'frame_id' => Frame::where('code', 'FR-WAL-30')->value('id'),
        ...$overrides,
    ];
}

test('a new creation with a style, mood and a sketch saves', function () {
    $this->post(route('portal.enquiries.lines.store', $this->enquiry), newCreation())->assertSessionHasNoErrors();
    expect($this->enquiry->lines()->sole()->custom_brief['style'])->toBe('Canvas Paintings');
});

test('a sketch the server cannot take is reported against the sketches field in plain words', function () {
    $bad = UploadedFile::fake()->create('family-tree-template.avif', 300, 'image/avif');
    $this->post(route('portal.enquiries.lines.store', $this->enquiry), newCreation(['references' => [$bad]]))
        ->assertSessionHasErrors(['references.0' => 'Sketches and reference images must be JPG, PNG, WebP, HEIC or PDF files.']);

    $big = UploadedFile::fake()->image('huge.jpg')->size(25_000);
    $this->post(route('portal.enquiries.lines.store', $this->enquiry), newCreation(['references' => [$big]]))
        ->assertSessionHasErrors(['references.0' => 'Each sketch or reference image must be under 20 MB.']);
    expect($this->enquiry->lines()->count())->toBe(0);
});

test('the estimate for a new creation shows the artist fee range it is made of', function () {
    $est = $this->postJson(route('portal.enquiries.estimate', $this->enquiry), [
        ...newCreation(), 'references' => [], 'substrate_id' => Substrate::where('name', 'Stretched canvas 20 mm')->value('id'),
        'medium_id' => Medium::where('name', 'Oil on canvas – hand-painted by artist')->value('id'),
    ])->assertOk()->json();

    // 50 × 70 cm = 0.35 m² × the lowest and highest artist fee; materials on top.
    expect($est['artist_fee_low'])->toBeGreaterThan(0)
        ->and($est['artist_fee_high'])->toBeGreaterThanOrEqual($est['artist_fee_low'])
        ->and($est['unit_low'])->toBeGreaterThan($est['artist_fee_low'])
        // Hand painting: no ink and no machine time.
        ->and(collect($est['items'])->pluck('label')->implode(' '))->not->toContain('Machine time')->not->toContain('Paint / ink');
});

test('the estimate for a machine-printed new creation has no artist fee, only paint, machine time and materials', function () {
    $est = $this->postJson(route('portal.enquiries.estimate', $this->enquiry), [
        ...newCreation(), 'references' => [], 'substrate_id' => Substrate::where('name', 'Stretched canvas 20 mm')->value('id'),
        'medium_id' => Medium::where('name', 'Oil on canvas')->value('id'), // machine
    ])->assertOk()->json();

    $labels = collect($est['items'])->pluck('label')->implode(' | ');
    expect($est['artist_fee_low'])->toBeNull()
        ->and($labels)->toContain('Paint / ink: Oil on canvas')->toContain('Machine time')
        ->and($est['pending'])->not->toContain('Choose an artist');
});
