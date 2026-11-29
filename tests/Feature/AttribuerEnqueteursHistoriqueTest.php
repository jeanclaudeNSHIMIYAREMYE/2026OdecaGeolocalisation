<?php

namespace Tests\Feature;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Menage;
use App\Models\Province;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttribuerEnqueteursHistoriqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_assigns_only_records_created_before_the_first_secondary_hill_link(): void
    {
        $province = Province::create(['code' => 'PH', 'nom' => 'Province Historique']);
        $commune = Commune::create(['province_id' => $province->id, 'nom' => 'Commune Historique']);
        $collinePrincipale = $this->creerColline($commune, 'Colline principale');
        $collineSupplementaire = $this->creerColline($commune, 'Colline supplementaire');

        $enqueteur = User::factory()->create(['role' => 'enqueteur']);
        $menage = Menage::withoutGlobalScopes()->create([
            'code_menage' => 'HIST-001',
            'colline_id' => $collinePrincipale->id,
            'enqueteur_id' => $enqueteur->id,
        ]);

        DB::table('menage_colline')->insert([
            'menage_id' => $menage->id,
            'colline_id' => $collineSupplementaire->id,
            'created_at' => '2026-04-10 12:00:00',
            'updated_at' => '2026-04-10 12:00:00',
        ]);

        $questionnaireVersionId = DB::table('questionnaire_versions')->insertGetId([
            'nom' => 'Version historique',
            'actif' => false,
        ]);
        $questionId = DB::table('questions')->insertGetId([
            'questionnaire_version_id' => $questionnaireVersionId,
            'code' => 'historique_test',
            'libelle' => 'Question test',
            'type' => 'texte',
        ]);

        $parcelleAvant = DB::table('parcelles')->insertGetId([
            'menage_id' => $menage->id,
            'created_at' => '2026-04-09 12:00:00',
            'updated_at' => '2026-04-09 12:00:00',
        ]);
        $parcelleApres = DB::table('parcelles')->insertGetId([
            'menage_id' => $menage->id,
            'created_at' => '2026-04-11 12:00:00',
            'updated_at' => '2026-04-11 12:00:00',
        ]);

        $reponseAvant = DB::table('reponses_questionnaire')->insertGetId([
            'menage_id' => $menage->id,
            'question_id' => $questionId,
            'valeur' => null,
            'created_at' => '2026-04-09 12:00:00',
            'updated_at' => '2026-04-09 12:00:00',
        ]);
        $reponseApres = DB::table('reponses_questionnaire')->insertGetId([
            'menage_id' => $menage->id,
            'question_id' => $questionId,
            'valeur' => null,
            'created_at' => '2026-04-11 12:00:00',
            'updated_at' => '2026-04-11 12:00:00',
        ]);

        $this->artisan('enqueteurs:attribuer-historique')
            ->expectsConfirmation('Attribuer l’enquêteur du ménage aux enregistrements affichés ?', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleAvant,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleApres,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponseAvant,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponseApres,
            'enqueteur_id' => null,
        ]);
    }

    private function creerColline(Commune $commune, string $nom): Colline
    {
        $zone = Zone::create([
            'commune_id' => $commune->id,
            'nom' => "Zone {$nom}",
        ]);

        return Colline::create([
            'zone_id' => $zone->id,
            'nom' => $nom,
        ]);
    }
}
