<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qr_menu_themes', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 50)->unique();
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('qr_menu_theme_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('qr_menu_theme_id')->constrained('qr_menu_themes')->cascadeOnDelete();
            $table->string('filename', 48);
            $table->string('path');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['qr_menu_theme_id', 'filename']);
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->foreignId('qr_menu_theme_id')
                ->nullable()
                ->after('logo_url')
                ->constrained('qr_menu_themes')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('qr_menu_theme_id');
        });

        Schema::dropIfExists('qr_menu_theme_files');
        Schema::dropIfExists('qr_menu_themes');
    }
};
