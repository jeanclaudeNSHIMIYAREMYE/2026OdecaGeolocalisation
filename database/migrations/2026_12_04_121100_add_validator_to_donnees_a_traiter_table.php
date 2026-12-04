<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('donnees_a_traiter', 'traite_par_id')) {
            return;
        }

        Schema::table('donnees_a_traiter', function (Blueprint $table): void {
            $table->foreignId('traite_par_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('donnees_a_traiter', 'traite_par_id')) {
            return;
        }

        Schema::table('donnees_a_traiter', function (Blueprint $table): void {
            $table->dropForeign(['traite_par_id']);
            $table->dropColumn('traite_par_id');
        });
    }
};
