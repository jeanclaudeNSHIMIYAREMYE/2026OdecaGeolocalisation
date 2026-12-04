<?php

namespace Tests\Feature;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Province;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConfirmationAffectationEnqueteurTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_reuses_an_existing_supervisor_id_column(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['superviseur_id', 'role']);
            $table->dropForeign(['superviseur_id']);
            $table->dropForeign(['affectation_confirmee_par']);
            $table->dropColumn(['affectation_confirmee_at', 'affectation_confirmee_par']);
        });

        $migration = require database_path(
            'migrations/2026_12_04_120000_add_supervisor_assignment_confirmation_to_users_table.php'
        );
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('users', 'superviseur_id'));
        $this->assertTrue(Schema::hasColumn('users', 'affectation_confirmee_at'));
        $this->assertTrue(Schema::hasColumn('users', 'affectation_confirmee_par'));
        $this->assertTrue(Schema::hasForeignKey('users', ['superviseur_id']));
        $this->assertTrue(Schema::hasForeignKey('users', ['affectation_confirmee_par']));
        $this->assertTrue(Schema::hasIndex('users', ['superviseur_id', 'role']));
    }

    public function test_supervisor_creating_an_investigator_assigns_and_can_confirm_them(): void
    {
        $superviseur = User::factory()->create([
            'name' => 'Z Superviseur communal',
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $colline = $this->creerColline();
        $superviseur->collines()->attach($colline->id);

        $this->actingAs($superviseur)->post(route('utilisateurs.store'), [
            'name' => 'A Enquêteur affecté',
            'email' => 'enqueteur-affecte@example.com',
            'role' => 'enqueteur',
            'collines_ids' => [$colline->id],
            'password' => 'password123',
        ])->assertRedirect(route('utilisateurs.index'));

        $enqueteur = User::where('email', 'enqueteur-affecte@example.com')->firstOrFail();
        $this->assertSame($superviseur->id, $enqueteur->superviseur_id);
        $this->assertNull($enqueteur->affectation_confirmee_at);

        $this->actingAs($superviseur)
            ->get(route('utilisateurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Utilisateurs/Index')
                ->where('utilisateurs.data.0.id', $enqueteur->id)
                ->where('utilisateurs.data.0.peut_confirmer_affectation', true)
                ->where('utilisateurs.data.1.enqueteurs_associes.0.id', $enqueteur->id)
                ->where('utilisateurs.data.1.enqueteurs_a_confirmer', 1));

        $this->actingAs($superviseur)
            ->post(route('utilisateurs.confirmer-affectation', $enqueteur))
            ->assertSessionHas('succes');

        $this->assertDatabaseHas('users', [
            'id' => $enqueteur->id,
            'superviseur_id' => $superviseur->id,
            'affectation_confirmee_par' => $superviseur->id,
        ]);
        $this->assertNotNull($enqueteur->fresh()->affectation_confirmee_at);
    }

    public function test_each_supervisor_level_can_confirm_all_of_their_pending_investigators(): void
    {
        $colline = $this->creerColline();
        $colline->load('zone.commune');
        $provinceId = $colline->zone->commune->province_id;

        foreach ([
            'superviseur_national',
            'superviseur_provincial',
            'superviseur_communal',
        ] as $role) {
            $superviseur = User::factory()->create([
                'role' => $role,
                'province_id' => $role === 'superviseur_provincial' ? $provinceId : null,
                'actif' => true,
            ]);

            if ($role === 'superviseur_communal') {
                $superviseur->collines()->attach($colline->id);
            }

            $enqueteurs = collect(range(1, 2))->map(function () use ($superviseur, $colline) {
                $enqueteur = User::factory()->create([
                    'role' => 'enqueteur',
                    'superviseur_id' => $superviseur->id,
                    'actif' => true,
                ]);
                $enqueteur->collines()->attach($colline->id);

                return $enqueteur;
            });

            $this->actingAs($superviseur)
                ->post(route('utilisateurs.confirmer-enqueteurs-affectes'))
                ->assertSessionHas('succes');

            foreach ($enqueteurs as $enqueteur) {
                $this->assertDatabaseHas('users', [
                    'id' => $enqueteur->id,
                    'superviseur_id' => $superviseur->id,
                    'affectation_confirmee_par' => $superviseur->id,
                ]);
                $this->assertNotNull($enqueteur->fresh()->affectation_confirmee_at);
            }
        }
    }

    public function test_provincial_supervisor_can_confirm_investigators_linked_to_a_communal_supervisor_in_their_province(): void
    {
        $colline = $this->creerColline();
        $colline->load('zone.commune');
        $superviseurProvincial = User::factory()->create([
            'role' => 'superviseur_provincial',
            'province_id' => $colline->zone->commune->province_id,
            'actif' => true,
        ]);
        $superviseurCommunal = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $superviseurCommunal->collines()->attach($colline->id);

        $enqueteurs = collect([
            'A Enquêteur communal de la province',
            'B Enquêteur communal de la province',
        ])->map(function (string $nom, int $index) use ($superviseurCommunal, $colline) {
            $enqueteur = User::factory()->create([
                'name' => $nom,
                'role' => 'enqueteur',
                'superviseur_id' => $superviseurCommunal->id,
                'actif' => true,
            ]);
            if ($index === 0) {
                $enqueteur->collines()->attach($colline->id);
            }

            return $enqueteur;
        });
        $enqueteurSansColline = User::factory()->create([
            'name' => 'C Enquêteur sans colline affectée',
            'role' => 'enqueteur',
            'province_id' => $superviseurProvincial->province_id,
            'actif' => true,
        ]);

        $this->actingAs($superviseurProvincial)
            ->get(route('utilisateurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data', fn ($data) => collect($data)->contains(
                    fn ($utilisateur) => $utilisateur['id'] === $enqueteurs[0]->id
                        && $utilisateur['peut_confirmer_affectation'] === true,
                )));

        $this->actingAs($superviseurProvincial)
            ->get(route('utilisateurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data', fn ($data) => collect($data)->contains(
                    fn ($utilisateur) => $utilisateur['id'] === $enqueteurs[1]->id
                        && $utilisateur['peut_confirmer_affectation'] === true,
                )));

        $this->actingAs($superviseurProvincial)
            ->get(route('utilisateurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data', fn ($data) => collect($data)->contains(
                    fn ($utilisateur) => $utilisateur['id'] === $enqueteurSansColline->id
                        && $utilisateur['peut_confirmer_affectation'] === true,
                )));

        $this->actingAs($superviseurProvincial)
            ->post(route('utilisateurs.confirmer-affectation', $enqueteurs[0]))
            ->assertSessionHas('succes');

        $this->assertDatabaseHas('users', [
            'id' => $enqueteurs[0]->id,
            'superviseur_id' => $superviseurCommunal->id,
            'affectation_confirmee_par' => $superviseurProvincial->id,
        ]);

        $this->actingAs($superviseurProvincial)
            ->get(route('utilisateurs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data', fn ($data) => collect($data)->contains(
                    fn ($utilisateur) => $utilisateur['id'] === $superviseurProvincial->id
                        && $utilisateur['enqueteurs_a_confirmer'] === 2,
                )));

        $this->actingAs($superviseurProvincial)
            ->post(route('utilisateurs.confirmer-enqueteurs-affectes'))
            ->assertSessionHas('succes');

        $this->assertDatabaseHas('users', [
            'id' => $enqueteurs[1]->id,
            'superviseur_id' => $superviseurCommunal->id,
            'affectation_confirmee_par' => $superviseurProvincial->id,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $enqueteurSansColline->id,
            'superviseur_id' => $superviseurProvincial->id,
            'affectation_confirmee_par' => $superviseurProvincial->id,
        ]);
    }

    public function test_supervisor_cannot_confirm_an_investigator_assigned_to_another_supervisor(): void
    {
        $superviseurA = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $superviseurB = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'superviseur_id' => $superviseurA->id,
            'actif' => true,
        ]);

        $this->actingAs($superviseurB)
            ->withHeader('Accept', 'application/json')
            ->post(route('utilisateurs.confirmer-affectation', $enqueteur))
            ->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $enqueteur->id,
            'affectation_confirmee_at' => null,
            'affectation_confirmee_par' => null,
        ]);
    }

    public function test_admin_can_assign_an_existing_investigator_to_a_covering_supervisor(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'actif' => true,
        ]);
        $superviseur = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $colline = $this->creerColline();
        $superviseur->collines()->attach($colline->id);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteur->collines()->attach($colline->id);

        $this->actingAs($admin)
            ->post(route('utilisateurs.associer-superviseur', $enqueteur), [
                'superviseur_id' => $superviseur->id,
            ])
            ->assertSessionHas('succes');

        $this->assertDatabaseHas('users', [
            'id' => $enqueteur->id,
            'superviseur_id' => $superviseur->id,
            'affectation_confirmee_at' => null,
        ]);
    }

    public function test_admin_cannot_assign_an_investigator_outside_supervisor_scope(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'actif' => true,
        ]);
        $superviseur = User::factory()->create([
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $enqueteur = User::factory()->create([
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteur->collines()->attach($this->creerColline()->id);

        $this->actingAs($admin)
            ->from(route('utilisateurs.index'))
            ->post(route('utilisateurs.associer-superviseur', $enqueteur), [
                'superviseur_id' => $superviseur->id,
            ])
            ->assertSessionHasErrors('superviseur_id');

        $this->assertDatabaseHas('users', [
            'id' => $enqueteur->id,
            'superviseur_id' => null,
        ]);
    }

    public function test_each_supervisor_level_can_manually_assign_and_confirm_unassigned_investigators(): void
    {
        $collineCommunale = $this->creerColline();
        $collineProvinciale = $this->creerColline();
        $collineNationale = $this->creerColline();
        $collineCommunale->load('zone.commune');
        $collineProvinciale->load('zone.commune');

        $superviseurCommunal = User::factory()->create([
            'name' => 'Z Superviseur communal',
            'role' => 'superviseur_communal',
            'actif' => true,
        ]);
        $superviseurCommunal->collines()->attach($collineCommunale->id);
        $superviseurProvincialCommunal = User::factory()->create([
            'role' => 'superviseur_provincial',
            'province_id' => $collineCommunale->zone->commune->province_id,
            'actif' => true,
        ]);
        $superviseurProvincial = User::factory()->create([
            'name' => 'Y Superviseur provincial',
            'role' => 'superviseur_provincial',
            'province_id' => $collineProvinciale->zone->commune->province_id,
            'actif' => true,
        ]);
        $superviseurNational = User::factory()->create([
            'name' => 'X Superviseur national',
            'role' => 'superviseur_national',
            'actif' => true,
        ]);

        $enqueteurCommunal = User::factory()->create([
            'name' => 'A Enquêteur communal existant',
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteurCommunal->collines()->attach($collineCommunale->id);
        $enqueteurProvincial = User::factory()->create([
            'name' => 'B Enquêteur provincial existant',
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteurProvincial->collines()->attach($collineProvinciale->id);
        $enqueteurNational = User::factory()->create([
            'name' => 'C Enquêteur national existant',
            'role' => 'enqueteur',
            'actif' => true,
        ]);
        $enqueteurNational->collines()->attach($collineNationale->id);

        $this->actingAs($superviseurCommunal)
            ->get(route('utilisateurs.index', ['q' => $enqueteurCommunal->name]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data.0.id', $enqueteurCommunal->id)
                ->where('utilisateurs.data.0.peut_confirmer_affectation', true));

        $this->actingAs($superviseurProvincialCommunal)
            ->get(route('utilisateurs.index', ['q' => $enqueteurCommunal->name]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data.0.id', $enqueteurCommunal->id)
                ->where('utilisateurs.data.0.peut_confirmer_affectation', true));

        $this->actingAs($superviseurProvincialCommunal)
            ->post(route('utilisateurs.confirmer-affectation', $enqueteurCommunal))
            ->assertSessionHas('succes');

        $this->assertDatabaseHas('users', [
            'id' => $enqueteurCommunal->id,
            'superviseur_id' => $superviseurProvincialCommunal->id,
            'affectation_confirmee_par' => $superviseurProvincialCommunal->id,
        ]);

        $this->actingAs($superviseurNational)
            ->get(route('utilisateurs.index', ['q' => $enqueteurCommunal->name]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data.0.id', $enqueteurCommunal->id)
                ->where('utilisateurs.data.0.peut_confirmer_affectation', false));

        $this->actingAs($superviseurNational)
            ->withHeader('Accept', 'application/json')
            ->post(route('utilisateurs.confirmer-affectation', $enqueteurCommunal))
            ->assertForbidden();

        $this->actingAs($superviseurProvincial)
            ->get(route('utilisateurs.index', ['q' => $enqueteurProvincial->name]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data.0.id', $enqueteurProvincial->id)
                ->where('utilisateurs.data.0.peut_confirmer_affectation', true));

        $this->actingAs($superviseurNational)
            ->get(route('utilisateurs.index', ['q' => $enqueteurNational->name]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.data.0.id', $enqueteurNational->id)
                ->where('utilisateurs.data.0.peut_confirmer_affectation', true));

        foreach ([
            [$superviseurProvincial, $enqueteurProvincial],
            [$superviseurNational, $enqueteurNational],
        ] as [$superviseur, $enqueteur]) {
            $this->actingAs($superviseur)
                ->post(route('utilisateurs.confirmer-affectation', $enqueteur))
                ->assertSessionHas('succes');

            $this->assertDatabaseHas('users', [
                'id' => $enqueteur->id,
                'superviseur_id' => $superviseur->id,
                'affectation_confirmee_par' => $superviseur->id,
            ]);
        }
    }

    private function creerColline(): Colline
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

        return Colline::create([
            'zone_id' => $zone->id,
            'nom' => fake()->unique()->city(),
        ]);
    }
}
