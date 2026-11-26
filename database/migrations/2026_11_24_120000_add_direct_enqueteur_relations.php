<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcelles', function (Blueprint $table) {
            $table->foreignId('enqueteur_id')
                ->nullable()
                ->after('menage_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        Schema::table('reponses_questionnaire', function (Blueprint $table) {
            $table->foreignId('enqueteur_id')
                ->nullable()
                ->after('menage_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reponses_questionnaire', function (Blueprint $table) {
            $table->dropForeign(['enqueteur_id']);
            $table->dropColumn('enqueteur_id');
        });

        Schema::table('parcelles', function (Blueprint $table) {
            $table->dropForeign(['enqueteur_id']);
            $table->dropColumn('enqueteur_id');
        });
    }
};