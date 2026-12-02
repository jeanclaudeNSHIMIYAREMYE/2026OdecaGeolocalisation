<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Menage;
use App\Models\Parcelle;
use App\Models\ReponseQuestionnaire;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DonneesAAttribuerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $enqueteur = $this->enqueteurConnecte($request);

        $menages = $this->menagesAccessibles($enqueteur)
            ->where(function (Builder $query): void {
                $query->whereHas(
                    'parcelles',
                    fn (Builder $parcelles) => $this->parcellesSansAttributionEnAttente($parcelles)
                )->orWhereHas(
                    'reponses',
                    fn (Builder $reponses) => $this->reponsesSansAttributionEnAttente($reponses)
                );
            })
            ->with([
                'colline:id,nom',
                'collines' => fn ($query) => $query->orderBy('collines.id'),
                'parcelles' => fn (HasMany $query) => $this->parcellesSansAttributionEnAttente($query->getQuery())
                    ->orderBy('parcelles.id'),
                'reponses' => fn (HasMany $query) => $this->reponsesSansAttributionEnAttente($query->getQuery())
                    ->with('question:id,code,libelle')
                    ->orderBy('reponses_questionnaire.id'),
            ])
            ->orderBy('menages.id')
            ->get();

        $parcellesTotal = $menages->sum(
            fn (Menage $menage): int => $menage->parcelles->count()
        );
        $reponsesTotal = $menages->sum(
            fn (Menage $menage): int => $menage->reponses->count()
        );

        return response()->json([
            'success' => true,
            'message' => 'Données sans enquêteur récupérées.',
            'meta' => [
                'enqueteur_id' => $enqueteur->id,
                'generated_at' => now()->toIso8601String(),
            ],
            'data' => [
                'menages' => $menages->map(fn (Menage $menage): array => [
                    'id' => $menage->id,
                    'code_menage' => $menage->code_menage,
                    'type_menage' => $menage->type_menage,
                    'cni' => $menage->cni,
                    'chef_menage' => [
                        'nom' => $menage->nom_chef_menage,
                        'prenom' => $menage->prenom_chef_menage,
                    ],
                    'colline' => $menage->colline ? [
                        'id' => $menage->colline->id,
                        'nom' => $menage->colline->nom,
                    ] : null,
                    'collines_duplication' => $menage->collines
                        ->where('id', '!=', $menage->colline_id)
                        ->map(fn ($colline): array => [
                            'id' => $colline->id,
                            'nom' => $colline->nom,
                        ])
                        ->values(),
                    'parcelles' => $menage->parcelles->map(
                        fn (Parcelle $parcelle): array => [
                            'id' => $parcelle->id,
                            'type_parcelle' => $parcelle->type_parcelle,
                            'nombre_pieds' => $parcelle->nombre_pieds,
                            'surface_verger' => $parcelle->surface_verger,
                            'latitude' => $parcelle->latitude === null
                                ? null
                                : (float) $parcelle->latitude,
                            'longitude' => $parcelle->longitude === null
                                ? null
                                : (float) $parcelle->longitude,
                            'created_at' => $parcelle->created_at?->toIso8601String(),
                        ]
                    )->values(),
                    'reponses' => $menage->reponses->map(
                        fn (ReponseQuestionnaire $reponse): array => [
                            'id' => $reponse->id,
                            'question' => $reponse->question ? [
                                'id' => $reponse->question->id,
                                'code' => $reponse->question->code,
                                'libelle' => $reponse->question->libelle,
                            ] : null,
                            'valeur' => $reponse->valeur,
                            'created_at' => $reponse->created_at?->toIso8601String(),
                        ]
                    )->values(),
                ])->values(),
            ],
            'totaux' => [
                'menages' => $menages->count(),
                'parcelles' => $parcellesTotal,
                'reponses' => $reponsesTotal,
                'enregistrements' => $parcellesTotal + $reponsesTotal,
            ],
        ]);
    }

    public function confirmer(Request $request): JsonResponse
    {
        $enqueteur = $this->enqueteurConnecte($request);

        $donnees = $request->validate([
            'parcelle_ids' => ['sometimes', 'array', 'max:500'],
            'parcelle_ids.*' => ['required', 'integer', 'distinct'],
            'reponse_ids' => ['sometimes', 'array', 'max:500'],
            'reponse_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $parcelleIds = array_map('intval', $donnees['parcelle_ids'] ?? []);
        $reponseIds = array_map('intval', $donnees['reponse_ids'] ?? []);

        if ($parcelleIds === [] && $reponseIds === []) {
            throw ValidationException::withMessages([
                'enregistrements' => [
                    'Sélectionnez au moins une parcelle ou une réponse à confirmer.',
                ],
            ]);
        }

        $resultat = DB::transaction(function () use ($enqueteur, $parcelleIds, $reponseIds): array {
            $parcelles = $parcelleIds === []
                ? collect()
                : $this->parcellesAccessibles($enqueteur)
                    ->whereIn('parcelles.id', $parcelleIds)
                    ->with('menage:id,enqueteur_id')
                    ->orderBy('parcelles.id')
                    ->lockForUpdate()
                    ->get();

            $reponses = $reponseIds === []
                ? collect()
                : $this->reponsesAccessibles($enqueteur)
                    ->whereIn('reponses_questionnaire.id', $reponseIds)
                    ->with('menage:id,enqueteur_id')
                    ->orderBy('reponses_questionnaire.id')
                    ->lockForUpdate()
                    ->get();

            if ($parcelles->count() !== count($parcelleIds)) {
                throw ValidationException::withMessages([
                    'parcelle_ids' => [
                        'Une ou plusieurs parcelles sont introuvables, déjà attribuées ou hors de votre affectation.',
                    ],
                ]);
            }

            if ($reponses->count() !== count($reponseIds)) {
                throw ValidationException::withMessages([
                    'reponse_ids' => [
                        'Une ou plusieurs réponses sont introuvables, déjà attribuées ou hors de votre affectation.',
                    ],
                ]);
            }

            $this->verifierNonAttribue($parcelles, 'parcelle');
            $this->verifierNonAttribue($reponses, 'réponse');

            $parcellesEnFile = $this->mettreEnFileTraitement(
                'parcelle',
                'parcelles',
                $parcelles->pluck('id')->all(),
                $enqueteur
            );
            $reponsesEnFile = $this->mettreEnFileTraitement(
                'reponse',
                'reponses_questionnaire',
                $reponses->pluck('id')->all(),
                $enqueteur
            );

            return [
                'parcelles_ajoutees_a_traiter' => $parcellesEnFile,
                'reponses_ajoutees_a_traiter' => $reponsesEnFile,
                'parcelles_deja_en_attente' => $parcelles->count() - $parcellesEnFile,
                'reponses_deja_en_attente' => $reponses->count() - $reponsesEnFile,
            ];
        });

        return response()->json([
            'message' => 'Les données sont en attente de validation par un administrateur. Les parcelles et réponses originales restent inchangées.',
            'enqueteur_id' => $enqueteur->id,
            'resultat' => $resultat,
        ]);
    }

    private function enqueteurConnecte(Request $request): User
    {
        $utilisateur = $request->user();

        abort_unless(
            $utilisateur instanceof User && $utilisateur->estEnqueteur(),
            403,
            'Cette opération est réservée aux enquêteurs.'
        );

        return $utilisateur;
    }

    private function parcellesSansAttributionEnAttente(Builder $query): Builder
    {
        return $query
            ->whereNull('parcelles.enqueteur_id')
            ->whereNotIn(
                'parcelles.id',
                DB::table('donnees_a_traiter')
                    ->select('source_id')
                    ->where('type', 'parcelle')
                    ->where('statut', 'a_traiter')
            );
    }

    private function reponsesSansAttributionEnAttente(Builder $query): Builder
    {
        return $query
            ->whereNull('reponses_questionnaire.enqueteur_id')
            ->whereNotIn(
                'reponses_questionnaire.id',
                DB::table('donnees_a_traiter')
                    ->select('source_id')
                    ->where('type', 'reponse')
                    ->where('statut', 'a_traiter')
            );
    }

    private function verifierNonAttribue(iterable $enregistrements, string $type): void
    {
        foreach ($enregistrements as $enregistrement) {
            if ($enregistrement->enqueteur_id !== null) {
                abort(409, "Cette {$type} a déjà été attribuée et ne peut pas être mise en attente.");
            }
        }
    }

    private function parcellesAccessibles(User $enqueteur): Builder
    {
        return Parcelle::query()->whereHas(
            'menage',
            fn (Builder $query) => $this->menageDansCollinesAssignees($query, $enqueteur)
        );
    }

    private function reponsesAccessibles(User $enqueteur): Builder
    {
        return ReponseQuestionnaire::query()->whereHas(
            'menage',
            fn (Builder $query) => $this->menageDansCollinesAssignees($query, $enqueteur)
        );
    }

    private function menageDansCollinesAssignees(Builder $query, User $enqueteur): Builder
    {
        $collineIds = $enqueteur->collinesIds();

        return $query
            ->where(function (Builder $menage) use ($collineIds): void {
                $menage
                    ->whereIn('menages.colline_id', $collineIds)
                    ->orWhereIn(
                        'menages.id',
                        DB::table('menage_colline')
                            ->select('menage_id')
                            ->whereIn('colline_id', $collineIds)
                    );
            })
            ->visiblePour($enqueteur);
    }

    private function menagesAccessibles(User $enqueteur): Builder
    {
        return $this->menageDansCollinesAssignees(Menage::query(), $enqueteur);
    }

    private function mettreEnFileTraitement(
        string $type,
        string $table,
        array $ids,
        User $enqueteur
    ): int {
        if ($ids === []) {
            return 0;
        }

        $maintenant = now();
        $lignes = DB::table($table)->whereIn('id', $ids)->get();
        $donnees = $lignes->map(fn (object $ligne): array => [
            'type' => $type,
            'source_id' => $ligne->id,
            'menage_id' => $ligne->menage_id,
            'enqueteur_id' => $enqueteur->id,
            'payload' => json_encode(
                (array) $ligne,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'statut' => 'a_traiter',
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ])->all();

        return collect($donnees)
            ->chunk(100)
            ->sum(fn ($lot): int => DB::table('donnees_a_traiter')->insertOrIgnore($lot->all()));
    }
}
