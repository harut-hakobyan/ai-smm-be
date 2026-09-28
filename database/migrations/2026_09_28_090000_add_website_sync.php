<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('website_auto_sync')->default(true)->after('trend_last_refresh_error');
            $table->unsignedSmallInteger('website_sync_interval_hours')->default(24)->after('website_auto_sync');
            $table->timestamp('website_last_attempted_at')->nullable()->after('website_sync_interval_hours');
            $table->timestamp('website_last_synced_at')->nullable()->after('website_last_attempted_at');
            $table->string('website_last_sync_status', 32)->nullable()->after('website_last_synced_at');
            $table->text('website_last_sync_error')->nullable()->after('website_last_sync_status');
        });

        Schema::table('social_source_assets', function (Blueprint $table): void {
            $table->text('source_url')->nullable()->after('source_type');
            $table->string('source_key', 64)->nullable()->after('source_url');
            $table->string('source_hash', 64)->nullable()->after('source_key');
            $table->timestamp('source_synced_at')->nullable()->after('source_hash');

            $table->unique(
                ['tenant_id', 'source_type', 'source_key'],
                'tenant_source_type_key_unique',
            );
            $table->index(
                ['tenant_id', 'source_type', 'source_hash'],
                'tenant_source_hash_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('social_source_assets', function (Blueprint $table): void {
            $table->dropUnique('tenant_source_type_key_unique');
            $table->dropIndex('tenant_source_hash_index');
            $table->dropColumn([
                'source_url',
                'source_key',
                'source_hash',
                'source_synced_at',
            ]);
        });

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'website_auto_sync',
                'website_sync_interval_hours',
                'website_last_attempted_at',
                'website_last_synced_at',
                'website_last_sync_status',
                'website_last_sync_error',
            ]);
        });
    }
};
