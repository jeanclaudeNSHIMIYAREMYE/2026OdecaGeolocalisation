<?php

namespace Tests\Feature;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Menage;
use App\Models\Province;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupprimerSecteursCiblesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_only_previews_the_requested_territories_by_default(): void
    {
        [$butanyerera, $muyinga, $butihinda, $autre] = $this->creerTerritoires();

        $this->artisan('geo:supprimer-secteurs-cibles')
            ->expectsOutputToContain('Simulation uniquement')
            ->assertExitCode(0);

        $this->assertDatabaseHas('provinces', ['id' => $butanyerera->id]);
        $this->assertDatabaseHas('communes', ['id' => $muyinga->id]);
        $this->assertDatabaseHas('communes', ['id' => $butihinda->id]);
        $this->assertDatabaseHas('communes', ['id' => $autre->id]);
    }

    public function test_it_blocks_deletion_when_a_household_is_linked_to_a_target_hill(): void
    {
        [$butanyerera, $muyinga] = $this->creerTerritoires();
        $colline = $this->creerColline($muyinga, 'Colline avec ménage');
        Menage::withoutGlobalScopes()->create([
            'code_menage' => 'MEN-001',
            'colline_id' => $colline->id,
        ]);

        $this->artisan('geo:supprimer-secteurs-cibles', ['--execute' => true])
            ->expectsOutputToContain('Suppression bloquée')
            ->assertExitCode(1);

        $this->assertDatabaseHas('provinces', ['id' => $butanyerera->id]);
        $this->assertDatabaseHas('communes', ['id' => $muyinga->id]);
        $this->assertDatabaseHas('menages', ['code_menage' => 'MEN-001']);
    }

    public function test_it_blocks_deletion_when_a_household_has_a_secondary_target_hill(): void
    {
        [, $muyinga, , $autre] = $this->creerTerritoires();
        $collineCible = $this->creerColline($muyinga, 'Colline cible secondaire');
        $collinePrincipale = $this->creerColline($autre, 'Colline principale');
        $menage = Menage::withoutGlobalScopes()->create([
            'code_menage' => 'MEN-002',
            'colline_id' => $collinePrincipale->id,
        ]);

        DB::table('menage_colline')->insert([
            'menage_id' => $menage->id,
            'colline_id' => $collineCible->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('geo:supprimer-secteurs-cibles', ['--execute' => true])
            ->expectsOutputToContain('Suppression bloquée')
            ->assertExitCode(1);

        $this->assertDatabaseHas('menages', ['code_menage' => 'MEN-002']);
        $this->assertDatabaseHas('communes', ['id' => $muyinga->id]);
    }

    public function test_it_deletes_the_whole_butanyerera_province_and_only_two_buhumuza_communes(): void
    {
        [$butanyerera, $muyinga, $butihinda, $autre] = $this->creerTerritoires();

        $this->artisan('geo:supprimer-secteurs-cibles', ['--execute' => true])
            ->expectsConfirmation('Confirmer la suppression des territoires listés et de leurs affectations ?', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('provinces', ['id' => $butanyerera->id]);
        $this->assertDatabaseMissing('communes', ['province_id' => $butanyerera->id]);
        $this->assertDatabaseMissing('communes', ['id' => $muyinga->id]);
        $this->assertDatabaseMissing('communes', ['id' => $butihinda->id]);
        $this->assertDatabaseHas('communes', ['id' => $autre->id]);
    }

    private function creerTerritoires(): array
    {
        $butanyerera = Province::create(['code' => 'BUT', 'nom' => 'Butanyerera']);
        $buhumuza = Province::create(['code' => 'BUH', 'nom' => 'Buhumuza']);

        $this->creerColline(
            Commune::create(['province_id' => $butanyerera->id, 'nom' => 'Commune complète']),
            'Colline Butanyerera'
        );

        $muyinga = Commune::create(['province_id' => $buhumuza->id, 'nom' => 'Muyinga']);
        $butihinda = Commune::create(['province_id' => $buhumuza->id, 'nom' => 'Butihinda']);
        $autre = Commune::create(['province_id' => $buhumuza->id, 'nom' => 'Autre commune']);

        $this->creerColline($muyinga, 'Colline Muyinga');
        $this->creerColline($butihinda, 'Colline Butihinda');
        $this->creerColline($autre, 'Colline conservée');

        return [$butanyerera, $muyinga, $butihinda, $autre];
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
