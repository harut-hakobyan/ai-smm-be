<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('paid_growth_meta_executions', 'remote_status')) {
            Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->json('remote_status')->nullable()->after('responses');
            });
        }

        if (! Schema::hasColumn('paid_growth_meta_executions', 'last_remote_synced_at')) {
            Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->timestamp('last_remote_synced_at')->nullable()
                    ->after('remote_status');
            });
        }

        if (! Schema::hasColumn('paid_growth_meta_executions', 'safety_violation_at')) {
            Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->timestamp('safety_violation_at')->nullable()
                    ->after('last_remote_synced_at');
            });
        }

        if (! Schema::hasColumn(
            'paid_growth_meta_executions',
            'remote_delete_requested_by_user_id',
        )) {
            Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->foreignId('remote_delete_requested_by_user_id')
                    ->nullable()
                    ->after('safety_violation_at');
            });
        }

        $this->ensureRemoteDeleteUserForeignKey();

        if (! Schema::hasColumn('paid_growth_meta_executions', 'remote_deleted_at')) {
            Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->timestamp('remote_deleted_at')->nullable()
                    ->after('remote_delete_requested_by_user_id');
            });
        }

        if (! Schema::hasColumn('paid_growth_meta_executions', 'remote_delete_audit')) {
            Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
                $table->json('remote_delete_audit')->nullable()
                    ->after('remote_deleted_at');
            });
        }
    }

    public function down(): void
    {
        $foreign = collect(
            Schema::getForeignKeys('paid_growth_meta_executions'),
        )->first(static function (array $foreign): bool {
            $columns = array_values(array_map(
                'strval',
                is_array($foreign['columns'] ?? null)
                    ? $foreign['columns']
                    : [],
            ));

            return $columns === ['remote_delete_requested_by_user_id'];
        });

        if (is_array($foreign) && filled($foreign['name'] ?? null)) {
            Schema::table(
                'paid_growth_meta_executions',
                static function (Blueprint $table) use ($foreign): void {
                    $table->dropForeign((string) $foreign['name']);
                },
            );
        }

        Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
            $table->dropColumn([
                'remote_status',
                'last_remote_synced_at',
                'safety_violation_at',
                'remote_delete_requested_by_user_id',
                'remote_deleted_at',
                'remote_delete_audit',
            ]);
        });
    }

    private function ensureRemoteDeleteUserForeignKey(): void
    {
        $exists = collect(
            Schema::getForeignKeys('paid_growth_meta_executions'),
        )->contains(static function (array $foreign): bool {
            $columns = array_values(array_map(
                'strval',
                is_array($foreign['columns'] ?? null)
                    ? $foreign['columns']
                    : [],
            ));

            return $columns === ['remote_delete_requested_by_user_id'];
        });

        if ($exists) {
            return;
        }

        Schema::table(
            'paid_growth_meta_executions',
            static function (Blueprint $table): void {
                $table->foreign(
                    'remote_delete_requested_by_user_id',
                    'pg_meta_exec_remote_delete_user_fk',
                )
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            },
        );
    }
};
