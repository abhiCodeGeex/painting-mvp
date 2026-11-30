<?php

use Database\Seeders\PaintSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Machine production: each medium is made by machine (priced from paint/ink and machine cost per m²,
 * paints taken from stock) or hand-painted by an artist. The old medium price factor is removed: paint
 * is now costed directly. Paints and inks are stocked in ml.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mediums', function (Blueprint $table) {
            $table->string('method')->default('hand_painted')->after('kind');
            $table->unsignedBigInteger('paint_cost_per_m2')->default(0)->after('method');
            $table->unsignedBigInteger('machine_cost_per_m2')->default(0)->after('paint_cost_per_m2');
            $table->dropColumn('price_factor');
        });

        Schema::create('paints', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('medium_paint', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medium_id')->constrained('mediums')->cascadeOnDelete();
            $table->foreignId('paint_id')->constrained()->cascadeOnDelete();
            $table->decimal('ml_per_m2', 8, 2);
            $table->timestamps();
            $table->unique(['medium_id', 'paint_id']);
        });

        // Existing installs get the starting values; a fresh database gets them from MasterDataSeeder.
        if (DB::table('mediums')->exists()) {
            (new PaintSeeder)->run();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('medium_paint');
        Schema::dropIfExists('paints');
        Schema::table('mediums', function (Blueprint $table) {
            $table->decimal('price_factor', 6, 3)->default(1);
            $table->dropColumn(['method', 'paint_cost_per_m2', 'machine_cost_per_m2']);
        });
    }
};
