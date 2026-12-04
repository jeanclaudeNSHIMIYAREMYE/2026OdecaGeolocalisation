<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Colline;
use App\Models\Commune;
use App\Models\Menage;
use App\Models\Parcelle;
use App\Models\Province;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SuiviEnqueteursTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisor_sees_only_assigned_investigators_and_queue_counts(): void
    {
        $superviseur = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $autreSuperviseur = User::factory()->create([
            'role' => 'superviseur_national',
            'actif' => true,
        ]);
        $enqueteur = User::factory()->create([
            'name' => 'A Enquêteur actif',
            'role' => 'enqueteur',
            'superviseur_id' => $superviseur->id,
            'actif' => true,
        ]);
        $enqueteurSansDonnees = User::factory()->create([
            'name' => 'B Enquêteur sans donnée',
            'role' => 'enqueteur',
            'superviseur_id' => $superviseur->id,
            'actif' => true,
        ]);
        User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $autreSuperviseur->id,
            'actif' => true,
        ]);

        $this->creerDonnee('parcelle', 501, $enqueteur->id, 'a_traiter');
        $this->creerDonnee('parcelle', 501, $enqueteur->id, 'a_traiter');
        $this->creerDonnee('reponse', 601, $enqueteur->id, 'a_traiter');
        $this->creerDonnee('reponse', 602, $enqueteur->id, 'traite');

        $this->actingAs($superviseur)
            ->get(route('suivi-enqueteurs.index', ['superviseur_id' => $autreSuperviseur->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuiviEnqueteurs/Index')
                ->where('enqueteurs.total', 2)
                ->where('enqueteurs.data.0.id', $enqueteur->id)
                ->where('enqueteurs.data.0.donnees.parcelle.a_traiter', 1)
                ->where('enqueteurs.data.0.donnees.reponse.a_traiter', 1)
                ->where('enqueteurs.data.0.donnees.reponse.traite', 1)
                ->where('enqueteurs.data.1.id', $enqueteurSansDonnees->id)
                ->where('enqueteurs.data.1.donnees.parcelle.a_traiter', 0)
                ->where('totaux.enqueteurs', 2)
                ->where('totaux.parcelles_a_traiter', 1)
                ->where('totaux.parcelles_traitees', 0)
                ->where('totaux.reponses_a_traiter', 1)
                ->where('totaux.reponses_traitees', 1));
    }

    public function test_admin_can_filter_follow_up_by_supervisor(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'actif' => true,
        ]);
        $superviseur = User::factory()->create([
            'role' => 'superviseur_provincial',
            'actif' => true,
        ]);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $superviseur->id,
            'actif' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('suivi-enqueteurs.index', ['superviseur_id' => $superviseur->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('peutChoisirSuperviseur', true)
                ->where('enqueteurs.total', 1)
                ->where('enqueteurs.data.0.id', $enqueteur->id)
                ->where('enqueteurs.data.0.superviseur.id', $superviseur->id));
    }

    public function test_assigned_supervisor_can_open_details_and_confirm_pending_data(): void
    {
        [$superviseur, $enqueteur, $menage, $parcelle] = $this->creerDossierTerrain();
        $donneeId = $this->creerDonnee(
            'parcelle',
            $parcelle->id,
            $enqueteur->id,
            'a_traiter',
            $menage->id,
        );

        $this->actingAs($superviseur)
            ->get(route('suivi-enqueteurs.show', $enqueteur))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuiviEnqueteurs/Details')
                ->where('donnees.total', 1)
                ->where('donnees.data.0.id', $donneeId)
                ->where('donnees.data.0.statut', 'a_traiter')
                ->where('donnees.data.0.menage.id', $menage->id)
                ->where('donnees.data.0.menage.peut_modifier', true));

        $this->post(route('suivi-enqueteurs.donnees.confirmer', [$enqueteur, $donneeId]))
            ->assertRedirect(route('suivi-enqueteurs.show', $enqueteur));

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $donneeId,
            'statut' => 'traite',
            'traite_par_id' => $superviseur->id,
        ]);
    }

    public function test_supervisor_can_reopen_a_confirmation_and_reassign_it_within_their_team(): void
    {
        [$superviseur, $enqueteur, $menage, $parcelle] = $this->creerDossierTerrain();
        $nouvelEnqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $superviseur->id,
            'actif' => true,
        ]);
        $nouvelEnqueteur->collines()->attach($menage->colline_id);
        $parcelle->update(['enqueteur_id' => $enqueteur->id]);
        $donneeId = $this->creerDonnee(
            'parcelle',
            $parcelle->id,
            $enqueteur->id,
            'traite',
            $menage->id,
            $superviseur->id,
        );

        $this->actingAs($superviseur)
            ->post(route('suivi-enqueteurs.donnees.reouvrir', [$enqueteur, $donneeId]), [
                'enqueteur_id' => $nouvelEnqueteur->id,
            ])
            ->assertRedirect(route('suivi-enqueteurs.show', $nouvelEnqueteur));

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $donneeId,
            'enqueteur_id' => $nouvelEnqueteur->id,
            'statut' => 'a_traiter',
            'traite_par_id' => $superviseur->id,
        ]);
        $this->assertNotNull(
            DB::table('donnees_a_traiter')->where('id', $donneeId)->value('traite_at')
        );
    }

    public function test_supervisor_can_correct_the_recipient_of_a_pending_record(): void
    {
        [$superviseur, $enqueteur, $menage, $parcelle] = $this->creerDossierTerrain();
        $nouvelEnqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $superviseur->id,
            'actif' => true,
        ]);
        $nouvelEnqueteur->collines()->attach($menage->colline_id);
        $donneeId = $this->creerDonnee(
            'parcelle',
            $parcelle->id,
            $enqueteur->id,
            'a_traiter',
            $menage->id,
        );

        $this->actingAs($superviseur)
            ->post(route('suivi-enqueteurs.donnees.reouvrir', [$enqueteur, $donneeId]), [
                'enqueteur_id' => $nouvelEnqueteur->id,
            ])
            ->assertRedirect(route('suivi-enqueteurs.show', $nouvelEnqueteur));

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $donneeId,
            'enqueteur_id' => $nouvelEnqueteur->id,
            'statut' => 'a_traiter',
        ]);
    }

    public function test_supervisor_cannot_open_an_investigator_assigned_to_another_supervisor(): void
    {
        $superviseur = User::factory()->create([
            'role' => 'superviseur_national',
            'actif' => true,
        ]);
        $autreSuperviseur = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $autreSuperviseur->id,
        ]);

        $this->actingAs($superviseur)
            ->get(route('suivi-enqueteurs.show', $enqueteur))
            ->assertRedirect();
    }

    private function creerDonnee(
        string $type,
        int $sourceId,
        int $enqueteurId,
        string $statut,
        ?int $menageId = null,
        ?int $valideParId = null,
    ): int {
        return (int) DB::table('donnees_a_traiter')->insertGetId([
            'type' => $type,
            'source_id' => $sourceId,
            'menage_id' => $menageId,
            'enqueteur_id' => $enqueteurId,
            'payload' => '{}',
            'statut' => $statut,
            'traite_at' => $statut === 'traite' ? now() : null,
            'traite_par_id' => $valideParId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function creerDossierTerrain(): array
    {
        $province = Province::create([
            'code' => fake()->unique()->lexify('???'),
            'nom' => fake()->unique()->city(),
        ]);
        $commune = Commune::create([
            'province_id' => $province->id,
            'nom' => fake()->unique()->city(),
        ]);
        $zone = Zone::create([
            'commune_id' => $commune->id,
            'nom' => fake()->unique()->city(),
        ]);
        $colline = Colline::create([
            'zone_id' => $zone->id,
            'nom' => fake()->unique()->city(),
        ]);
        $superviseur = User::factory()->create([
            'role' => 'superviseur_national',
            'actif' => true,
        ]);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $superviseur->id,
            'actif' => true,
        ]);
        $enqueteur->collines()->attach($colline->id);
        $menage = Menage::withoutGlobalScopes()->create([
            'code_menage' => fake()->unique()->numerify('MEN-#####'),
            'nom_chef_menage' => fake()->lastName(),
            'prenom_chef_menage' => fake()->firstName(),
            'colline_id' => $colline->id,
            'source' => 'terrain',
        ]);
        $parcelle = Parcelle::withoutGlobalScopes()->create([
            'menage_id' => $menage->id,
        ]);

        return [$superviseur, $enqueteur, $menage, $parcelle];
    }
}
