<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_knowledge_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32)->index();
            $table->string('title', 191);
            $table->text('content');
            $table->string('language', 16)->nullable()->index();
            $table->json('metadata')->nullable();
            $table->string('source_type', 32)->default('manual')->index();
            $table->string('source_url', 1000)->nullable();
            $table->boolean('active')->default(true)->index();
            $table->timestamp('verified_at')->nullable()->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'active', 'kind'],
                'tenant_knowledge_active_kind_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_knowledge_items');
    }
};
