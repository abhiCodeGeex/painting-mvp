<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finished pieces ready to sell: one catalogue painting in one fixed size, medium, surface and frame,
 * with its own price, cost and stock (in pieces). Customers buy them straight away ("Buy now").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ready_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('artwork_id')->constrained()->cascadeOnDelete();
            $table->string('code')->unique();
            // The finished (outer) size, as it hangs on the wall.
            $table->unsignedInteger('width_mm');
            $table->unsignedInteger('height_mm');
            $table->foreignId('medium_id')->nullable()->constrained('mediums')->nullOnDelete();
            $table->foreignId('substrate_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('frame_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('mat_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('glazing_id')->nullable()->constrained()->nullOnDelete();
            // Paise. Price before GST; cost (to make it) for profit.
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('cost')->default(0);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('enquiry_lines', function (Blueprint $table) {
            $table->foreignId('ready_piece_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('enquiry_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ready_piece_id');
        });
        Schema::dropIfExists('ready_pieces');
    }
};
