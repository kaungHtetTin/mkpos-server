<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Keep this set small: tenant list ordering plus the shared sales report.
    // Status must not interrupt date ordering on the unfiltered history indexes.
    private const INDEXES = [
        'products' => [
            'products_business_active_name_id_index' => ['business_id', 'is_active', 'name', 'id'],
        ],
        'sales' => [
            'sales_business_created_id_index' => ['business_id', 'created_at', 'id'],
            'sales_business_status_created_id_index' => ['business_id', 'status', 'created_at', 'id'],
        ],
        'purchases' => [
            'purchases_business_created_id_index' => ['business_id', 'created_at', 'id'],
        ],
        'customer_payments' => [
            'customer_payments_business_created_id_index' => ['business_id', 'created_at', 'id'],
        ],
        'shop_chat_messages' => [
            'shop_chat_messages_thread_id_id_index' => ['thread_id', 'id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $tableName => $indexes) {
            Schema::table($tableName, function (Blueprint $table) use ($indexes) {
                foreach ($indexes as $name => $columns) {
                    $table->index($columns, $name);
                }
            });
        }
    }

    public function down(): void
    {
        // InnoDB may discard an automatically created FK index once a composite
        // index supports it. Restore that support before removing our index.
        $hasBusinessIndex = collect(Schema::getIndexes('customer_payments'))
            ->contains(fn (array $index) => $index['name'] !== 'customer_payments_business_created_id_index'
                && ($index['columns'][0] ?? null) === 'business_id');
        if (! $hasBusinessIndex) {
            Schema::table('customer_payments', fn (Blueprint $table) => $table->index('business_id', 'customer_payments_business_id_foreign'));
        }

        foreach (array_reverse(self::INDEXES, true) as $tableName => $indexes) {
            Schema::table($tableName, function (Blueprint $table) use ($indexes) {
                foreach (array_keys($indexes) as $name) {
                    $table->dropIndex($name);
                }
            });
        }
    }
};
