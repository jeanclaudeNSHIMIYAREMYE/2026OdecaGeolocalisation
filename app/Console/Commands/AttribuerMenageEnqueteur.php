<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AttribuerMenageEnqueteur extends Command
{
    protected $signature = 'menages:attribuer-enqueteur
        {--dry-run : Afficher les ménages éligibles sans modifier la base de données}';

    protected $description = 'Attribuer aux ménages éligibles sans enquêteur l’unique enquêteur affecté à leur colline';

    /**
     * Les ménages qui ont des noms de chef renseignés, ne sont pas dupliqués
     * sur une autre colline, et dont la colline a exactement un enquêteur.
     */
    private function menagesEligibles(): string
    {
        return '
            SELECT m.id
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
         // Afficher les IDs des ménages éligibles
        $idsEligibles = DB::select($eligibles);

        $this->info('IDs des ménages éligibles :');

        if (count($idsEligibles) === 0) {
            $this->warn('Aucun ménage éligible.');
        } else {
            foreach ($idsEligibles as $menage) {
                $this->line('- Ménage ID : ' . $menage->id);
            }

            $this->info('Total des ménages éligibles : ' . count($idsEligibles));
        }

        $menages = DB::select("
            SELECT m.id, m.code_menage, m.colline_id,
                (
                    SELECT cu.user_id
                    FROM colline_user cu
                    INNER JOIN users u ON u.id = cu.user_id
                    WHERE cu.colline_id = m.colline_id
                      AND u.role = 'enqueteur'
                ) AS enqueteur_id
            FROM menages m
            WHERE m.id IN ({$eligibles})
            ORDER BY m.id
        ");

        if ($menages === []) {
            $this->warn('Aucun ménage sans enquêteur ne remplit les conditions.');

            return self::SUCCESS;
        }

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
        $this->line('Total : ' . count($menages) . ' ménage(s)');

        if ($this->option('dry-run')) {
            $this->warn('Mode simulation : aucune donnée modifiée.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Attribuer l’enquêteur à ces ménages ?')) {
            $this->warn('Opération annulée.');

            return self::SUCCESS;
        }

        $nombreAttendu = count($menages);
        $nombreMisAJour = DB::transaction(function () use ($eligibles): int {
            return DB::update("
                UPDATE menages
                SET enqueteur_id = (
                    SELECT cu.user_id
                    FROM colline_user cu
                    INNER JOIN users u ON u.id = cu.user_id
                    WHERE cu.colline_id = menages.colline_id
                      AND u.role = 'enqueteur'
                )
                WHERE enqueteur_id IS NULL
                  AND id IN ({$eligibles})
            ");
        });

        if ($nombreMisAJour !== $nombreAttendu) {
            throw new RuntimeException(
                "Contrôle échoué : {$nombreAttendu} ménage(s) attendu(s), {$nombreMisAJour} mis à jour."
            );
        }

        $this->info("Terminé : {$nombreMisAJour} ménage(s) mis à jour.");

        return self::SUCCESS;
    }
}