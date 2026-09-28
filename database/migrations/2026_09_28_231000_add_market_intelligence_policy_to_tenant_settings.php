<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('market_auto_refresh')->default(false)
                ->after('trend_last_refresh_error');
            $table->unsignedSmallInteger('market_refresh_interval_hours')->default(24)
                ->after('market_auto_refresh');
            $table->string('market_country', 2)->nullable()
                ->after('market_refresh_interval_hours');
            $table->string('market_region', 120)->nullable()
                ->after('market_country');
            $table->string('market_city', 120)->nullable()
                ->after('market_region');
            $table->timestamp('market_last_attempted_at')->nullable()
                ->after('market_city');
            $table->timestamp('market_last_refreshed_at')->nullable()
                ->after('market_last_attempted_at');
            $table->string('market_last_refresh_status', 32)->nullable()
                ->after('market_last_refreshed_at');
            $table->text('market_last_refresh_error')->nullable()
                ->after('market_last_refresh_status');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'market_auto_refresh',
                'market_refresh_interval_hours',
                'market_country',
                'market_region',
                'market_city',
                'market_last_attempted_at',
                'market_last_refreshed_at',
                'market_last_refresh_status',
                'market_last_refresh_error',
            ]);
        });
    }
};
