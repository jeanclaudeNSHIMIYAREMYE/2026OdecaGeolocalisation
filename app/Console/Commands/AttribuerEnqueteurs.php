<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AttribuerEnqueteurs extends Command
{
    protected $signature = 'enqueteurs:attribuer
        {--dry-run : Afficher l\'état et compter sans modifier les données}
        {--reponses=reponses_questionnaire : Nom de la table des réponses}';

    protected $description = 'Vérifie les enquêteurs déjà renseignés (NOT NULL), puis attribue enqueteur_id uniquement aux lignes NULL des parcelles et réponses dont le ménage respecte les conditions';

    /**
     * Ménages éligibles. Conditions :
     * 1. le ménage a un enquêteur qui est affecté à sa colline
     * 2. nom et prénom du chef de ménage renseignés (pour vérifier le doublon)
     * 3. aucune colline autre que la colline principale n'est liée dans menage_colline
     * 4. cette colline a exactement un utilisateur ayant le rôle enqueteur
     * 5. le ménage n'est pas dupliqué sur une autre colline
     *    (mêmes nom, prénom et date de naissance)
     */
    private function menagesEligibles(): string
    {
        return '
            SELECT
                m.id,
                m.code_menage,
                m.statut,
                m.colline_id,
                m.enqueteur_id
            FROM menages m
            WHERE m.enqueteur_id IS NOT NULL
              AND m.nom_chef_menage IS NOT NULL
              AND m.prenom_chef_menage IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM menage_colline mc
                  WHERE mc.menage_id = m.id
                    AND mc.colline_id <> m.colline_id
              )
              AND (
                  SELECT COUNT(DISTINCT cu.user_id)
                  FROM colline_user cu
                  INNER JOIN users u ON u.id = cu.user_id
                  WHERE cu.colline_id = m.colline_id
                    AND u.role = \'enqueteur\'
              ) = 1
              AND EXISTS (
                  SELECT 1
                  FROM colline_user cu
                  INNER JOIN users u ON u.id = cu.user_id
                  WHERE cu.colline_id = m.colline_id
                    AND cu.user_id = m.enqueteur_id
                    AND u.role = \'enqueteur\'
              )
              AND NOT EXISTS (
                  SELECT 1 FROM menages d
                  WHERE d.id <> m.id
                    AND d.colline_id <> m.colline_id
                    AND d.nom_chef_menage = m.nom_chef_menage
                    AND d.prenom_chef_menage = m.prenom_chef_menage
                    AND (
                        d.date_naissance = m.date_naissance
                        OR (d.date_naissance IS NULL AND m.date_naissance IS NULL)
                    )
              )
        ';
    }

    /** Total / avec enquêteur (NOT NULL) / sans enquêteur (NULL) */
    private function etat(string $table): array
    {
        $total = DB::table($table)->count();
        $avec = DB::table($table)->whereNotNull('enqueteur_id')->count();

        return ['total' => $total, 'avec' => $avec, 'sans' => $total - $avec];
    }

    private function afficherEtat(string $titre, array $tables): array
    {
        $this->info($titre);
        $etats = [];
        foreach ($tables as $table) {
            $etats[$table] = $this->etat($table);
            $e = $etats[$table];
            $this->line(sprintf(
                '  - %s : total %d | avec enquêteur (NOT NULL) %d | sans enquêteur (NULL) %d',
                $table, $e['total'], $e['avec'], $e['sans']
            ));
        }

        return $etats;
    }

    public function handle(): int
    {
        $tables = ['parcelles', $this->option('reponses')];
        $tablesNecessaires = ['menage_colline', 'colline_user'];

        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("La table « {$table} » n'existe pas. Utilisez --reponses=nom_de_table si besoin.");

                return self::FAILURE;
            }
        }

        foreach ($tablesNecessaires as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("La table « {$table} » est nécessaire pour vérifier les affectations.");

                return self::FAILURE;
            }
        }

        $eligibles = $this->menagesEligibles();
        $eligiblesIds = 'SELECT eligible.id FROM (' . $eligibles . ') AS eligible';

        // Afficher les IDs des ménages éligibles
        $idsEligibles = DB::select($eligibles);

        /*  $this->info('IDs des ménages éligibles :');

       if (count($idsEligibles) === 0) {
            $this->warn('Aucun ménage éligible.');
        } else {
            foreach ($idsEligibles as $menage) {
                $this->line('- Ménage ID : ' . $menage->id);
            }

            $this->info('Total des ménages éligibles : ' . count($idsEligibles));
        } */

        /* $this->table(
            ['ID ménage', 'Code ménage', 'Statut', 'ID colline', 'ID enquêteur'],
            array_map(
                fn (object $menage): array => [
                    $menage->id,
                    $menage->code_menage,
                    $menage->statut,
                    $menage->colline_id,
                    $menage->enqueteur_id,
                ],
                $idsEligibles
            )
        ); */

        // 1. État actuel : lignes déjà renseignées (NOT NULL) et lignes NULL
        $avant = $this->afficherEtat('État actuel (avant mise à jour) :', $tables);

        // 2. Lignes NULL qui seraient mises à jour
        $this->info('Détails des lignes NULL appartenant aux ménages éligibles :');

        foreach ($tables as $table) {

            $lignes = DB::table($table)
                ->whereNull('enqueteur_id')
                ->whereRaw("menage_id IN ({$eligiblesIds})")
                ->select('id', 'menage_id', 'enqueteur_id')
                ->get();

            $this->newLine();
            $this->info("Table : {$table}");

            if ($lignes->isEmpty()) {
                $this->warn('Aucune ligne NULL appartenant à un ménage éligible.');
                continue;
            }

            /* $this->table(
                ['ID ligne', 'ID ménage', 'Enquêteur actuel'],
                $lignes->map(function ($ligne) {
                    return [
                        $ligne->id,
                        $ligne->menage_id,
                        $ligne->enqueteur_id ?? 'NULL'
                    ];
                })->toArray()
            ); */

            $this->info('Total : ' . $lignes->count() . ' ligne(s)');
        }

        if ($this->option('dry-run')) {
            $this->warn('Mode simulation : aucune donnée modifiée.');

            return self::SUCCESS;
        }

        $this->warn('Les lignes déjà renseignées (NOT NULL) ne seront jamais modifiées.');
        if (! $this->confirm('Lancer la mise à jour ? (pensez à sauvegarder la base)')) {
            $this->warn('Opération annulée.');

            return self::SUCCESS;
        }

        // 3. Mise à jour : uniquement les lignes NULL, avec contrôle de sécurité
        DB::transaction(function () use ($tables, $eligiblesIds) {
            foreach ($tables as $table) {
                $ids = DB::table($table)
                    ->whereNull('enqueteur_id')
                    ->whereRaw("menage_id IN ({$eligiblesIds})")
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');

                $lignes = 0;
                foreach ($ids->chunk(500) as $lot) {
                    $lignes += DB::table($table)
                        ->whereIn('id', $lot)
                        ->whereNull('enqueteur_id')
                        ->update([
                            'enqueteur_id' => DB::raw(
                                "(SELECT m.enqueteur_id FROM menages m WHERE m.id = {$table}.menage_id)"
                            ),
                        ]);

                    $restantes = DB::table($table)
                        ->whereIn('id', $lot)
                        ->whereNull('enqueteur_id')
                        ->count();

                    if ($restantes > 0) {
                        throw new RuntimeException(
                            "Contrôle échoué sur {$table} : {$restantes} ligne(s) ciblée(s) restent sans enquêteur. Annulation."
                        );
                    }
                }

                $this->info("{$table} : {$lignes} ligne(s) mise(s) à jour.");
            }
        });

        // 4. État final
        $this->afficherEtat('État final (après mise à jour) :', $tables);
        $this->info('Terminé.');

        return self::SUCCESS;
    }
}