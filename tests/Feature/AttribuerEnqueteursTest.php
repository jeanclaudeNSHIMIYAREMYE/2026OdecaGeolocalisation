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

class AttribuerEnqueteursTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_updates_only_households_with_one_matching_hill_and_one_assigned_investigator(): void
    {
        $province = Province::create(['code' => 'PA', 'nom' => 'Province A']);
        $commune = Commune::create(['province_id' => $province->id, 'nom' => 'Commune A']);
        $collineUnique = $this->creerColline($commune, 'Colline unique');
        $collineDuMenage = $this->creerColline($commune, 'Colline du menage');
        $collineSupplementaire = $this->creerColline($commune, 'Colline supplementaire');
        $collineDeuxEnqueteurs = $this->creerColline($commune, 'Colline deux enqueteurs');

        $enqueteurUnique = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurDuMenage = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurSupplementaire = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurColline = User::factory()->create(['role' => 'enqueteur']);
        $autreEnqueteurColline = User::factory()->create(['role' => 'enqueteur']);
        $superviseur = User::factory()->create(['role' => 'superviseur_communal']);

        $enqueteurUnique->collines()->attach($collineUnique->id);
        $superviseur->collines()->attach($collineUnique->id);
        $enqueteurDuMenage->collines()->attach($collineDuMenage->id);
        $enqueteurColline->collines()->attach($collineDeuxEnqueteurs->id);
        $autreEnqueteurColline->collines()->attach($collineDeuxEnqueteurs->id);

        $menageEligible = $this->creerMenage('MEN-001', $collineUnique, $enqueteurUnique);
        $menageMultiColline = $this->creerMenage('MEN-002', $collineDuMenage, $enqueteurDuMenage);
        $menageDeuxEnqueteurs = $this->creerMenage('MEN-003', $collineDeuxEnqueteurs, $enqueteurColline);

        DB::table('menage_colline')->insert([
            [
                'menage_id' => $menageMultiColline->id,
                'colline_id' => $collineSupplementaire->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'menage_id' => $menageDeuxEnqueteurs->id,
                'colline_id' => $collineDeuxEnqueteurs->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        foreach ([$menageEligible, $menageMultiColline, $menageDeuxEnqueteurs] as $menage) {
            DB::table('parcelles')->insert(['menage_id' => $menage->id]);
        }

        $this->artisan('enqueteurs:attribuer')
            ->expectsConfirmation('Lancer la mise à jour ? (pensez à sauvegarder la base)', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseHas('parcelles', [
            'menage_id' => $menageEligible->id,
            'enqueteur_id' => $enqueteurUnique->id,
        ]);
        $this->assertDatabaseHas('parcelles', [
            'menage_id' => $menageMultiColline->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('parcelles', [
            'menage_id' => $menageDeuxEnqueteurs->id,
            'enqueteur_id' => null,
        ]);
    }

    private function creerMenage(string $code, Colline $colline, User $enqueteur): Menage
    {
        return Menage::withoutGlobalScopes()->create([
            'code_menage' => $code,
            'nom_chef_menage' => "Nom {$code}",
            'prenom_chef_menage' => "Prenom {$code}",
            'date_naissance' => '1980-01-01',
            'colline_id' => $colline->id,
            'enqueteur_id' => $enqueteur->id,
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
