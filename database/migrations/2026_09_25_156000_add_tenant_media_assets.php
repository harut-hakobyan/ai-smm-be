<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_media_assets', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status', 32)->default('active')->index();
            $table->string('kind', 16)->index();
            $table->string('source_type', 32)->index();
            $table->string('disk', 64)->default('local');
            $table->string('path', 1024);
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 120)->index();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('orientation', 32)->nullable()->index();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('sha256', 64)->nullable()->index();
            $table->string('title', 191)->nullable();
            $table->text('alt_text')->nullable();
            $table->json('tags')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('imported_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'kind', 'status', 'created_at'],
                'tenant_media_kind_status_index',
            );
            $table->unique(
                ['tenant_id', 'sha256'],
                'tenant_media_sha256_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_media_assets');
    }
};
