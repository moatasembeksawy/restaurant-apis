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
        Schema::table('staff_shifts', function (Blueprint $table): void {
            $table->unsignedInteger('number')->nullable()->after('tenant_id');
        });

        $tenantIds = DB::table('staff_shifts')->distinct()->orderBy('tenant_id')->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            $ids = DB::table('staff_shifts')
                ->where('tenant_id', $tenantId)
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids as $index => $id) {
                DB::table('staff_shifts')->where('id', $id)->update([
                    'number' => $index + 1,
                ]);
            }
        }

        Schema::table('staff_shifts', function (Blueprint $table): void {
            $table->unsignedInteger('number')->nullable(false)->change();
            $table->unique(['tenant_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::table('staff_shifts', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'number']);
            $table->dropColumn('number');
        });
    }
};
