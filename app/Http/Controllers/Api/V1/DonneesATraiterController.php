<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DonneeATraiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonneesATraiterController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['parcelle', 'reponse'])],
            'enqueteur_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')
                    ->where('role', 'enqueteur')
                    ->where('actif', true),
            ],
            'per_page' => ['nullable', Rule::in([10, 25, 50])],
        ]);

        $parPage = (int) ($filters['per_page'] ?? 25);
        $query = DonneeATraiter::query()
            ->with([
                'menage:id,code_menage,nom_chef_menage,prenom_chef_menage',
                'enqueteur:id,name',
            ])
            ->where('statut', 'a_traiter');

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['enqueteur_id'])) {
            $query->where('enqueteur_id', $filters['enqueteur_id']);
        }

        $recherche = trim((string) ($filters['q'] ?? ''));
        if ($recherche !== '') {
            $query->where(function ($sousRequete) use ($recherche): void {
                if (ctype_digit($recherche)) {
                    $sousRequete
                        ->where('id', (int) $recherche)
                        ->orWhere('source_id', (int) $recherche)
                        ->orWhere('menage_id', (int) $recherche);
                }

                $sousRequete->orWhereHas('menage', function ($menage) use ($recherche): void {
                    $menage->where('code_menage', 'like', "%{$recherche}%")
                        ->orWhere('nom_chef_menage', 'like', "%{$recherche}%")
                        ->orWhere('prenom_chef_menage', 'like', "%{$recherche}%");
                });
            });
        }

        $donnees = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($parPage)
            ->withQueryString();

        $enAttente = DonneeATraiter::query()->where('statut', 'a_traiter');

        return response()->json([
            'success' => true,
            'data' => $donnees->getCollection()
                ->map(fn (DonneeATraiter $donnee): array => [
                    'id' => $donnee->id,
                    'type' => $donnee->type,
                    'source_id' => $donnee->source_id,
                    'menage_id' => $donnee->menage_id,
                    'menage' => $donnee->menage ? [
                        'code_menage' => $donnee->menage->code_menage,
                        'nom' => $donnee->menage->nom_chef_menage,
                        'prenom' => $donnee->menage->prenom_chef_menage,
                    ] : null,
                    'enqueteur_id' => $donnee->enqueteur_id,
                    'enqueteur' => $donnee->enqueteur?->name,
                    'payload' => $donnee->payload,
                    'created_at' => $donnee->created_at?->toIso8601String(),
                ])
                ->values(),
            'pagination' => [
                'current_page' => $donnees->currentPage(),
                'last_page' => $donnees->lastPage(),
                'per_page' => $donnees->perPage(),
                'total' => $donnees->total(),
            ],
            'totaux' => [
                'total' => (clone $enAttente)->count(),
                'parcelles' => (clone $enAttente)->where('type', 'parcelle')->count(),
                'reponses' => (clone $enAttente)->where('type', 'reponse')->count(),
            ],
        ]);
    }

    public function confirmer(Request $request): JsonResponse
    {
        $donneesValidees = $request->validate([
            'donnee_ids' => ['required', 'array', 'min:1', 'max:500'],
            'donnee_ids.*' => ['required', 'integer', 'distinct'],
            'enqueteur_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')
                    ->where('role', 'enqueteur')
                    ->where('actif', true),
            ],
        ]);
        $donneeIds = array_map('intval', $donneesValidees['donnee_ids']);
        $enqueteurId = (int) $donneesValidees['enqueteur_id'];

        $nombreTraite = DB::transaction(function () use ($donneeIds, $enqueteurId): int {
            $donneesEnAttente = DonneeATraiter::query()
                ->whereIn('id', $donneeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($donneesEnAttente->count() !== count($donneeIds)) {
                throw ValidationException::withMessages([
                    'donnee_ids' => ['Une ou plusieurs données sélectionnées sont introuvables.'],
                ]);
            }

            if ($donneesEnAttente->contains(
                fn (DonneeATraiter $donnee): bool => $donnee->statut !== 'a_traiter'
            )) {
                throw ValidationException::withMessages([
                    'donnee_ids' => ['Une ou plusieurs données sélectionnées ont déjà été traitées.'],
                ]);
            }

            if ($donneesEnAttente->contains(
                fn (DonneeATraiter $donnee): bool => (int) $donnee->enqueteur_id !== $enqueteurId
            )) {
                throw ValidationException::withMessages([
                    'donnee_ids' => ['Sélectionnez uniquement des données prévues pour le même enquêteur.'],
                ]);
            }

            foreach ($donneesEnAttente->groupBy('type') as $type => $groupe) {
                $tableSource = match ($type) {
                    'parcelle' => 'parcelles',
                    'reponse' => 'reponses_questionnaire',
                    default => throw ValidationException::withMessages([
                        'donnee_ids' => ['Le type d’une donnée sélectionnée est invalide.'],
                    ]),
                };
                $sourceIds = $groupe->pluck('source_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $sources = DB::table($tableSource)
                    ->whereIn('id', $sourceIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($sources->count() !== count($sourceIds)) {
                    throw ValidationException::withMessages([
                        'donnee_ids' => ['Une donnée source a été supprimée depuis sa mise en attente.'],
                    ]);
                }

                foreach ($groupe as $donnee) {
                    $source = $sources->get((int) $donnee->source_id);

                    if ($source->enqueteur_id !== null) {
                        throw ValidationException::withMessages([
                            'donnee_ids' => ['Une donnée source a déjà été attribuée. Le lot n’a pas été traité.'],
                        ]);
                    }

                    $miseAJour = DB::table($tableSource)
                        ->where('id', $donnee->source_id)
                        ->whereNull('enqueteur_id')
                        ->update([
                            'enqueteur_id' => $enqueteurId,
                            'updated_at' => now(),
                        ]);

                    if ($miseAJour !== 1) {
                        throw ValidationException::withMessages([
                            'donnee_ids' => ['Une donnée source a changé. Le lot n’a pas été traité.'],
                        ]);
                    }

                    $donnee->update([
                        'statut' => 'traite',
                        'traite_at' => now(),
                    ]);
                }
            }

            return $donneesEnAttente->count();
        });

        return response()->json([
            'success' => true,
            'message' => 'Les données sélectionnées ont été confirmées et attribuées.',
            'resultat' => [
                'nombre_traite' => $nombreTraite,
                'enqueteur_id' => $enqueteurId,
            ],
        ]);
    }
}
