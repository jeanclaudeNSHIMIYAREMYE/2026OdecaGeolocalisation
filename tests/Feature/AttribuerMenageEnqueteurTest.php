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

class AttribuerMenageEnqueteurTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_assigns_the_unique_hill_investigator_only_to_eligible_households(): void
    {
        $province = Province::create(['code' => 'PA', 'nom' => 'Province A']);
        $commune = Commune::create(['province_id' => $province->id, 'nom' => 'Commune A']);
        $collineEligible = $this->creerColline($commune, 'Colline eligible');
        $collineDuMenageDuplique = $this->creerColline($commune, 'Colline menage duplique');
        $collineDupliquee = $this->creerColline($commune, 'Colline supplementaire');
        $collinePlusieursEnqueteurs = $this->creerColline($commune, 'Colline plusieurs enqueteurs');

        $enqueteurEligible = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurMenageDuplique = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurA = User::factory()->create(['role' => 'enqueteur']);
        $enqueteurB = User::factory()->create(['role' => 'enqueteur']);

        $enqueteurEligible->collines()->attach($collineEligible->id);
        $enqueteurMenageDuplique->collines()->attach($collineDuMenageDuplique->id);
        $enqueteurA->collines()->attach($collinePlusieursEnqueteurs->id);
        $enqueteurB->collines()->attach($collinePlusieursEnqueteurs->id);

        $menageEligible = $this->creerMenage('MEN-001', $collineEligible);
        $menageDuplique = $this->creerMenage('MEN-002', $collineDuMenageDuplique);
        $menagePlusieursEnqueteurs = $this->creerMenage('MEN-003', $collinePlusieursEnqueteurs);

        DB::table('menage_colline')->insert([
            'menage_id' => $menageDuplique->id,
            'colline_id' => $collineDupliquee->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('menages:attribuer-enqueteur')
            ->expectsConfirmation('Attribuer l’enquêteur à ces ménages ?', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseHas('menages', [
            'id' => $menageEligible->id,
            'enqueteur_id' => $enqueteurEligible->id,
        ]);
        $this->assertDatabaseHas('menages', [
            'id' => $menageDuplique->id,
            'enqueteur_id' => null,
        ]);
        $this->assertDatabaseHas('menages', [
            'id' => $menagePlusieursEnqueteurs->id,
            'enqueteur_id' => null,
        ]);
    }

    private function creerMenage(string $code, Colline $colline): Menage
    {
        return Menage::withoutGlobalScopes()->create([
            'code_menage' => $code,
            'nom_chef_menage' => "Nom {$code}",
            'prenom_chef_menage' => "Prenom {$code}",
            'date_naissance' => '1980-01-01',
            'colline_id' => $colline->id,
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
