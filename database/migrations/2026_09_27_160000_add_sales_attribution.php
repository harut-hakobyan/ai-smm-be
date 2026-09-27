<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('order_number', 191)->nullable()->index();
            $table->string('external_order_id', 191)->nullable()->index();
            $table->string('status', 32)->default('confirmed')->index();
            $table->string('source', 32)->default('manual')->index();
            $table->char('currency', 3)->default('AMD');
            $table->decimal('subtotal', 14, 2)->nullable();
            $table->decimal('total_amount', 14, 2);
            $table->text('customer_name')->nullable();
            $table->text('customer_phone')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('ordered_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamp('cancelled_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'ordered_at'],
                'tenant_sales_order_status_date_index',
            );
        });

        Schema::create('social_sales_order_attributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_sales_order_id')
                ->constrained('social_sales_orders')
                ->cascadeOnDelete();
            $table->foreignId('social_publication_id')
                ->nullable()
                ->constrained('social_publications')
                ->nullOnDelete();
            $table->foreignId('social_inbound_event_id')
                ->nullable()
                ->constrained('social_inbound_events')
                ->nullOnDelete();
            $table->foreignId('social_campaign_item_id')
                ->nullable()
                ->constrained('social_campaign_items')
                ->nullOnDelete();
            $table->string('revenue_opportunity_id', 191)->nullable()->index();
            $table->string('attribution_method', 32)->index();
            $table->string('confidence', 16)->index();
            $table->decimal('weight', 6, 5)->default(1);
            $table->decimal('attributed_revenue', 14, 2)->default(0);
            $table->json('evidence')->nullable();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'social_sales_order_id', 'confidence'],
                'tenant_sales_attribution_order_index',
            );
            $table->index(
                ['tenant_id', 'social_publication_id'],
                'tenant_sales_attribution_publication_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_sales_order_attributions');
        Schema::dropIfExists('social_sales_orders');
    }
};
