<?php

use Database\Seeders\BackingBoardSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The board behind a framed picture: a master list (cost per m², sheet size, stock in sheets) and the
 * default board for each surface that needs one when framed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backing_boards', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('thickness_mm', 4, 1)->nullable();
            $table->unsignedBigInteger('cost_per_m2')->default(0);
            $table->unsignedInteger('max_sheet_width_mm')->nullable();
            $table->unsignedInteger('max_sheet_height_mm')->nullable();
            // Used for the customer's own artwork framed as it is.
            $table->boolean('is_default')->default(false);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('substrates', function (Blueprint $table) {
            $table->foreignId('backing_board_id')->nullable()->constrained()->nullOnDelete();
        });

        // Existing installs get the starting boards; a fresh database gets them from MasterDataSeeder.
        if (DB::table('substrates')->exists()) {
            (new BackingBoardSeeder)->run();
        }
    }

    public function down(): void
    {
        Schema::table('substrates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('backing_board_id');
        });
        Schema::dropIfExists('backing_boards');
    }
};
