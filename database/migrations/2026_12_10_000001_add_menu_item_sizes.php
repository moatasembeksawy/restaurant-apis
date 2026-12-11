<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_item_sizes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->string('name_ar', 100);
            $table->string('name_en', 100)->nullable();
            $table->decimal('price', 10, 2);
            $table->decimal('cost_price', 10, 2)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_available')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('menu_item_id');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('menu_item_size_id')->nullable()->after('menu_item_id')
                ->constrained('menu_item_sizes')->nullOnDelete();
            $table->string('size_name_ar', 100)->nullable()->after('item_name_ar');
        });

        // The new unique index must exist before the old one is dropped: MySQL
        // needs an index led by tenant_id / slot_id to back those foreign keys.
        Schema::table('recipes', function (Blueprint $table): void {
            $table->foreignId('menu_item_size_id')->nullable()->after('menu_item_id')
                ->constrained('menu_item_sizes')->cascadeOnDelete();
            $table->unique(['tenant_id', 'menu_item_id', 'menu_item_size_id', 'ingredient_id'], 'recipes_item_size_ingredient_unique');
            $table->dropUnique(['tenant_id', 'menu_item_id', 'ingredient_id']);
        });

        Schema::table('menu_package_slots', function (Blueprint $table): void {
            $table->foreignId('menu_item_size_id')->nullable()->after('menu_item_id')
                ->constrained('menu_item_sizes')->restrictOnDelete();
        });

        Schema::table('menu_package_slot_options', function (Blueprint $table): void {
            $table->foreignId('menu_item_size_id')->nullable()->after('menu_item_id')
                ->constrained('menu_item_sizes')->restrictOnDelete();
            $table->unique(['slot_id', 'menu_item_id', 'menu_item_size_id'], 'slot_options_item_size_unique');
            $table->dropUnique(['slot_id', 'menu_item_id']);
        });
    }

    public function down(): void
    {
        DB::table('recipes')->whereNotNull('menu_item_size_id')->delete();
        DB::table('menu_package_slot_options')->whereNotNull('menu_item_size_id')->delete();

        Schema::table('menu_package_slot_options', function (Blueprint $table): void {
            $table->unique(['slot_id', 'menu_item_id']);
            $table->dropUnique('slot_options_item_size_unique');
            $table->dropConstrainedForeignId('menu_item_size_id');
        });

        Schema::table('menu_package_slots', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('menu_item_size_id');
        });

        Schema::table('recipes', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'menu_item_id', 'ingredient_id']);
            $table->dropUnique('recipes_item_size_ingredient_unique');
            $table->dropConstrainedForeignId('menu_item_size_id');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('size_name_ar');
            $table->dropConstrainedForeignId('menu_item_size_id');
        });

        Schema::dropIfExists('menu_item_sizes');
    }
};
