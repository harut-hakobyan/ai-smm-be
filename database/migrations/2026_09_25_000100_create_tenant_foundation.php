<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('slug', 191)->unique();
            $table->string('status', 32)->default('active')->index();
            $table->string('timezone', 64)->default('UTC');
            $table->timestamps();
        });

        Schema::create('tenant_user', function (Blueprint $table): void {
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 32)->default('member');
            $table->timestamps();
            $table->primary(['tenant_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });

        Schema::create('business_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('business_name', 160);
            $table->string('industry', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('website', 500)->nullable();
            $table->string('phone', 80)->nullable();
            $table->string('city', 120)->nullable();
            $table->json('languages')->nullable();
            $table->json('goals')->nullable();
            $table->text('brand_tone')->nullable();
            $table->timestamps();
        });

        Schema::create('tenant_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('autopilot_enabled')->default(false);
            $table->boolean('publishing_enabled')->default(false);
            $table->string('approval_mode', 32)->default('approval_required');
            $table->json('default_languages')->nullable();
            $table->timestamps();
        });

        Schema::create('social_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32)->index();
            $table->string('account_id', 191)->nullable();
            $table->string('username', 191)->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->json('scopes')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'platform', 'account_id'], 'tenant_platform_account_unique');
            $table->index(['tenant_id', 'platform', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_connections');
        Schema::dropIfExists('tenant_settings');
        Schema::dropIfExists('business_profiles');
        Schema::dropIfExists('tenant_user');
        Schema::dropIfExists('tenants');
    }
};
