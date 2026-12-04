<?php

namespace Tests\Feature\Api\V1;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\DonneeATraiter;
use App\Models\Menage;
use App\Models\Parcelle;
use App\Models\Province;
use App\Models\ReponseQuestionnaire;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonneesAAttribuerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_only_unattributed_records_from_households_assigned_to_the_authenticated_investigator(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-001');
        $parcelle = Parcelle::create(['menage_id' => $menage->id]);
        $reponse = $this->creerReponse($menage);

        Parcelle::create([
            'menage_id' => $menage->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->creerReponse($menage, $enqueteur);

        [, $autreMenage] = $this->creerMenageAffecte('MEN-002');
        Parcelle::create(['menage_id' => $autreMenage->id]);

        Sanctum::actingAs($enqueteur);

        $this->getJson('/api/v1/enqueteur/donnees-a-verifier')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('totaux.menages', 1)
            ->assertJsonPath('totaux.parcelles', 1)
            ->assertJsonPath('totaux.reponses', 1)
            ->assertJsonPath('totaux.enregistrements', 2)
            ->assertJsonPath('data.menages.0.id', $menage->id)
            ->assertJsonPath('data.menages.0.colline.id', $menage->colline_id)
            ->assertJsonPath('data.menages.0.collines_duplication', [])
            ->assertJsonPath('data.menages.0.parcelles.0.id', $parcelle->id)
            ->assertJsonPath('data.menages.0.reponses.0.id', $reponse->id)
            ->assertJsonMissingPath('data.menages.0.collines');
    }

    public function test_it_lists_households_for_an_investigator_assigned_only_to_a_secondary_hill(): void
    {
        [$enqueteurPrincipal, $menage] = $this->creerMenageAffecte('MEN-007');
        $collineSecondaire = $this->creerColline($menage->colline->zone->commune, 'Colline secondaire');
        $enqueteurSecondaire = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurSecondaire->collines()->attach($collineSecondaire->id);

        DB::table('menage_colline')->insert([
            'menage_id' => $menage->id,
            'colline_id' => $collineSecondaire->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $menage->update(['enqueteur_id' => null]);

        $parcelleAccessible = Parcelle::create(['menage_id' => $menage->id]);
        $reponseAccessible = $this->creerReponse($menage);

        $collineHorsPerimetre = $this->creerColline($menage->colline->zone->commune, 'Colline hors perimetre');
        $enqueteurHorsPerimetre = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurHorsPerimetre->collines()->attach($collineHorsPerimetre->id);
        $menageHorsPerimetre = Menage::withoutGlobalScopes()->create([
            'code_menage' => 'MEN-008',
            'colline_id' => $menage->colline_id,
            'enqueteur_id' => null,
        ]);
        DB::table('menage_colline')->insert([
            'menage_id' => $menageHorsPerimetre->id,
            'colline_id' => $collineHorsPerimetre->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $parcelleInaccessible = Parcelle::withoutGlobalScopes()->create([
            'menage_id' => $menageHorsPerimetre->id,
        ]);

        Sanctum::actingAs($enqueteurPrincipal);

        $this->getJson('/api/v1/enqueteur/donnees-a-verifier')
            ->assertOk()
            ->assertJsonPath('data.menages.0.id', $menage->id)
            ->assertJsonPath('data.menages.0.colline.id', $menage->colline_id)
            ->assertJsonPath('data.menages.0.collines_duplication.0.id', $collineSecondaire->id);

        Sanctum::actingAs($enqueteurSecondaire);

        $this->getJson('/api/v1/enqueteur/donnees-a-verifier')
            ->assertOk()
            ->assertJsonPath('totaux.parcelles', 1)
            ->assertJsonPath('totaux.reponses', 1)
            ->assertJsonPath('data.menages.0.id', $menage->id)
            ->assertJsonPath('data.menages.0.colline.id', $menage->colline_id)
            ->assertJsonPath('data.menages.0.colline.nom', $menage->colline->nom)
            ->assertJsonPath('data.menages.0.collines_duplication.0.id', $collineSecondaire->id)
            ->assertJsonPath('data.menages.0.collines_duplication.0.nom', $collineSecondaire->nom)
            ->assertJsonPath('data.menages.0.parcelles.0.id', $parcelleAccessible->id)
            ->assertJsonPath('data.menages.0.reponses.0.id', $reponseAccessible->id)
            ->assertJsonMissing(['id' => $parcelleInaccessible->id]);
    }

    public function test_it_queues_confirmed_records_without_updating_the_source_records(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-003');
        $parcelle = Parcelle::create(['menage_id' => $menage->id]);
        $reponse = $this->creerReponse($menage);
        $deuxiemeReponse = $this->creerReponse($menage);
        $parcelleDejaAttribuee = Parcelle::create([
            'menage_id' => $menage->id,
            'enqueteur_id' => $enqueteur->id,
        ]);

        Sanctum::actingAs($enqueteur);

        $this->postJson('/api/v1/enqueteur/donnees-a-verifier/confirmer', [
            'parcelle_ids' => [$parcelle->id],
            'reponse_ids' => [$reponse->id, $deuxiemeReponse->id],
            'enqueteur_id' => 99999,
        ])
            ->assertOk()
            ->assertJsonPath('enqueteur_id', $enqueteur->id)
            ->assertJsonPath('resultat.parcelles_ajoutees_a_traiter', 1)
            ->assertJsonPath('resultat.reponses_ajoutees_a_traiter', 2);

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponse->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $deuxiemeReponse->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleDejaAttribuee->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseCount('donnees_a_traiter', 3);

        $reponseEnFile = DonneeATraiter::query()
            ->where('type', 'reponse')
            ->where('source_id', $reponse->id)
            ->firstOrFail();

        $this->assertSame((int) $enqueteur->id, (int) $reponseEnFile->enqueteur_id);
        $this->assertSame($reponse->id, $reponseEnFile->payload['id']);
        $this->assertSame('a_traiter', $reponseEnFile->statut);

        $this->postJson('/api/v1/enqueteur/donnees-a-verifier/confirmer', [
            'parcelle_ids' => [$parcelle->id],
            'reponse_ids' => [$reponse->id, $deuxiemeReponse->id],
        ])
            ->assertOk()
            ->assertJsonPath('resultat.parcelles_ajoutees_a_traiter', 0)
            ->assertJsonPath('resultat.reponses_ajoutees_a_traiter', 0)
            ->assertJsonPath('resultat.parcelles_deja_en_attente', 1)
            ->assertJsonPath('resultat.reponses_deja_en_attente', 2);

        $this->assertDatabaseCount('donnees_a_traiter', 3);

        $this->getJson('/api/v1/enqueteur/donnees-a-verifier')
            ->assertOk()
            ->assertJsonPath('totaux.parcelles', 0)
            ->assertJsonPath('totaux.reponses', 0);
    }

    public function test_console_command_assigns_all_pending_source_types_without_overwriting_and_handles_duplicate_queue_rows(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-CMD-001');
        $parcelle = Parcelle::create(['menage_id' => $menage->id]);
        $reponse = $this->creerReponse($menage);

        foreach ([
            ['parcelle', $parcelle->id],
            ['parcelle', $parcelle->id],
            ['reponse', $reponse->id],
        ] as [$type, $sourceId]) {
            DB::table('donnees_a_traiter')->insert([
                'type' => $type,
                'source_id' => $sourceId,
                'menage_id' => $menage->id,
                'enqueteur_id' => $enqueteur->id,
                'payload' => '{}',
                'statut' => 'a_traiter',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->artisan('donnees-a-traiter:attribuer')
            ->expectsConfirmation('Attribuer les enquêteurs indiqués aux sources encore NULL ?', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponse->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseMissing('donnees_a_traiter', [
            'statut' => 'a_traiter',
        ]);
        $this->assertDatabaseCount('donnees_a_traiter', 3);
    }

    public function test_console_command_does_not_overwrite_conflicting_assignments(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-CMD-002');
        $autreEnqueteur = User::factory()->create(['role' => 'enqueteur']);
        $parcelle = Parcelle::create([
            'menage_id' => $menage->id,
            'enqueteur_id' => $autreEnqueteur->id,
        ]);

        DB::table('donnees_a_traiter')->insert([
            'type' => 'parcelle',
            'source_id' => $parcelle->id,
            'menage_id' => $menage->id,
            'enqueteur_id' => $enqueteur->id,
            'payload' => '{}',
            'statut' => 'a_traiter',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('donnees-a-traiter:attribuer')
            ->expectsConfirmation('Attribuer les enquêteurs indiqués aux sources encore NULL ?', 'yes')
            ->assertExitCode(1);

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => $autreEnqueteur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'source_id' => $parcelle->id,
            'statut' => 'a_traiter',
        ]);
    }

    public function test_only_an_admin_can_approve_staged_records_and_update_the_sources(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-009');
        $parcelle = Parcelle::create(['menage_id' => $menage->id]);
        $reponse = $this->creerReponse($menage);

        Sanctum::actingAs($enqueteur);

        $this->postJson('/api/v1/enqueteur/donnees-a-verifier/confirmer', [
            'parcelle_ids' => [$parcelle->id],
            'reponse_ids' => [$reponse->id],
        ])->assertOk();

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponse->id,
            'enqueteur_id' => null,
        ]);

        $donneeIds = DonneeATraiter::query()->orderBy('id')->pluck('id')->all();

        Sanctum::actingAs($enqueteur);

        $this->getJson('/api/v1/admin/donnees-a-traiter')
            ->assertForbidden();

        $admin = User::factory()->create([
            'role' => 'admin',
            'actif' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/donnees-a-traiter')
            ->assertOk()
            ->assertJsonPath('totaux.total', 2);

        $autreEnqueteur = User::factory()->create(['role' => 'enqueteur']);

        $this->postJson('/api/v1/admin/donnees-a-traiter/confirmer', [
            'donnee_ids' => $donneeIds,
            'enqueteur_id' => $autreEnqueteur->id,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponse->id,
            'enqueteur_id' => null,
        ]);

        $this->postJson('/api/v1/admin/donnees-a-traiter/confirmer', [
            'donnee_ids' => $donneeIds,
            'enqueteur_id' => $enqueteur->id,
        ])
            ->assertOk()
            ->assertJsonPath('resultat.nombre_traite', 2)
            ->assertJsonPath('resultat.enqueteur_id', $enqueteur->id);

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponse->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $donneeIds[0],
            'statut' => 'traite',
        ]);

        $this->getJson('/api/v1/admin/donnees-a-traiter?statut=tous')
            ->assertOk()
            ->assertJsonPath('data.0.statut', 'traite')
            ->assertJsonPath('data.0.valide_par.id', $admin->id)
            ->assertJsonStructure(['data' => [['statut', 'traite_at']]]);
    }

    public function test_it_rejects_out_of_assignment_records_without_partially_updating_the_batch(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-004');
        $parcelleDuMenage = Parcelle::create(['menage_id' => $menage->id]);

        [, $autreMenage] = $this->creerMenageAffecte('MEN-005');
        $parcelleAutreMenage = Parcelle::create(['menage_id' => $autreMenage->id]);

        Sanctum::actingAs($enqueteur);

        $this->postJson('/api/v1/enqueteur/donnees-a-verifier/confirmer', [
            'parcelle_ids' => [$parcelleDuMenage->id, $parcelleAutreMenage->id],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleDuMenage->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleAutreMenage->id,
            'enqueteur_id' => null,
        ]);
    }

    public function test_it_does_not_overwrite_records_already_attributed_to_another_investigator(): void
    {
        [$enqueteur, $menage] = $this->creerMenageAffecte('MEN-006');
        $parcelleEncoreSansEnqueteur = Parcelle::create([
            'menage_id' => $menage->id,
        ]);
        $autreEnqueteur = User::factory()->create(['role' => 'enqueteur']);
        $parcelleDejaAttribuee = Parcelle::create([
            'menage_id' => $menage->id,
            'enqueteur_id' => $autreEnqueteur->id,
        ]);

        Sanctum::actingAs($enqueteur);

        $this->postJson('/api/v1/enqueteur/donnees-a-verifier/confirmer', [
            'parcelle_ids' => [
                $parcelleEncoreSansEnqueteur->id,
                $parcelleDejaAttribuee->id,
            ],
        ])->assertConflict();

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleEncoreSansEnqueteur->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelleDejaAttribuee->id,
            'enqueteur_id' => $autreEnqueteur->id,
        ]);
    }

    private function creerMenageAffecte(string $code): array
    {
        static $compteur = 0;
        $compteur++;

        $province = Province::create([
            'code' => "P{$compteur}",
            'nom' => "Province {$compteur}",
        ]);
        $commune = Commune::create([
            'province_id' => $province->id,
            'nom' => "Commune {$compteur}",
        ]);
        $zone = Zone::create([
            'commune_id' => $commune->id,
            'nom' => "Zone {$compteur}",
        ]);
        $colline = Colline::create([
            'zone_id' => $zone->id,
            'nom' => "Colline {$compteur}",
        ]);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteur->collines()->attach($colline->id);

        $menage = Menage::withoutGlobalScopes()->create([
            'code_menage' => $code,
            'nom_chef_menage' => 'Nom',
            'prenom_chef_menage' => 'Prenom',
            'colline_id' => $colline->id,
            'enqueteur_id' => $enqueteur->id,
        ]);

        return [$enqueteur, $menage];
    }

    private function creerReponse(Menage $menage, ?User $enqueteur = null): ReponseQuestionnaire
    {
        $sequence = DB::table('questions')->count() + 1;
        $versionId = DB::table('questionnaire_versions')->insertGetId([
            'nom' => "Version test {$sequence}",
            'actif' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $questionId = DB::table('questions')->insertGetId([
            'questionnaire_version_id' => $versionId,
            'code' => "question-test-{$sequence}",
            'libelle' => 'Question test',
            'type' => 'texte',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ReponseQuestionnaire::create([
            'menage_id' => $menage->id,
            'enqueteur_id' => $enqueteur?->id,
            'question_id' => $questionId,
            'valeur' => 'Réponse test',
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
