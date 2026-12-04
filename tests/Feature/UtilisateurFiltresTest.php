<?php

namespace Tests\Feature;

use App\Models\Commune;
use App\Models\Province;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UtilisateurFiltresTest extends TestCase
{
    use RefreshDatabase;

    public function test_provincial_filters_are_combined_instead_of_bypassed_by_own_user_row(): void
    {
        $province = Province::create([
            'code' => fake()->unique()->lexify('???'),
            'nom' => fake()->unique()->city(),
        ]);
        $commune = Commune::create([
            'province_id' => $province->id,
            'nom' => fake()->unique()->city(),
        ]);
        $autreProvince = Province::create([
            'code' => fake()->unique()->lexify('???'),
            'nom' => fake()->unique()->city(),
        ]);
        $autreCommune = Commune::create([
            'province_id' => $autreProvince->id,
            'nom' => fake()->unique()->city(),
        ]);

        $superviseur = User::factory()->create([
            'role' => 'superviseur_provincial',
            'province_id' => $province->id,
            'actif' => true,
        ]);
        $enqueteurInactif = User::factory()->create([
            'name' => 'Enquêteur filtre cible',
            'role' => 'enqueteur',
            'province_id' => $province->id,
            'commune_id' => $commune->id,
            'actif' => false,
        ]);
        User::factory()->create([
            'role' => 'enqueteur',
            'province_id' => $province->id,
            'commune_id' => $commune->id,
            'actif' => true,
        ]);
        User::factory()->create([
            'role' => 'enqueteur',
            'province_id' => $autreProvince->id,
            'commune_id' => $autreCommune->id,
            'actif' => false,
        ]);

        $this->actingAs($superviseur)
            ->get(route('utilisateurs.index', [
                'q' => 'filtre cible',
                'role' => 'enqueteur',
                'actif' => '0',
                'province_id' => (string) $province->id,
                'commune_id' => (string) $commune->id,
                'per_page' => '25',
                'sort_by' => 'name',
                'sort_dir' => 'desc',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('utilisateurs.total', 1)
                ->where('utilisateurs.data.0.id', $enqueteurInactif->id)
                ->where('filters.q', 'filtre cible')
                ->where('filters.role', 'enqueteur')
                ->where('filters.actif', '0')
                ->where('filters.province_id', (string) $province->id)
                ->where('filters.commune_id', (string) $commune->id)
                ->where('filters.per_page', 25)
                ->where('filters.sort_by', 'name')
                ->where('filters.sort_dir', 'desc'));
    }
}
