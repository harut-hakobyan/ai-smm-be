<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('social_sales_order_attributions')) {
            return;
        }

        if (! Schema::hasColumn(
            'social_sales_order_attributions',
            'paid_growth_meta_execution_id',
        )) {
            Schema::table('social_sales_order_attributions', function (Blueprint $table): void {
                $table->foreignId('paid_growth_meta_execution_id')
                    ->nullable()
                    ->after('social_campaign_item_id')
                    ->constrained('paid_growth_meta_executions')
                    ->nullOnDelete();

                $table->index(
                    ['tenant_id', 'paid_growth_meta_execution_id'],
                    'sales_attr_tenant_paid_exec_idx',
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('social_sales_order_attributions')
            || ! Schema::hasColumn(
                'social_sales_order_attributions',
                'paid_growth_meta_execution_id',
            )) {
            return;
        }

        Schema::table('social_sales_order_attributions', function (Blueprint $table): void {
            $table->dropIndex('sales_attr_tenant_paid_exec_idx');
            $table->dropConstrainedForeignId('paid_growth_meta_execution_id');
        });
    }
};
