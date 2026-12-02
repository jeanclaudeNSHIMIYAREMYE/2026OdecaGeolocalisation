<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AttribuerDonneesATraiter extends Command
{
    protected $signature = 'donnees-a-traiter:attribuer
        {--dry-run : Afficher toutes les lignes en attente sans modifier la base de données}';

    protected $description = 'Attribuer les enquêteurs de la file aux parcelles et réponses encore sans enquêteur';

    private const TABLES_SOURCES = [
        'parcelle' => 'parcelles',
        'reponse' => 'reponses_questionnaire',
    ];

    public function handle(): int
    {
        $colonnesNecessaires = [
            'donnees_a_traiter' => ['id', 'type', 'source_id', 'enqueteur_id', 'statut', 'traite_at'],
            'parcelles' => ['id', 'enqueteur_id'],
            'reponses_questionnaire' => ['id', 'enqueteur_id'],
            'users' => ['id', 'role'],
        ];

        foreach ($colonnesNecessaires as $table => $colonnes) {
            if (! Schema::hasTable($table)) {
                $this->error("La table « {$table} » est nécessaire pour cette commande.");

                return self::FAILURE;
            }

            foreach ($colonnes as $colonne) {
                if (! Schema::hasColumn($table, $colonne)) {
                    $this->error("La colonne « {$table}.{$colonne} » est nécessaire pour cette commande.");

                    return self::FAILURE;
                }
            }
        }

        $lignesEnAttente = DB::table('donnees_a_traiter')
            ->where('statut', 'a_traiter')
            ->select(['id', 'type', 'source_id', 'enqueteur_id'])
            ->orderBy('id')
            ->get();

        if ($lignesEnAttente->isEmpty()) {
            $this->info('Aucune donnée en attente dans donnees_a_traiter.');

            return self::SUCCESS;
        }

        $this->table(
            ['Type', 'Source ID', 'Enquêteur ID'],
            $lignesEnAttente->map(fn (object $ligne): array => [
                $ligne->type,
                $ligne->source_id,
                $ligne->enqueteur_id ?? 'NULL',
            ])->all()
        );
        $this->line("Total : {$lignesEnAttente->count()} ligne(s) en attente (doublons inclus).");

        if ($this->option('dry-run')) {
            $this->warn('Mode simulation : aucune donnée modifiée.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Attribuer les enquêteurs indiqués aux sources encore NULL ?')) {
            $this->warn('Opération annulée.');

            return self::SUCCESS;
        }

        $resultats = DB::transaction(function (): array {
            $lignes = DB::table('donnees_a_traiter')
                ->where('statut', 'a_traiter')
                ->select(['id', 'type', 'source_id', 'enqueteur_id'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $resultats = [
                'attribuees' => 0,
                'deja_conformes' => 0,
                'conflits' => 0,
                'invalides' => 0,
                'sources_absentes' => 0,
            ];
            $maintenant = now();

            foreach ($this->groupesParSource($lignes) as $groupe) {
                $type = (string) $groupe->first()->type;
                $tableSource = self::TABLES_SOURCES[$type] ?? null;
                $enqueteursIds = $groupe->pluck('enqueteur_id')->unique();

                if (
                    $tableSource === null
                    || $enqueteursIds->count() !== 1
                    || $enqueteursIds->first() === null
                ) {
                    $resultats['invalides']++;

                    continue;
                }

                $enqueteurId = (int) $enqueteursIds->first();
                $enqueteurValide = DB::table('users')
                    ->where('id', $enqueteurId)
                    ->where('role', 'enqueteur')
                    ->exists();

                if (! $enqueteurValide) {
                    $resultats['invalides']++;

                    continue;
                }

                $sourceId = (int) $groupe->first()->source_id;
                $source = DB::table($tableSource)
                    ->where('id', $sourceId)
                    ->lockForUpdate()
                    ->first(['id', 'enqueteur_id']);

                if ($source === null) {
                    $resultats['sources_absentes']++;

                    continue;
                }

                if ($source->enqueteur_id === null) {
                    $nombreMisAJour = DB::table($tableSource)
                        ->where('id', $sourceId)
                        ->whereNull('enqueteur_id')
                        ->update([
                            'enqueteur_id' => $enqueteurId,
                            'updated_at' => $maintenant,
                        ]);

                    if ($nombreMisAJour !== 1) {
                        $resultats['conflits']++;

                        continue;
                    }

                    $resultats['attribuees']++;
                } elseif ((int) $source->enqueteur_id === $enqueteurId) {
                    $resultats['deja_conformes']++;
                } else {
                    $resultats['conflits']++;

                    continue;
                }

                DB::table('donnees_a_traiter')
                    ->whereIn('id', $groupe->pluck('id')->all())
                    ->where('statut', 'a_traiter')
                    ->update([
                        'statut' => 'traite',
                        'traite_at' => $maintenant,
                        'updated_at' => $maintenant,
                    ]);
            }

            return $resultats;
        });

        $this->info("Sources attribuées : {$resultats['attribuees']}");
        $this->info("Sources déjà attribuées au bon enquêteur : {$resultats['deja_conformes']}");

        foreach ([
            'conflits' => 'source déjà attribuée à un autre enquêteur ou modifiée pendant le traitement',
            'invalides' => 'lignes invalides, types inconnus ou enquêteurs non valides',
            'sources_absentes' => 'sources supprimées',
        ] as $cle => $description) {
            if ($resultats[$cle] > 0) {
                $this->warn("{$resultats[$cle]} groupe(s) ignoré(s) : {$description}.");
            }
        }

        $this->info('Traitement terminé.');

        return $resultats['conflits'] + $resultats['invalides'] + $resultats['sources_absentes'] > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function groupesParSource(Collection $lignes): Collection
    {
        return $lignes->groupBy(
            fn (object $ligne): string => "{$ligne->type}:{$ligne->source_id}"
        );
    }
}