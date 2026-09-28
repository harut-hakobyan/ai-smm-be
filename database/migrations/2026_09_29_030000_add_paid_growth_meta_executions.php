<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('paid_growth_meta_executions')) {
            Schema::create('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid');
                $table->foreignId('tenant_id');
                $table->foreignId('paid_growth_execution_package_id');
                $table->foreignId('created_by_user_id')->nullable();
                $table->string('status', 32)->default('queued');
                $table->string('mode', 32)->default('paused_create');
                $table->string('graph_version', 16);
                $table->string('ad_account_id', 64);
                $table->string('source_asset_id', 64)->nullable();
                $table->string('image_hash', 191)->nullable();
                $table->string('campaign_id', 64)->nullable();
                $table->string('adset_id', 64)->nullable();
                $table->string('creative_id', 64)->nullable();
                $table->string('ad_id', 64)->nullable();
                $table->string('package_snapshot_hash', 64);
                $table->json('preflight')->nullable();
                $table->json('responses')->nullable();
                $table->json('rollback')->nullable();
                $table->json('safety_snapshot');
                $table->text('error')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        $this->ensureUniqueIndex(
            'paid_growth_meta_executions',
            ['uuid'],
            'pg_meta_exec_uuid_unique',
        );

        $this->ensureForeignKey(
            'paid_growth_meta_executions',
            ['tenant_id'],
            'pg_meta_exec_tenant_fk',
            'tenants',
            'cascade',
        );
        $this->ensureForeignKey(
            'paid_growth_meta_executions',
            ['paid_growth_execution_package_id'],
            'pg_meta_exec_package_fk',
            'paid_growth_execution_packages',
            'cascade',
        );
        $this->ensureForeignKey(
            'paid_growth_meta_executions',
            ['created_by_user_id'],
            'pg_meta_exec_created_by_fk',
            'users',
            'set null',
        );

        $this->ensureIndex(
            'paid_growth_meta_executions',
            ['status'],
            'pg_meta_exec_status_idx',
        );
        $this->ensureIndex(
            'paid_growth_meta_executions',
            ['campaign_id'],
            'pg_meta_exec_campaign_idx',
        );
        $this->ensureIndex(
            'paid_growth_meta_executions',
            ['adset_id'],
            'pg_meta_exec_adset_idx',
        );
        $this->ensureIndex(
            'paid_growth_meta_executions',
            ['creative_id'],
            'pg_meta_exec_creative_idx',
        );
        $this->ensureIndex(
            'paid_growth_meta_executions',
            ['ad_id'],
            'pg_meta_exec_ad_idx',
        );
        $this->ensureIndex(
            'paid_growth_meta_executions',
            ['tenant_id', 'paid_growth_execution_package_id', 'created_at'],
            'pg_meta_exec_package_created_idx',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_meta_executions');
    }

    /**
     * @param list<string> $columns
     */
    private function ensureIndex(
        string $tableName,
        array $columns,
        string $indexName,
    ): void {
        if ($this->hasIndex($tableName, $columns)) {
            return;
        }

        Schema::table(
            $tableName,
            static function (Blueprint $table) use ($columns, $indexName): void {
                $table->index($columns, $indexName);
            },
        );
    }

    /**
     * @param list<string> $columns
     */
    private function ensureUniqueIndex(
        string $tableName,
        array $columns,
        string $indexName,
    ): void {
        if ($this->hasIndex($tableName, $columns, unique: true)) {
            return;
        }

        Schema::table(
            $tableName,
            static function (Blueprint $table) use ($columns, $indexName): void {
                $table->unique($columns, $indexName);
            },
        );
    }

    /**
     * @param list<string> $columns
     */
    private function hasIndex(
        string $tableName,
        array $columns,
        ?bool $unique = null,
    ): bool {
        return collect(Schema::getIndexes($tableName))
            ->contains(static function (array $index) use (
                $columns,
                $unique,
            ): bool {
                $indexedColumns = array_values(array_map(
                    'strval',
                    is_array($index['columns'] ?? null)
                        ? $index['columns']
                        : [],
                ));

                if ($indexedColumns !== array_values($columns)) {
                    return false;
                }

                return $unique === null
                    || (bool) ($index['unique'] ?? false) === $unique;
            });
    }

    /**
     * @param list<string> $columns
     */
    private function ensureForeignKey(
        string $tableName,
        array $columns,
        string $constraintName,
        string $referencedTable,
        string $onDelete,
    ): void {
        $exists = collect(Schema::getForeignKeys($tableName))
            ->contains(static function (array $foreign) use ($columns): bool {
                $foreignColumns = array_values(array_map(
                    'strval',
                    is_array($foreign['columns'] ?? null)
                        ? $foreign['columns']
                        : [],
                ));

                return $foreignColumns === array_values($columns);
            });

        if ($exists) {
            return;
        }

        Schema::table(
            $tableName,
            static function (Blueprint $table) use (
                $columns,
                $constraintName,
                $referencedTable,
                $onDelete,
            ): void {
                $foreign = $table->foreign($columns, $constraintName)
                    ->references('id')
                    ->on($referencedTable);

                if ($onDelete === 'cascade') {
                    $foreign->cascadeOnDelete();
                } elseif ($onDelete === 'set null') {
                    $foreign->nullOnDelete();
                }
            },
        );
    }
};
