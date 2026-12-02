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
        if (! Schema::hasTable('inventories')) {
            Schema::create('inventories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('name');
                $table->string('name_ar')->nullable();
                $table->string('code', 32)->nullable();
                $table->boolean('allow_negative_stock')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'code']);
                $table->index(['tenant_id', 'branch_id']);
            });
        }

        if (! Schema::hasTable('inventory_user')) {
            Schema::create('inventory_user', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('inventory_id')->constrained('inventories')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['inventory_id', 'user_id']);
            });
        }

        if (! Schema::hasColumn('branches', 'sales_inventory_id')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->foreignId('sales_inventory_id')
                    ->nullable()
                    ->after('is_default')
                    ->constrained('inventories')
                    ->nullOnDelete();
            });
        }

        $this->createBranchInventories();
        $this->createTenantMainInventories();

        $this->moveToInventory('inventory_stocks', 'branch_id', 'inventory_id', dropSource: true, onDelete: 'restrict');
        $this->ensureUnique('inventory_stocks', ['tenant_id', 'inventory_id', 'ingredient_id'], 'inventory_stocks_inventory_ingredient_unique');

        $this->moveToInventory('stock_movements', 'branch_id', 'inventory_id', dropSource: false, onDelete: 'restrict');
        $this->ensureIndex('stock_movements', ['inventory_id', 'ingredient_id', 'created_at'], 'stock_movements_inventory_ingredient_created_index');

        $this->moveToInventory('stock_transfers', 'from_branch_id', 'from_inventory_id', dropSource: true, onDelete: 'restrict');
        $this->moveToInventory('stock_transfers', 'to_branch_id', 'to_inventory_id', dropSource: true, onDelete: 'restrict');

        if (! Schema::hasColumn('stock_transfers', 'business_day_id')) {
            Schema::table('stock_transfers', function (Blueprint $table): void {
                $table->foreignId('business_day_id')
                    ->nullable()
                    ->after('to_inventory_id')
                    ->constrained('business_days')
                    ->nullOnDelete();
            });
        }

        $this->moveToInventory('purchase_orders', 'branch_id', 'inventory_id', dropSource: true, onDelete: 'restrict');
        $this->moveToInventory('stock_counts', 'branch_id', 'inventory_id', dropSource: true, onDelete: 'cascade');
    }

    public function down(): void
    {
        $this->restoreBranchColumn('stock_counts', 'inventory_id', 'branch_id', nullable: false);
        $this->restoreBranchColumn('purchase_orders', 'inventory_id', 'branch_id', nullable: false);

        if (Schema::hasColumn('stock_transfers', 'business_day_id')) {
            Schema::table('stock_transfers', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('business_day_id');
            });
        }

        $this->restoreBranchColumn('stock_transfers', 'to_inventory_id', 'to_branch_id', nullable: false);
        $this->restoreBranchColumn('stock_transfers', 'from_inventory_id', 'from_branch_id', nullable: false);

        if (Schema::hasColumn('stock_movements', 'inventory_id')) {
            $this->dropForeignKeysOnColumn('stock_movements', 'inventory_id');
            $this->dropIndexesOnColumn('stock_movements', 'inventory_id');
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->dropColumn('inventory_id');
            });
        }

        $this->dropIndexIfExists('inventory_stocks', 'inventory_stocks_inventory_ingredient_unique');
        $this->restoreBranchColumn('inventory_stocks', 'inventory_id', 'branch_id', nullable: true);
        $this->ensureUnique('inventory_stocks', ['tenant_id', 'branch_id', 'ingredient_id'], 'inventory_stocks_branch_ingredient_unique');

        if (Schema::hasColumn('branches', 'sales_inventory_id')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('sales_inventory_id');
            });
        }

        Schema::dropIfExists('inventory_user');
        Schema::dropIfExists('inventories');
    }

    private function createBranchInventories(): void
    {
        $now = now();

        DB::statement('
            INSERT INTO inventories (tenant_id, branch_id, name, name_ar, allow_negative_stock, is_active, created_at, updated_at)
            SELECT b.tenant_id, b.id, b.name, b.name_ar, 1, 1, ?, ?
            FROM branches b
            WHERE NOT EXISTS (SELECT 1 FROM inventories i WHERE i.branch_id = b.id)
        ', [$now, $now]);

        DB::statement('
            UPDATE branches b
            INNER JOIN (
                SELECT branch_id, MIN(id) AS id FROM inventories WHERE branch_id IS NOT NULL GROUP BY branch_id
            ) i ON i.branch_id = b.id
            SET b.sales_inventory_id = i.id
            WHERE b.sales_inventory_id IS NULL
        ');
    }

    /**
     * Rows that were never tied to a branch become a standalone "Main inventory" per tenant.
     */
    private function createTenantMainInventories(): void
    {
        $sources = [];

        foreach (['inventory_stocks' => 'branch_id', 'stock_movements' => 'branch_id'] as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                $sources[] = "SELECT DISTINCT tenant_id FROM {$table} WHERE {$column} IS NULL";
            }
        }

        if ($sources === []) {
            return;
        }

        $now = now();
        $union = implode(' UNION ', $sources);

        DB::statement("
            INSERT INTO inventories (tenant_id, branch_id, name, name_ar, code, allow_negative_stock, is_active, created_at, updated_at)
            SELECT t.tenant_id, NULL, 'Main inventory', 'المخزن الرئيسي', 'MAIN', 1, 1, ?, ?
            FROM ({$union}) t
            WHERE NOT EXISTS (
                SELECT 1 FROM inventories i WHERE i.tenant_id = t.tenant_id AND i.branch_id IS NULL AND i.code = 'MAIN'
            )
        ", [$now, $now]);
    }

    private function moveToInventory(string $table, string $branchColumn, string $inventoryColumn, bool $dropSource, string $onDelete): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        if (! Schema::hasColumn($table, $inventoryColumn)) {
            Schema::table($table, function (Blueprint $blueprint) use ($inventoryColumn, $branchColumn): void {
                $blueprint->unsignedBigInteger($inventoryColumn)->nullable()->after($branchColumn);
            });
        }

        if (Schema::hasColumn($table, $branchColumn)) {
            DB::statement("
                UPDATE {$table} t
                INNER JOIN branches b ON b.id = t.{$branchColumn}
                SET t.{$inventoryColumn} = b.sales_inventory_id
                WHERE t.{$inventoryColumn} IS NULL
            ");

            DB::statement("
                UPDATE {$table} t
                INNER JOIN inventories i
                    ON i.tenant_id = t.tenant_id AND i.branch_id IS NULL AND i.code = 'MAIN'
                SET t.{$inventoryColumn} = i.id
                WHERE t.{$inventoryColumn} IS NULL AND t.{$branchColumn} IS NULL
            ");
        }

        DB::statement("ALTER TABLE `{$table}` MODIFY `{$inventoryColumn}` BIGINT UNSIGNED NOT NULL");

        if (! $this->foreignExists($table, $inventoryColumn)) {
            Schema::table($table, function (Blueprint $blueprint) use ($inventoryColumn, $onDelete): void {
                $foreign = $blueprint->foreign($inventoryColumn)->references('id')->on('inventories');
                $onDelete === 'cascade' ? $foreign->cascadeOnDelete() : $foreign->restrictOnDelete();
            });
        }

        $this->ensureIndex($table, ['tenant_id', $inventoryColumn], "{$table}_tenant_{$inventoryColumn}_index");

        if ($dropSource && Schema::hasColumn($table, $branchColumn)) {
            $this->dropForeignKeysOnColumn($table, $branchColumn);
            $this->dropIndexesOnColumn($table, $branchColumn);

            Schema::table($table, function (Blueprint $blueprint) use ($branchColumn): void {
                $blueprint->dropColumn($branchColumn);
            });
        }
    }

    private function restoreBranchColumn(string $table, string $inventoryColumn, string $branchColumn, bool $nullable): void
    {
        if (! Schema::hasColumn($table, $inventoryColumn)) {
            return;
        }

        if (! Schema::hasColumn($table, $branchColumn)) {
            Schema::table($table, function (Blueprint $blueprint) use ($branchColumn, $inventoryColumn): void {
                $blueprint->foreignId($branchColumn)->nullable()->after($inventoryColumn)->constrained('branches')->cascadeOnDelete();
            });
        }

        DB::statement("
            UPDATE {$table} t
            INNER JOIN inventories i ON i.id = t.{$inventoryColumn}
            SET t.{$branchColumn} = i.branch_id
        ");

        if (! $nullable) {
            DB::statement("DELETE FROM {$table} WHERE {$branchColumn} IS NULL");
            DB::statement("ALTER TABLE `{$table}` MODIFY `{$branchColumn}` BIGINT UNSIGNED NOT NULL");
        }

        $this->ensureIndex($table, ['tenant_id', $branchColumn], "{$table}_tenant_{$branchColumn}_index");
        $this->dropForeignKeysOnColumn($table, $inventoryColumn);
        $this->dropIndexesOnColumn($table, $inventoryColumn);

        Schema::table($table, function (Blueprint $blueprint) use ($inventoryColumn): void {
            $blueprint->dropColumn($inventoryColumn);
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function ensureUnique(string $table, array $columns, string $index): void
    {
        if ($this->indexExists($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $index): void {
            $blueprint->unique($columns, $index);
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function ensureIndex(string $table, array $columns, string $index): void
    {
        if ($this->indexExists($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $index): void {
            $blueprint->index($columns, $index);
        });
    }

    private function foreignExists(string $table, string $column): bool
    {
        return DB::selectOne(
            'SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL
             LIMIT 1',
            [$table, $column],
        ) !== null;
    }

    private function dropForeignKeysOnColumn(string $table, string $column): void
    {
        $rows = DB::select(
            'SELECT DISTINCT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column],
        );

        foreach ($rows as $row) {
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$row->CONSTRAINT_NAME}`");
        }
    }

    private function dropIndexesOnColumn(string $table, string $column): void
    {
        $rows = DB::select(
            'SELECT DISTINCT INDEX_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?
               AND INDEX_NAME != ?',
            [$table, $column, 'PRIMARY'],
        );

        foreach ($rows as $row) {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$row->INDEX_NAME}`");
        }
    }

    private function dropIndexIfExists(string $table, string $index): void
    {
        if ($this->indexExists($table, $index)) {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`");
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::selectOne(
            'SELECT INDEX_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND INDEX_NAME = ?
             LIMIT 1',
            [$table, $index],
        ) !== null;
    }
};
