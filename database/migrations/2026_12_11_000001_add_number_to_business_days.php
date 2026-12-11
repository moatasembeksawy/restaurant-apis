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
        Schema::table('business_days', function (Blueprint $table): void {
            $table->unsignedInteger('number')->nullable()->after('branch_id');
        });

        $tenantIds = DB::table('business_days')->distinct()->orderBy('tenant_id')->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            $ids = DB::table('business_days')
                ->where('tenant_id', $tenantId)
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids as $index => $id) {
                DB::table('business_days')->where('id', $id)->update([
                    'number' => $index + 1,
                ]);
            }
        }

        Schema::table('business_days', function (Blueprint $table): void {
            $table->unsignedInteger('number')->nullable(false)->change();
            $table->unique(['tenant_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::table('business_days', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'number']);
            $table->dropColumn('number');
        });
    }
};
