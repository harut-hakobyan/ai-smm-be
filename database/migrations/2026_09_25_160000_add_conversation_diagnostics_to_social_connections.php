<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->timestamp('last_webhook_at')->nullable()->after('last_synced_at');
            $table->timestamp('last_conversation_reconciled_at')->nullable()->after('last_webhook_at');
            $table->json('conversation_reconcile_stats')->nullable()->after('last_conversation_reconciled_at');
            $table->text('conversation_reconcile_error')->nullable()->after('conversation_reconcile_stats');
            $table->json('webhook_subscribed_fields')->nullable()->after('conversation_reconcile_error');
            $table->timestamp('webhook_subscription_checked_at')->nullable()->after('webhook_subscribed_fields');
        });
    }

    public function down(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->dropColumn([
                'last_webhook_at',
                'last_conversation_reconciled_at',
                'conversation_reconcile_stats',
                'conversation_reconcile_error',
                'webhook_subscribed_fields',
                'webhook_subscription_checked_at',
            ]);
        });
    }
};
