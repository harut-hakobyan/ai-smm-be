<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('trend_auto_refresh')
                ->default(true)
                ->after('critic_max_revisions');
            $table->unsignedTinyInteger('trend_refresh_interval_hours')
                ->default(12)
                ->after('trend_auto_refresh');
            $table->timestamp('trend_last_attempted_at')
                ->nullable()
                ->after('trend_refresh_interval_hours');
            $table->timestamp('trend_last_refreshed_at')
                ->nullable()
                ->after('trend_last_attempted_at');
            $table->string('trend_last_refresh_status', 32)
                ->nullable()
                ->after('trend_last_refreshed_at');
            $table->text('trend_last_refresh_error')
                ->nullable()
                ->after('trend_last_refresh_status');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'trend_auto_refresh',
                'trend_refresh_interval_hours',
                'trend_last_attempted_at',
                'trend_last_refreshed_at',
                'trend_last_refresh_status',
                'trend_last_refresh_error',
            ]);
        });
    }
};
