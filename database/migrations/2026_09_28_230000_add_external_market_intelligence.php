<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('market_intelligence_runs')) {
            Schema::create('market_intelligence_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->uuid('uuid')->unique();
                $table->string('status', 32)->default('queued');
                $table->string('trigger', 32)->default('manual');
                $table->string('market_country', 2)->nullable();
                $table->string('market_region', 120)->nullable();
                $table->string('market_city', 120)->nullable();
                $table->string('industry', 191)->nullable();
                $table->string('category', 191)->nullable();
                $table->unsignedSmallInteger('sources_count')->default(0);
                $table->unsignedSmallInteger('signals_count')->default(0);
                $table->unsignedSmallInteger('opportunities_count')->default(0);
                $table->decimal('confidence', 5, 2)->nullable();
                $table->json('request')->nullable();
                $table->json('summary')->nullable();
                $table->text('error')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(
                    ['tenant_id', 'status', 'created_at'],
                    'market_runs_tenant_status_created_idx',
                );
                $table->index(
                    ['tenant_id', 'completed_at'],
                    'market_runs_tenant_completed_idx',
                );
            });
        }

        if (! Schema::hasTable('market_source_evidence')) {
            Schema::create('market_source_evidence', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('market_intelligence_run_id')
                    ->constrained('market_intelligence_runs')
                    ->cascadeOnDelete();
                $table->string('source_type', 40);
                $table->string('source_name', 191)->nullable();
                $table->string('source_url', 2048);
                $table->string('source_hash', 64);
                $table->string('title', 500)->nullable();
                $table->text('excerpt')->nullable();
                $table->timestamp('published_at')->nullable();
                $table->timestamp('observed_at')->nullable();
                $table->decimal('credibility_score', 5, 2)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(
                    ['market_intelligence_run_id', 'source_hash'],
                    'market_source_run_hash_unique',
                );
                $table->index(
                    ['tenant_id', 'source_type'],
                    'market_source_tenant_type_idx',
                );
            });
        }

        if (! Schema::hasTable('market_intelligence_signals')) {
            Schema::create('market_intelligence_signals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('market_intelligence_run_id')
                    ->constrained('market_intelligence_runs')
                    ->cascadeOnDelete();
                $table->string('signal_type', 48);
                $table->string('subject_key', 191)->nullable();
                $table->string('title', 500);
                $table->string('direction', 24)->default('unknown');
                $table->decimal('score', 6, 2)->nullable();
                $table->decimal('confidence', 5, 2)->nullable();
                $table->text('insight')->nullable();
                $table->json('evidence_source_ids')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('observed_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->index(
                    ['tenant_id', 'signal_type', 'created_at'],
                    'market_signals_tenant_type_created_idx',
                );
                $table->index(
                    ['tenant_id', 'subject_key'],
                    'market_signals_tenant_subject_idx',
                );
            });
        }

        if (! Schema::hasTable('market_opportunities')) {
            Schema::create('market_opportunities', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('market_intelligence_run_id')
                    ->constrained('market_intelligence_runs')
                    ->cascadeOnDelete();
                $table->uuid('uuid')->unique();
                $table->string('status', 32)->default('active');
                $table->string('opportunity_type', 48);
                $table->string('product_key', 191)->nullable();
                $table->string('product_name', 300)->nullable();
                $table->string('commercial_goal', 48)->nullable();
                $table->decimal('demand_score', 6, 2)->nullable();
                $table->decimal('competition_score', 6, 2)->nullable();
                $table->decimal('product_fit_score', 6, 2)->nullable();
                $table->decimal('timing_score', 6, 2)->nullable();
                $table->decimal('opportunity_score', 6, 2)->nullable();
                $table->decimal('confidence', 5, 2)->nullable();
                $table->text('audience_hypothesis')->nullable();
                $table->text('offer_hypothesis')->nullable();
                $table->text('creative_hypothesis')->nullable();
                $table->text('recommended_action')->nullable();
                $table->json('evidence')->nullable();
                $table->json('constraints')->nullable();
                $table->timestamp('valid_until')->nullable();
                $table->timestamp('acted_at')->nullable();
                $table->timestamps();

                $table->index(
                    ['tenant_id', 'status', 'opportunity_score'],
                    'market_opps_tenant_status_score_idx',
                );
                $table->index(
                    ['tenant_id', 'product_key'],
                    'market_opps_tenant_product_idx',
                );
                $table->index(
                    ['tenant_id', 'valid_until'],
                    'market_opps_tenant_valid_idx',
                );
            });
        }

        $this->ensureIndex(
            'market_intelligence_runs',
            ['tenant_id', 'status', 'created_at'],
            'market_runs_tenant_status_created_idx',
        );
        $this->ensureIndex(
            'market_intelligence_runs',
            ['tenant_id', 'completed_at'],
            'market_runs_tenant_completed_idx',
        );
        $this->ensureIndex(
            'market_source_evidence',
            ['tenant_id', 'source_type'],
            'market_source_tenant_type_idx',
        );
        $this->ensureIndex(
            'market_intelligence_signals',
            ['tenant_id', 'signal_type', 'created_at'],
            'market_signals_tenant_type_created_idx',
        );
        $this->ensureIndex(
            'market_intelligence_signals',
            ['tenant_id', 'subject_key'],
            'market_signals_tenant_subject_idx',
        );
        $this->ensureIndex(
            'market_opportunities',
            ['tenant_id', 'status', 'opportunity_score'],
            'market_opps_tenant_status_score_idx',
        );
        $this->ensureIndex(
            'market_opportunities',
            ['tenant_id', 'product_key'],
            'market_opps_tenant_product_idx',
        );
        $this->ensureIndex(
            'market_opportunities',
            ['tenant_id', 'valid_until'],
            'market_opps_tenant_valid_idx',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('market_opportunities');
        Schema::dropIfExists('market_intelligence_signals');
        Schema::dropIfExists('market_source_evidence');
        Schema::dropIfExists('market_intelligence_runs');
    }

    /**
     * Ensure the desired index exists by column sequence rather than by name.
     * This lets a deployment resume safely after MySQL partially applied the
     * original migration with Laravel-generated index names.
     *
     * @param list<string> $columns
     */
    private function ensureIndex(
        string $tableName,
        array $columns,
        string $indexName,
    ): void {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        $exists = collect(Schema::getIndexes($tableName))
            ->contains(static function (array $index) use ($columns): bool {
                $indexedColumns = array_values(
                    array_map(
                        'strval',
                        is_array($index['columns'] ?? null)
                            ? $index['columns']
                            : [],
                    ),
                );

                return $indexedColumns === array_values($columns);
            });

        if ($exists) {
            return;
        }

        Schema::table(
            $tableName,
            static function (Blueprint $table) use (
                $columns,
                $indexName,
            ): void {
                $table->index($columns, $indexName);
            },
        );
    }
};
