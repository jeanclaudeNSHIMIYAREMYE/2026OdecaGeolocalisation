<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DonneeATraiter;
use App\Services\DonneesATraiterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DonneesATraiterController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['parcelle', 'reponse'])],
            'statut' => ['nullable', Rule::in(['a_traiter', 'traite', 'tous'])],
            'enqueteur_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')
                    ->where('role', 'enqueteur'),
            ],
            'per_page' => ['nullable', Rule::in([10, 25, 50])],
        ]);

        $parPage = (int) ($filters['per_page'] ?? 25);
        $query = DonneeATraiter::query()
            ->with([
                'menage:id,code_menage,nom_chef_menage,prenom_chef_menage',
                'enqueteur:id,name',
                'validePar:id,name',
            ]);

        $statut = $filters['statut'] ?? 'a_traiter';
        if ($statut !== 'tous') {
            $query->where('statut', $statut);
        }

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
                    'valide_par' => $donnee->validePar?->only(['id', 'name']),
                    'statut' => $donnee->statut,
                    'traite_at' => $donnee->traite_at?->toIso8601String(),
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

    public function confirmer(
        Request $request,
        DonneesATraiterService $service,
    ): JsonResponse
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

        $nombreTraite = $service->confirmer(
            $donneeIds,
            $enqueteurId,
            (int) $request->user()->id,
        );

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
