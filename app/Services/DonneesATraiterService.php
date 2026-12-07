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

    public function confirmerAttributionSource(
        string $type,
        int $sourceId,
        int $menageId,
        int $enqueteurId,
        int $valideParId,
    ): void {
        $tableSource = self::TABLES_SOURCES[$type] ?? null;
        if ($tableSource === null) {
            throw ValidationException::withMessages([
                'donnee' => ['Le type de cette donnée est invalide.'],
            ]);
        }

        DB::transaction(function () use (
            $type,
            $sourceId,
            $menageId,
            $enqueteurId,
            $valideParId,
            $tableSource,
        ): void {
            $lignesEnFile = DB::table('donnees_a_traiter')
                ->where('type', $type)
                ->where('source_id', $sourceId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            $source = DB::table($tableSource)
                ->where('id', $sourceId)
                ->where('menage_id', $menageId)
                ->lockForUpdate()
                ->first();

            if ($source === null) {
                throw ValidationException::withMessages([
                    'donnee' => ['Cette donnée n’appartient pas à ce ménage ou n’existe plus.'],
                ]);
            }

            if ($source->enqueteur_id !== null) {
                throw ValidationException::withMessages([
                    'donnee' => ['Cette donnée a déjà été attribuée. Rechargez la page avant de réessayer.'],
                ]);
            }

            $maintenant = now();
            $miseAJour = DB::table($tableSource)
                ->where('id', $sourceId)
                ->where('menage_id', $menageId)
                ->whereNull('enqueteur_id')
                ->update([
                    'enqueteur_id' => $enqueteurId,
                    'updated_at' => $maintenant,
                ]);

            if ($miseAJour !== 1) {
                throw ValidationException::withMessages([
                    'donnee' => ['L’attribution de cette donnée a changé. Rechargez la page avant de réessayer.'],
                ]);
            }

            if ($lignesEnFile->isNotEmpty()) {
                DB::table('donnees_a_traiter')
                    ->whereIn('id', $lignesEnFile->pluck('id'))
                    ->update([
                        'menage_id' => $menageId,
                        'enqueteur_id' => $enqueteurId,
                        'statut' => 'traite',
                        'traite_at' => $maintenant,
                        'traite_par_id' => $valideParId,
                        'updated_at' => $maintenant,
                    ]);

                return;
            }

            DB::table('donnees_a_traiter')->insert([
                'type' => $type,
                'source_id' => $sourceId,
                'menage_id' => $menageId,
                'enqueteur_id' => $enqueteurId,
                'payload' => json_encode(
                    (array) $source,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ),
                'statut' => 'traite',
                'traite_at' => $maintenant,
                'traite_par_id' => $valideParId,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ]);
        });
    }

    public function confirmerAttributionReponsesMenage(
        int $menageId,
        int $enqueteurId,
        int $valideParId,
    ): int {
        return DB::transaction(function () use ($menageId, $enqueteurId, $valideParId): int {
            $reponses = DB::table('reponses_questionnaire')
                ->where('menage_id', $menageId)
                ->whereNull('enqueteur_id')
                ->orderBy('id')
                ->get();
            $reponseIds = $reponses->pluck('id')->map(fn ($id): int => (int) $id)->all();

            if ($reponseIds === []) {
                throw ValidationException::withMessages([
                    'reponses' => ['Aucune réponse sans enquêteur à confirmer pour ce ménage.'],
                ]);
            }

            $lignesEnFile = DB::table('donnees_a_traiter')
                ->where('type', 'reponse')
                ->whereIn('source_id', $reponseIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'source_id']);

            $reponsesVerrouillees = DB::table('reponses_questionnaire')
                ->where('menage_id', $menageId)
                ->whereIn('id', $reponseIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $reponsesVerrouillees->count() !== count($reponseIds)
                || $reponsesVerrouillees->contains(
                    fn (object $reponse): bool => $reponse->enqueteur_id !== null
                )
            ) {
                throw ValidationException::withMessages([
                    'reponses' => ['Une ou plusieurs réponses ont changé. Rechargez la page avant de réessayer.'],
                ]);
            }

            $maintenant = now();
            $miseAJour = DB::table('reponses_questionnaire')
                ->where('menage_id', $menageId)
                ->whereIn('id', $reponseIds)
                ->whereNull('enqueteur_id')
                ->update([
                    'enqueteur_id' => $enqueteurId,
                    'updated_at' => $maintenant,
                ]);

            if ($miseAJour !== count($reponseIds)) {
                throw ValidationException::withMessages([
                    'reponses' => ['Une ou plusieurs réponses ont changé. Aucune attribution effectuée.'],
                ]);
            }

            $sourceIdsEnFile = $lignesEnFile
                ->pluck('source_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->all();

            if ($lignesEnFile->isNotEmpty()) {
                DB::table('donnees_a_traiter')
                    ->whereIn('id', $lignesEnFile->pluck('id'))
                    ->update([
                        'menage_id' => $menageId,
                        'enqueteur_id' => $enqueteurId,
                        'statut' => 'traite',
                        'traite_at' => $maintenant,
                        'traite_par_id' => $valideParId,
                        'updated_at' => $maintenant,
                    ]);
            }

            $reponsesSansLigneEnFile = array_values(array_diff($reponseIds, $sourceIdsEnFile));
            if ($reponsesSansLigneEnFile !== []) {
                $reponsesParId = $reponsesVerrouillees->keyBy('id');
                $nouvellesLignes = collect($reponsesSansLigneEnFile)
                    ->map(fn (int $id): array => [
                        'type' => 'reponse',
                        'source_id' => $id,
                        'menage_id' => $menageId,
                        'enqueteur_id' => $enqueteurId,
                        'payload' => json_encode(
                            (array) $reponsesParId->get($id),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                        ),
                        'statut' => 'traite',
                        'traite_at' => $maintenant,
                        'traite_par_id' => $valideParId,
                        'created_at' => $maintenant,
                        'updated_at' => $maintenant,
                    ])
                    ->all();

                DB::table('donnees_a_traiter')->insert($nouvellesLignes);
            }

            return count($reponseIds);
        });
    }

}
