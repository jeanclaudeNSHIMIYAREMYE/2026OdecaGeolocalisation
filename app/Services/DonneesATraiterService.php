<?php

namespace App\Services;

use App\Models\DonneeATraiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DonneesATraiterService
{
    private const TABLES_SOURCES = [
        'parcelle' => 'parcelles',
        'reponse' => 'reponses_questionnaire',
    ];

    public function confirmer(
        array $donneeIds,
        int $enqueteurId,
        int $valideParId,
    ): int
    {
        return DB::transaction(function () use ($donneeIds, $enqueteurId, $valideParId): int {
            $donnees = DonneeATraiter::query()
                ->whereIn('id', $donneeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($donnees->count() !== count($donneeIds)) {
                throw ValidationException::withMessages([
                    'donnee_ids' => ['Une ou plusieurs données sélectionnées sont introuvables.'],
                ]);
            }

            if ($donnees->contains(
                fn (DonneeATraiter $donnee): bool => $donnee->statut !== 'a_traiter'
            )) {
                throw ValidationException::withMessages([
                    'donnee_ids' => ['Une ou plusieurs données sélectionnées ont déjà été traitées.'],
                ]);
            }

            if ($donnees->contains(
                fn (DonneeATraiter $donnee): bool => (int) $donnee->enqueteur_id !== $enqueteurId
            )) {
                throw ValidationException::withMessages([
                    'donnee_ids' => ['Sélectionnez uniquement des données prévues pour le même enquêteur.'],
                ]);
            }

            foreach ($donnees->groupBy('type') as $type => $groupe) {
                $tableSource = self::TABLES_SOURCES[$type] ?? null;
                if ($tableSource === null) {
                    throw ValidationException::withMessages([
                        'donnee_ids' => ['Le type d’une donnée sélectionnée est invalide.'],
                    ]);
                }

                $sourceIds = $groupe->pluck('source_id')->unique()->values()->all();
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

                foreach ($sourceIds as $sourceId) {
                    $source = $sources->get($sourceId);

                    if ($source->enqueteur_id !== null) {
                        throw ValidationException::withMessages([
                            'donnee_ids' => ['Une donnée source a déjà été attribuée. Le lot n’a pas été traité.'],
                        ]);
                    }

                    $miseAJour = DB::table($tableSource)
                        ->where('id', $sourceId)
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
                }
            }

            $maintenant = now();
            DonneeATraiter::query()
                ->whereIn('id', $donnees->modelKeys())
                ->update([
                    'statut' => 'traite',
                    'traite_at' => $maintenant,
                    'traite_par_id' => $valideParId,
                    'updated_at' => $maintenant,
                ]);

            return $donnees->count();
        });
    }

    public function reouvrir(
        DonneeATraiter $donnee,
        int $ancienEnqueteurId,
        int $nouvelEnqueteurId,
    ): int {
        return DB::transaction(function () use ($donnee, $ancienEnqueteurId, $nouvelEnqueteurId): int {
            $ligne = DonneeATraiter::query()
                ->whereKey($donnee->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ! in_array($ligne->statut, ['a_traiter', 'traite'], true)
                || (int) $ligne->enqueteur_id !== $ancienEnqueteurId
            ) {
                throw ValidationException::withMessages([
                    'donnee' => ['Cette donnée a changé depuis son affichage. Rechargez la page avant de réessayer.'],
                ]);
            }

            $tableSource = self::TABLES_SOURCES[$ligne->type] ?? null;
            if ($tableSource === null) {
                throw ValidationException::withMessages([
                    'donnee' => ['Le type de cette donnée est invalide.'],
                ]);
            }

            $lignesSource = DB::table('donnees_a_traiter')
                ->where('type', $ligne->type)
                ->where('source_id', $ligne->source_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lignesSource->contains(
                fn (object $ligneSource): bool => (int) $ligneSource->enqueteur_id !== (int) $ligne->enqueteur_id
            )) {
                throw ValidationException::withMessages([
                    'donnee' => ['Les lignes de file de cette source ont des enquêteurs différents. Corrigez-les séparément.'],
                ]);
            }

            $source = DB::table($tableSource)
                ->where('id', $ligne->source_id)
                ->lockForUpdate()
                ->first(['id', 'enqueteur_id']);

            if (
                $source === null
                || ($source->enqueteur_id !== null
                    && (int) $source->enqueteur_id !== (int) $ligne->enqueteur_id)
            ) {
                throw ValidationException::withMessages([
                    'donnee' => ['La source est attribuée à un autre enquêteur. Aucune modification effectuée.'],
                ]);
            }

            $maintenant = now();
            if ($source->enqueteur_id !== null) {
                $miseAJour = DB::table($tableSource)
                    ->where('id', $ligne->source_id)
                    ->where('enqueteur_id', $ligne->enqueteur_id)
                    ->update([
                        'enqueteur_id' => null,
                        'updated_at' => $maintenant,
                    ]);

                if ($miseAJour !== 1) {
                    throw ValidationException::withMessages([
                        'donnee' => ['L’attribution de la source a changé. Aucune modification effectuée.'],
                    ]);
                }
            }

            DB::table('donnees_a_traiter')
                ->where('type', $ligne->type)
                ->where('source_id', $ligne->source_id)
                ->update([
                    'enqueteur_id' => $nouvelEnqueteurId,
                    'statut' => 'a_traiter',
                    'updated_at' => $maintenant,
                ]);

            return $lignesSource->count();
        });
    }
}
