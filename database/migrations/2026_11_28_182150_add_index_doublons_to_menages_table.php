<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
   public function up(): void
{
    Schema::table('menages', function (Blueprint $table) {
        $table->index(['nom_chef_menage', 'prenom_chef_menage', 'date_naissance'], 'menages_doublons_index');
        $table->index(['colline_id', 'enqueteur_id'], 'menages_colline_enqueteur_index');
    });
}

public function down(): void
{
    Schema::table('menages', function (Blueprint $table) {
        $table->dropIndex('menages_doublons_index');
        $table->dropIndex('menages_colline_enqueteur_index');
    });
}
};
