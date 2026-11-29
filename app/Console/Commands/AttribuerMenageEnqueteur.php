<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AttribuerMenageEnqueteur extends Command
{
    protected $signature = 'menages:attribuer-enqueteur
        {--dry-run : Afficher les ménages éligibles sans modifier la base de données}';

    protected $description = 'Attribuer aux ménages éligibles sans enquêteur l’unique enquêteur affecté à leur colline';

    /**
     * Les ménages sans enquêteur, avec un code, sans duplication sur une autre
     * colline, et dont la colline a exactement un enquêteur.
     */
    private function menagesEligibles(): string
    {
        return '
            SELECT m.id, m.code_menage, m.colline_id,
                (
                    SELECT cu.user_id
                    FROM colline_user cu
                    INNER JOIN users u ON u.id = cu.user_id
                    WHERE cu.colline_id = m.colline_id
                      AND u.role = \'enqueteur\'
                ) AS enqueteur_id
            FROM menages m
            WHERE m.enqueteur_id IS NULL
              AND m.code_menage IS NOT NULL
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
              AND NOT EXISTS (
                  SELECT 1
                  FROM menages d
                  WHERE d.id <> m.id
                    AND d.colline_id <> m.colline_id
                    AND d.nom_chef_menage = m.nom_chef_menage
                    AND d.prenom_chef_menage = m.prenom_chef_menage
                    AND (
                        d.date_naissance = m.date_naissance
                        OR (d.date_naissance IS NULL AND m.date_naissance IS NULL)
                    )
              )
            ORDER BY m.id
        ';
    }

    public function handle(): int
    {
        foreach (['menages', 'menage_colline', 'colline_user', 'users'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("La table « {$table} » est nécessaire pour attribuer les enquêteurs.");

                return self::FAILURE;
            }
        }

        if (! Schema::hasColumn('users', 'role')) {
            $this->error('La colonne « users.role » est nécessaire pour identifier les enquêteurs.');

            return self::FAILURE;
        }

        $eligibles = $this->menagesEligibles();
        $menages = DB::select($eligibles);

        $this->info('IDs des ménages éligibles :');

        if ($menages === []) {
            $this->warn('Aucun ménage éligible.');

            return self::SUCCESS;
        }

        foreach ($menages as $menage) {
            $this->line('- Ménage ID : '.$menage->id);
        }

        $this->info('Total des ménages éligibles : '.count($menages));

        $this->info('Ménages éligibles et enquêteur affecté à leur colline :');
        $this->table(
            ['ID ménage', 'Code ménage', 'ID colline', 'ID enquêteur'],
            array_map(
                fn (object $menage): array => [
                    $menage->id,
                    $menage->code_menage,
                    $menage->colline_id,
                    $menage->enqueteur_id,
                ],
                $menages
            )
        );
        $this->line('Total : '.count($menages).' ménage(s)');

        if ($this->option('dry-run')) {
            $this->warn('Mode simulation : aucune donnée modifiée.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Attribuer l’enquêteur à ces ménages ?')) {
            $this->warn('Opération annulée.');

            return self::SUCCESS;
        }

        $nombreMisAJour = DB::transaction(function () use ($eligibles, $menages): int {
            $menagesActuels = DB::select($eligibles);
            $menagesActuelsParId = [];
            foreach ($menagesActuels as $menageActuel) {
                $menagesActuelsParId[(int) $menageActuel->id] = (int) $menageActuel->enqueteur_id;
            }

            $nombreMisAJour = 0;
            foreach ($menages as $menage) {
                $menageId = (int) $menage->id;
                $enqueteurId = (int) $menage->enqueteur_id;

                if (($menagesActuelsParId[$menageId] ?? null) !== $enqueteurId) {
                    continue;
                }

                $nombreMisAJour += DB::table('menages')
                    ->where('id', $menageId)
                    ->whereNull('enqueteur_id')
                    ->update(['enqueteur_id' => $enqueteurId]);
            }

            return $nombreMisAJour;
        });

        $nombreIgnore = count($menages) - $nombreMisAJour;
        if ($nombreIgnore > 0) {
            $this->warn("{$nombreIgnore} ménage(s) ont été ignorés car ils ne remplissaient plus les conditions.");
        }

        $this->info("Terminé : {$nombreMisAJour} ménage(s) mis à jour.");

        return self::SUCCESS;
    }
}
