<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->json('profile_data')->nullable()->after('scopes');
            $table->timestamp('last_synced_at')->nullable()->after('token_expires_at');
            $table->text('sync_error')->nullable()->after('last_synced_at');
        });

        Schema::create('social_media_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_connection_id')->constrained('social_connections')->cascadeOnDelete();
            $table->string('platform', 32)->index();
            $table->string('external_id', 191);
            $table->string('media_type', 32)->nullable();
            $table->text('caption')->nullable();
            $table->text('media_url')->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->text('permalink')->nullable();
            $table->timestamp('published_at')->nullable()->index();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['social_connection_id', 'external_id'], 'social_connection_media_unique');
            $table->index(['tenant_id', 'platform', 'published_at'], 'tenant_platform_published_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_media_items');

        Schema::table('social_connections', function (Blueprint $table): void {
            $table->dropColumn(['profile_data', 'last_synced_at', 'sync_error']);
        });
    }
};
