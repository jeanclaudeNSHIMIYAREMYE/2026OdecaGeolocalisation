<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SupprimerSecteursCibles extends Command
{
    protected $signature = 'geo:supprimer-secteurs-cibles
        {--execute : Exécuter la suppression après confirmation (par défaut : simulation)}';

    protected $description = 'Supprimer Butanyerera et les communes Muyinga et Butihinda de Buhumuza, sans supprimer de ménages';

    public function handle(): int
    {
        foreach ([
            'provinces',
            'communes',
            'zones',
            'collines',
            'menages',
            'menage_colline',
            'users',
            'colline_user',
            'commune_user',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("La table « {$table} » est nécessaire pour vérifier la suppression.");

                return self::FAILURE;
            }
        }

        $provinceIds = $this->idsByName('provinces', 'butanyerera');
        if ($provinceIds === null) {
            $this->error('Plusieurs provinces portent le nom Butanyerera. Suppression annulée pour éviter une cible ambiguë.');

            return self::FAILURE;
        }

        if ($provinceIds === []) {
            $this->warn('Province Butanyerera introuvable : elle sera ignorée.');
        }

        $buhumuzaIds = $this->idsByName('provinces', 'buhumuza');
        if ($buhumuzaIds === null) {
            $this->error('Plusieurs provinces portent le nom Buhumuza. Suppression annulée pour éviter une cible ambiguë.');

            return self::FAILURE;
        }

        $communeIds = [];
        if (count($buhumuzaIds) === 1) {
            foreach (['muyinga', 'butihinda'] as $nomCommune) {
                $ids = DB::table('communes')
                    ->where('province_id', $buhumuzaIds[0])
                    ->whereRaw('LOWER(nom) = ?', [$nomCommune])
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                if (count($ids) !== 1) {
                    $this->error("La commune {$nomCommune} de Buhumuza est absente ou ambiguë. Aucune donnée ne sera supprimée.");

                    return self::FAILURE;
                }

                $communeIds[] = $ids[0];
            }
        } else {
            $this->warn('Province Buhumuza introuvable : les communes Muyinga et Butihinda seront ignorées.');
        }

        if ($provinceIds === [] && $communeIds === []) {
            $this->warn('Aucune cible trouvée ; aucune donnée modifiée.');

            return self::SUCCESS;
        }

        $plan = $this->plan($provinceIds, $communeIds);

        $this->table(
            ['Données concernées', 'Nombre'],
            [
                ['Provinces', $plan['provinces']],
                ['Communes', $plan['communes']],
                ['Zones', $plan['zones']],
                ['Collines', $plan['collines']],
                ['Ménages liés (protégés)', $plan['menages']],
                ['Utilisateurs dont province_id/commune_id seront vidés', $plan['utilisateurs']],
                ['Affectations enquêteur-colline supprimées', $plan['affectations_collines']],
                ['Affectations superviseur-commune supprimées', $plan['affectations_communes']],
            ]
        );

        if ($plan['menages'] > 0) {
            $this->error('Suppression bloquée : des ménages sont liés à ces territoires. Aucun ménage ni territoire ne sera supprimé.');

            return self::FAILURE;
        }

        if (! $this->option('execute')) {
            $this->warn('Simulation uniquement : aucune donnée modifiée. Relancez avec --execute pour demander la suppression.');

            return self::SUCCESS;
        }

        $this->warn('Les utilisateurs seront conservés, mais leurs rattachements territoriaux et affectations liés aux cibles seront supprimés.');

        if (! $this->confirm('Confirmer la suppression des territoires listés et de leurs affectations ?')) {
            $this->warn('Opération annulée. Aucune donnée modifiée.');

            return self::SUCCESS;
        }

        try {
            $resultat = DB::transaction(function () use ($provinceIds, $communeIds): array {
                $planActuel = $this->plan($provinceIds, $communeIds);
                if ($planActuel['menages'] > 0) {
                    return ['menages' => $planActuel['menages']];
                }

                DB::table('communes')
                    ->whereIn('id', $this->communeIdsComplets($provinceIds, $communeIds))
                    ->delete();

                DB::table('provinces')->whereIn('id', $provinceIds)->delete();

                return ['menages' => 0];
            });
        } catch (QueryException) {
            $this->error('La base de données a refusé la suppression. La transaction a été annulée ; vérifiez les relations et réessayez.');

            return self::FAILURE;
        }

        if ($resultat['menages'] > 0) {
            $this->error("Suppression bloquée : {$resultat['menages']} ménage(s) sont maintenant liés à ces territoires. Aucune donnée n'a été supprimée.");

            return self::FAILURE;
        }

        $this->info('Suppression terminée. Les ménages n’ont pas été supprimés.');

        return self::SUCCESS;
    }

    private function idsByName(string $table, string $name): ?array
    {
        $ids = DB::table($table)
            ->whereRaw('LOWER(nom) = ?', [$name])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return count($ids) > 1 ? null : $ids;
    }

    private function communeIdsComplets(array $provinceIds, array $communeIds): array
    {
        return DB::table('communes')
            ->whereIn('province_id', $provinceIds)
            ->pluck('id')
            ->merge($communeIds)
            ->unique()
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function plan(array $provinceIds, array $communeIds): array
    {
        $communeIdsComplets = $this->communeIdsComplets($provinceIds, $communeIds);
        $zoneIds = DB::table('zones')
            ->whereIn('commune_id', $communeIdsComplets)
            ->pluck('id');
        $collineIds = DB::table('collines')
            ->whereIn('zone_id', $zoneIds)
            ->pluck('id');

        $menageIds = DB::table('menages')
            ->whereIn('colline_id', $collineIds)
            ->pluck('id')
            ->merge(
                DB::table('menage_colline')
                    ->whereIn('colline_id', $collineIds)
                    ->pluck('menage_id')
            )
            ->unique();

        $utilisateursQuery = DB::table('users');
        if ($provinceIds !== [] || $communeIdsComplets !== []) {
            $utilisateursQuery->where(function ($query) use ($provinceIds, $communeIdsComplets): void {
                if ($provinceIds !== []) {
                    $query->whereIn('province_id', $provinceIds);
                }

                if ($communeIdsComplets !== []) {
                    $method = $provinceIds === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}('commune_id', $communeIdsComplets);
                }
            });
        }

        return [
            'provinces' => count($provinceIds),
            'communes' => count($communeIdsComplets),
            'zones' => $zoneIds->count(),
            'collines' => $collineIds->count(),
            'menages' => $menageIds->count(),
            'utilisateurs' => $utilisateursQuery->count(),
            'affectations_collines' => DB::table('colline_user')->whereIn('colline_id', $collineIds)->count(),
            'affectations_communes' => DB::table('commune_user')->whereIn('commune_id', $communeIdsComplets)->count(),
        ];
    }
}
