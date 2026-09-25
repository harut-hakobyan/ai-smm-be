<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_source_assets', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status', 32)->default('active')->index();
            $table->string('asset_type', 16)->index();
            $table->string('source_type', 32)->default('upload')->index();
            $table->string('disk', 32)->default('local');
            $table->text('path');
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('orientation', 32)->nullable()->index();
            $table->string('title', 191)->nullable();
            $table->text('alt_text')->nullable();
            $table->json('tags')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'asset_type', 'created_at'],
                'tenant_source_asset_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_source_assets');
    }
};
