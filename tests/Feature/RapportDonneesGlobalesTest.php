<?php

namespace Tests\Feature;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Menage;
use App\Models\Province;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class RapportDonneesGlobalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_summary_uses_the_unique_hill_investigator_for_unassigned_households(): void
    {
        $superviseur = User::factory()->create(['role' => 'superviseur_communal']);
        $enqueteur = User::factory()->create([
            'name' => 'Enqueteur Affecte',
            'role' => 'enqueteur',
        ]);
        $province = Province::create(['code' => 'PA', 'nom' => 'Province A']);
        $commune = Commune::create(['province_id' => $province->id, 'nom' => 'Commune A']);
        $zone = Zone::create(['commune_id' => $commune->id, 'nom' => 'Zone A']);
        $colline = Colline::create(['zone_id' => $zone->id, 'nom' => 'Colline A']);
        $enqueteur->collines()->attach($colline->id);
        $superviseur->collines()->attach($colline->id);

        Menage::withoutGlobalScopes()->create([
            'code_menage' => 'MEN-001',
            'nom_chef_menage' => 'Nom',
            'prenom_chef_menage' => 'Prenom',
            'colline_id' => $colline->id,
            'source' => 'pre_enregistre',
            'enqueteur_id' => null,
        ]);

        $response = $this->actingAs($superviseur)->get(route('rapports.xlsx'));
        $response->assertOk();

        $fichier = tempnam(sys_get_temp_dir(), 'donnees-globales-');
        if ($fichier === false) {
            $this->fail('Impossible de créer le fichier temporaire de test.');
        }

        try {
            file_put_contents($fichier, $response->streamedContent());
            $classeur = IOFactory::load($fichier);
            $feuille = $classeur->getSheetByName('Synthèse par enquêteur');

            $this->assertNotNull($feuille);
            $this->assertSame('Enqueteur Affecte', $feuille->getCell('E2')->getValue());
            $this->assertSame(1, (int) $feuille->getCell('F2')->getValue());
            $this->assertSame(1, (int) $feuille->getCell('H2')->getValue());
            $this->assertNotSame('Non affecté', $feuille->getCell('E2')->getValue());
        } finally {
            unlink($fichier);
        }
    }
}
