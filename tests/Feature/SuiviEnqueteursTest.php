<?php

namespace Tests\Feature;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Menage;
use App\Models\Parcelle;
use App\Models\Province;
use App\Models\ReponseQuestionnaire;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SuiviEnqueteursTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_lists_unique_households_and_confirms_parcels_and_responses(): void
    {
        [$superviseur, $enqueteur, $menage, $parcelle] = $this->creerDossierTerrain();
        $collineSecondaire = Colline::create([
            'zone_id' => $menage->colline->zone_id,
            'nom' => fake()->unique()->city(),
        ]);
        $menage->collines()->attach($collineSecondaire->id);

        $enqueteurSecondaire = User::factory()->create([
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteurSecondaire->collines()->attach($collineSecondaire->id);

        $collineHorsMenage = Colline::create([
            'zone_id' => $menage->colline->zone_id,
            'nom' => fake()->unique()->city(),
        ]);
        $enqueteurHorsMenage = User::factory()->create([
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteurHorsMenage->collines()->attach($collineHorsMenage->id);

        $reponse = $this->creerReponse($menage);
        $deuxiemeReponse = $this->creerReponse($menage);
        $parcelleFileId = $this->creerDonnee(
            'parcelle',
            $parcelle->id,
            $enqueteur->id,
            'a_traiter',
            $menage->id,
        );
        $reponseFileId = $this->creerDonnee(
            'reponse',
            $reponse->id,
            $enqueteur->id,
            'a_traiter',
            $menage->id,
        );
        $parcelleFileDupliqueeId = $this->creerDonnee(
            'parcelle',
            $parcelle->id,
            $enqueteur->id,
            'a_traiter',
            $menage->id,
        );

        $this->actingAs($superviseur)
            ->get(route('suivi-enqueteurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuiviEnqueteurs/Menages')
                ->where('menages.total', 1)
                ->where('menages.data.0.id', $menage->id)
                ->where('menages.data.0.parcelles_sans_enqueteur', 1)
                ->where('menages.data.0.reponses_sans_enqueteur', 2));

        $this->get(route('suivi-enqueteurs.menages.legacy'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuiviEnqueteurs/Menages')
                ->where('menages.total', 1));

        $this->get(route('suivi-enqueteurs.menages.show', $menage))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuiviEnqueteurs/Menage')
                ->where('menage.id', $menage->id)
                ->where('menage.parcelles.0.id', $parcelle->id)
                ->where('menage.reponses.0.id', $reponse->id)
                ->where('menage.reponses.1.id', $deuxiemeReponse->id)
                ->where('enqueteursCibles', fn ($enqueteurs) => collect($enqueteurs)
                    ->pluck('id')
                    ->contains($enqueteur->id)
                    && collect($enqueteurs)->pluck('id')->contains($enqueteurSecondaire->id)
                    && ! collect($enqueteurs)->pluck('id')->contains($enqueteurHorsMenage->id)));

        $this->post(
            route('suivi-enqueteurs.menages.confirmer', [$menage, 'parcelle', $parcelle->id]),
            ['enqueteur_id' => $enqueteurHorsMenage->id],
        )->assertSessionHasErrors('enqueteur_id');

        $this->post(
            route('suivi-enqueteurs.menages.confirmer', [$menage, 'parcelle', $parcelle->id]),
            ['enqueteur_id' => $enqueteurSecondaire->id],
        )->assertRedirect(route('suivi-enqueteurs.menages.show', $menage));

        $this->post(
            route('suivi-enqueteurs.menages.reponses.confirmer', $menage),
            ['enqueteur_id' => $enqueteur->id],
        )->assertRedirect(route('suivi-enqueteurs.menages.show', $menage));

        $this->assertDatabaseHas('parcelles', [
            'id' => $parcelle->id,
            'enqueteur_id' => $enqueteurSecondaire->id,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $reponse->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('reponses_questionnaire', [
            'id' => $deuxiemeReponse->id,
            'enqueteur_id' => $enqueteur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $parcelleFileId,
            'type' => 'parcelle',
            'source_id' => $parcelle->id,
            'enqueteur_id' => $enqueteurSecondaire->id,
            'statut' => 'traite',
            'traite_par_id' => $superviseur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $parcelleFileDupliqueeId,
            'type' => 'parcelle',
            'source_id' => $parcelle->id,
            'enqueteur_id' => $enqueteurSecondaire->id,
            'statut' => 'traite',
            'traite_par_id' => $superviseur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'id' => $reponseFileId,
            'type' => 'reponse',
            'source_id' => $reponse->id,
            'enqueteur_id' => $enqueteur->id,
            'statut' => 'traite',
            'traite_par_id' => $superviseur->id,
        ]);
        $this->assertDatabaseHas('donnees_a_traiter', [
            'type' => 'reponse',
            'source_id' => $deuxiemeReponse->id,
            'enqueteur_id' => $enqueteur->id,
            'statut' => 'traite',
            'traite_par_id' => $superviseur->id,
        ]);
        $this->assertDatabaseCount('donnees_a_traiter', 4);

        $this->get(route('suivi-enqueteurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('menages.total', 0));
    }

    public function test_only_administrators_and_supervisors_can_open_household_follow_up(): void
    {
        $enqueteur = User::factory()->create(['role' => 'enqueteur']);

        $this->actingAs($enqueteur)
            ->get(route('suivi-enqueteurs.index'))
            ->assertForbidden();
    }

    private function creerDonnee(
        string $type,
        int $sourceId,
        int $enqueteurId,
        string $statut,
        ?int $menageId = null,
    ): int {
        return (int) DB::table('donnees_a_traiter')->insertGetId([
            'type' => $type,
            'source_id' => $sourceId,
            'menage_id' => $menageId,
            'enqueteur_id' => $enqueteurId,
            'payload' => '{}',
            'statut' => $statut,
            'traite_at' => $statut === 'traite' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function creerReponse(Menage $menage): ReponseQuestionnaire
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
            'question_id' => $questionId,
            'valeur' => 'Réponse test',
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
