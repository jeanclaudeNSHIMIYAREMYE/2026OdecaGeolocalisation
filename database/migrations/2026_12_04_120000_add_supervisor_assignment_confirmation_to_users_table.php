<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'superviseur_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('superviseur_id')
                    ->nullable()
                    ->after('is_super_admin');
            });
        }

        if (! $this->hasSelfReference('superviseur_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreign('superviseur_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('users', 'affectation_confirmee_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('affectation_confirmee_at')->nullable();
            });
        }

        if (! Schema::hasColumn('users', 'affectation_confirmee_par')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('affectation_confirmee_par')->nullable();
            });
        }

        if (! $this->hasSelfReference('affectation_confirmee_par')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreign('affectation_confirmee_par')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasIndex('users', ['superviseur_id', 'role'])) {
            Schema::table('users', function (Blueprint $table) {
                $table->index(['superviseur_id', 'role']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('users', ['superviseur_id', 'role'])) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['superviseur_id', 'role']);
            });
        }

        if (Schema::hasForeignKey('users', ['affectation_confirmee_par'])) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('affectation_confirmee_par');
            });
        } elseif (Schema::hasColumn('users', 'affectation_confirmee_par')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('affectation_confirmee_par');
            });
        }

        if (Schema::hasColumn('users', 'affectation_confirmee_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('affectation_confirmee_at');
            });
        }
    }

    private function hasSelfReference(string $column): bool
    {
        return collect(Schema::getForeignKeys('users'))->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === 'users'
                && $foreignKey['foreign_columns'] === ['id'],
        );
    }
};
