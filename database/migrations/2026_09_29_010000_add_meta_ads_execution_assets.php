<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('meta_ads_connections', function (Blueprint $table): void {
            $table->json('available_pages')->nullable()
                ->after('selected_ad_account_status');
            $table->string('selected_page_id', 64)->nullable()->index()
                ->after('available_pages');
            $table->string('selected_page_name', 191)->nullable()
                ->after('selected_page_id');
            $table->string('selected_instagram_actor_id', 64)->nullable()
                ->after('selected_page_name');
            $table->string('selected_instagram_username', 191)->nullable()
                ->after('selected_instagram_actor_id');
            $table->json('available_pixels')->nullable()
                ->after('selected_instagram_username');
            $table->string('selected_pixel_id', 64)->nullable()->index()
                ->after('available_pixels');
            $table->string('selected_pixel_name', 191)->nullable()
                ->after('selected_pixel_id');
            $table->json('asset_capabilities')->nullable()
                ->after('selected_pixel_name');
            $table->timestamp('assets_last_verified_at')->nullable()
                ->after('asset_capabilities');
        });
    }

    public function down(): void
    {
        Schema::table('meta_ads_connections', function (Blueprint $table): void {
            $table->dropIndex(['selected_page_id']);
            $table->dropIndex(['selected_pixel_id']);
            $table->dropColumn([
                'available_pages',
                'selected_page_id',
                'selected_page_name',
                'selected_instagram_actor_id',
                'selected_instagram_username',
                'available_pixels',
                'selected_pixel_id',
                'selected_pixel_name',
                'asset_capabilities',
                'assets_last_verified_at',
            ]);
        });
    }
};
