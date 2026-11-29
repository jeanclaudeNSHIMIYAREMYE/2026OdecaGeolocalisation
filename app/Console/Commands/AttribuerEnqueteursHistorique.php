<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AttribuerEnqueteursHistorique extends Command
{
    protected $signature = 'enqueteurs:attribuer-historique
        {--dry-run : Afficher les lignes candidates sans modifier la base de données}';

    protected $description = 'Attribuer l’enquêteur du ménage aux parcelles et réponses antérieures à sa duplication sur une autre colline';

    /**
     * Retourne les enregistrements sans enquêteur créés avant la première
     * affectation du ménage à une colline autre que sa colline principale.
     */
    private function candidats(string $table): Collection
    {
        $premieresDuplications = DB::table('menage_colline as mc')
            ->join('menages as principal', 'principal.id', '=', 'mc.menage_id')
            ->whereColumn('mc.colline_id', '<>', 'principal.colline_id')
            ->whereNotNull('mc.created_at')
            ->select('mc.menage_id')
            ->selectRaw('MIN(mc.created_at) AS premiere_duplication')
            ->groupBy('mc.menage_id');

        return DB::table("{$table} as e")
            ->join('menages as m', 'm.id', '=', 'e.menage_id')
            ->joinSub($premieresDuplications, 'premiere', function (JoinClause $join): void {
                $join->on('premiere.menage_id', '=', 'm.id');
            })
            ->whereNull('e.enqueteur_id')
            ->whereNotNull('m.enqueteur_id')
            ->whereNotNull('e.created_at')
            ->whereColumn('e.created_at', '<', 'premiere.premiere_duplication')
            ->select([
                'e.id as enregistrement_id',
                'e.menage_id',
                'e.created_at as date_enregistrement',
                'premiere.premiere_duplication',
                'm.enqueteur_id',
            ])
            ->orderBy('e.menage_id')
            ->orderBy('e.id')
            ->get();
    }

    public function handle(): int
    {
        $colonnesNecessaires = [
            'menages' => ['id', 'colline_id', 'enqueteur_id'],
            'menage_colline' => ['menage_id', 'colline_id', 'created_at'],
            'parcelles' => ['id', 'menage_id', 'enqueteur_id', 'created_at'],
            'reponses_questionnaire' => ['id', 'menage_id', 'enqueteur_id', 'created_at'],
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

        $candidatsParTable = [
            'parcelles' => $this->candidats('parcelles'),
            'reponses_questionnaire' => $this->candidats('reponses_questionnaire'),
        ];
        $totalCandidats = $candidatsParTable['parcelles']->count()
            + $candidatsParTable['reponses_questionnaire']->count();

        if ($totalCandidats === 0) {
            $this->info('Aucune parcelle ou réponse antérieure à une duplication ne nécessite une affectation.');

            return self::SUCCESS;
        }

        foreach ($candidatsParTable as $table => $candidats) {
            $this->info("{$table} : {$candidats->count()} enregistrement(s) candidat(s)");

            if ($candidats->isNotEmpty()) {
                $this->table(
                    ['ID enregistrement', 'ID ménage', 'Créé le', 'Première duplication', 'ID enquêteur à affecter'],
                    $candidats->map(fn (object $candidat): array => [
                        $candidat->enregistrement_id,
                        $candidat->menage_id,
                        $candidat->date_enregistrement,
                        $candidat->premiere_duplication,
                        $candidat->enqueteur_id,
                    ])->all()
                );
            }
        }

        $this->line("Total : {$totalCandidats} enregistrement(s) candidat(s)");

        if ($this->option('dry-run')) {
            $this->warn('Mode simulation : aucune donnée modifiée.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Attribuer l’enquêteur du ménage aux enregistrements affichés ?')) {
            $this->warn('Opération annulée.');

            return self::SUCCESS;
        }

        $resultats = DB::transaction(function () use ($candidatsParTable): array {
            $misAJour = [];
            $ignores = [];

            foreach ($candidatsParTable as $table => $candidats) {
                $actuelsParId = $this->candidats($table)->keyBy('enregistrement_id');
                $misAJour[$table] = 0;
                $ignores[$table] = 0;

                foreach ($candidats as $candidat) {
                    $actuel = $actuelsParId->get($candidat->enregistrement_id);

                    if (
                        $actuel === null
                        || (int) $actuel->enqueteur_id !== (int) $candidat->enqueteur_id
                        || $actuel->premiere_duplication !== $candidat->premiere_duplication
                        || $actuel->date_enregistrement !== $candidat->date_enregistrement
                    ) {
                        $ignores[$table]++;

                        continue;
                    }

                    $nombreMisAJour = DB::table($table)
                        ->where('id', $candidat->enregistrement_id)
                        ->where('menage_id', $candidat->menage_id)
                        ->whereNull('enqueteur_id')
                        ->where('created_at', '<', $candidat->premiere_duplication)
                        ->update(['enqueteur_id' => $candidat->enqueteur_id]);

                    $misAJour[$table] += $nombreMisAJour;
                    if ($nombreMisAJour === 0) {
                        $ignores[$table]++;
                    }
                }
            }

            return ['mis_a_jour' => $misAJour, 'ignores' => $ignores];
        });

        foreach ($resultats['mis_a_jour'] as $table => $nombre) {
            $this->info("{$table} : {$nombre} enregistrement(s) mis à jour.");

            if ($resultats['ignores'][$table] > 0) {
                $this->warn("{$table} : {$resultats['ignores'][$table]} enregistrement(s) ignoré(s), car leur état a changé.");
            }
        }

        $this->info('Terminé.');

        return self::SUCCESS;
    }
}
