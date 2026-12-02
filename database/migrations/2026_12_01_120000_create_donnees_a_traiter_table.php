
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donnees_a_traiter', function (Blueprint $table) {
            $table->id();

            $table->string('type', 30);
            $table->unsignedBigInteger('source_id');

            $table->foreignId('menage_id')
                ->nullable()
                ->constrained('menages')
                ->nullOnDelete();

            $table->foreignId('enqueteur_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->json('payload');

            $table->string('statut', 30)->default('a_traiter');

            $table->timestamp('traite_at')->nullable();

            $table->timestamps();

            // Index pour accélérer les recherches
            $table->index(['type', 'source_id'], 'donnees_type_source_index');

            $table->index(['statut', 'created_at'], 'donnees_statut_created_index');

            $table->index('menage_id');
            $table->index('enqueteur_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donnees_a_traiter');
    }
};
