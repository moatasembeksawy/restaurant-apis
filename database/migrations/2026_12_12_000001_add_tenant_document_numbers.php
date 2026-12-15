<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = [
        'purchase_orders',
        'stock_transfers',
        'stock_counts',
        'invoices',
        'expenses',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->unsignedInteger('number')->nullable()->after('tenant_id');
            });

            $this->backfill($table);

            Schema::table($table, function (Blueprint $table): void {
                $table->unsignedInteger('number')->nullable(false)->change();
                $table->unique(['tenant_id', 'number']);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropUnique(['tenant_id', 'number']);
                $table->dropColumn('number');
            });
        }
    }

    private function backfill(string $table): void
    {
        $tenantIds = DB::table($table)->distinct()->orderBy('tenant_id')->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            $ids = DB::table($table)
                ->where('tenant_id', $tenantId)
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids as $index => $id) {
                DB::table($table)->where('id', $id)->update([
                    'number' => $index + 1,
                ]);
            }
        }
    }
};
