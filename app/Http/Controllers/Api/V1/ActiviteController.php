<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Parcelle;
use App\Models\ReponseQuestionnaire;
use App\Support\AccesTerritorial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ActiviteController extends Controller
{
    /**
     * Enregistre les activites realisees par l'enqueteur connecte.
     * L'enqueteur_id du mobile n'est jamais utilise.
     */
    public function store(Request $request): JsonResponse
    {
        $utilisateur = $request->user();

        if ($utilisateur?->role !== 'enqueteur') {
            return response()->json([
                'message' => 'Seul un enqueteur peut envoyer ses activites.',
            ], 403);
        }

        $donnees = $request->validate([
            'parcelles' => ['nullable', 'array'],
            'parcelles.*.server_id' => ['required', 'integer', 'distinct'],
            'reponses' => ['nullable', 'array'],
            'reponses.*.server_id' => ['required', 'integer', 'distinct'],
        ]);

        $parcellesTraitees = 0;
        $reponsesTraitees = 0;

        DB::transaction(function () use (
            $donnees,
            $utilisateur,
            &$parcellesTraitees,
            &$reponsesTraitees
        ): void {
            foreach ($donnees['parcelles'] ?? [] as $element) {
                $parcelle = Parcelle::withoutGlobalScopes()
                    ->whereKey($element['server_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$parcelle) {
                    throw ValidationException::withMessages([
                        'parcelles' => [
                            "La parcelle {$element['server_id']} est introuvable.",
                        ],
                    ]);
                }

                AccesTerritorial::verifierMenage(
                    $utilisateur,
                    (int) $parcelle->menage_id
                );

                $parcelle->update(['enqueteur_id' => $utilisateur->id]);
                $parcellesTraitees++;
            }

            foreach ($donnees['reponses'] ?? [] as $element) {
                $reponse = ReponseQuestionnaire::withoutGlobalScopes()
                    ->whereKey($element['server_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$reponse) {
                    throw ValidationException::withMessages([
                        'reponses' => [
                            "La reponse {$element['server_id']} est introuvable.",
                        ],
                    ]);
                }

                AccesTerritorial::verifierMenage(
                    $utilisateur,
                    (int) $reponse->menage_id
                );

                $reponse->update(['enqueteur_id' => $utilisateur->id]);
                $reponsesTraitees++;
            }
        });

        return response()->json([
            'message' => 'Activites enregistrees avec succes.',
            'enqueteur_id' => $utilisateur->id,
            'parcelles_traitees' => $parcellesTraitees,
            'reponses_traitees' => $reponsesTraitees,
        ]);
    }
}
