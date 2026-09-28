<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('meta_ads_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 32)->default('pending')->index();
            $table->string('meta_user_id', 64)->nullable();
            $table->string('meta_user_name', 191)->nullable();
            $table->text('access_token')->nullable();
            $table->string('token_type', 32)->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->json('requested_scopes')->nullable();
            $table->json('permissions')->nullable();
            $table->json('available_ad_accounts')->nullable();
            $table->string('selected_ad_account_id', 64)->nullable()->index();
            $table->string('selected_ad_account_name', 191)->nullable();
            $table->string('selected_ad_account_currency', 8)->nullable();
            $table->string('selected_ad_account_timezone', 191)->nullable();
            $table->integer('selected_ad_account_status')->nullable();
            $table->json('capabilities')->nullable();
            $table->json('diagnostics')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_ads_connections');
    }
};
