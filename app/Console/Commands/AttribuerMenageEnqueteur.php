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
        $this->line('Total : '.count($menages).' ménage(s)');

        if ($this->option('dry-run')) {
            $this->warn('Mode simulation : aucune donnée modifiée.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Attribuer l’enquêteur à ces ménages ?')) {
            $this->warn('Opération annulée.');

            return self::SUCCESS;
        }

        $nombreAttendu = count($menages);
        $nombreMisAJour = DB::transaction(function () use ($eligibles, $nombreAttendu): int {
            $menagesActuels = DB::select("
                SELECT m.id,
                    (
                        SELECT cu.user_id
                        FROM colline_user cu
                        INNER JOIN users u ON u.id = cu.user_id
                        WHERE cu.colline_id = m.colline_id
                          AND u.role = 'enqueteur'
                    ) AS enqueteur_id
                FROM menages m
                WHERE m.id IN ({$eligibles})
            ");

            if (count($menagesActuels) !== $nombreAttendu) {
                throw new RuntimeException(
                    'Les ménages éligibles ont changé depuis leur affichage. Aucune mise à jour effectuée.'
                );
            }

            $nombreMisAJour = 0;
            foreach ($menagesActuels as $menage) {
                $nombreMisAJour += DB::table('menages')
                    ->where('id', $menage->id)
                    ->whereNull('enqueteur_id')
                    ->update(['enqueteur_id' => $menage->enqueteur_id]);
            }

            if ($nombreMisAJour !== $nombreAttendu) {
                throw new RuntimeException(
                    "Contrôle échoué : {$nombreAttendu} ménage(s) attendu(s), {$nombreMisAJour} mis à jour."
                );
            }

            return $nombreMisAJour;
        });

        $this->info("Terminé : {$nombreMisAJour} ménage(s) mis à jour.");

        return self::SUCCESS;
    }
}
