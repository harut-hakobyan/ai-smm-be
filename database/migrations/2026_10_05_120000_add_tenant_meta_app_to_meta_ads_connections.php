<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('meta_ads_connections', function (Blueprint $table): void {
            $table->string('oauth_mode', 16)->default('platform')->after('tenant_id');
            $table->string('oauth_app_name', 191)->nullable()->after('oauth_mode');
            $table->string('oauth_client_id', 64)->nullable()->after('oauth_app_name');
            $table->text('oauth_client_secret')->nullable()->after('oauth_client_id');
        });
    }

    public function down(): void
    {
        Schema::table('meta_ads_connections', function (Blueprint $table): void {
            $table->dropColumn([
                'oauth_mode',
                'oauth_app_name',
                'oauth_client_id',
                'oauth_client_secret',
            ]);
        });
    }
};
