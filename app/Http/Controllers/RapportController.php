<?php

namespace App\Http\Controllers;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Menage;
use App\Models\Parcelle;
use App\Models\Province;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class RapportController extends Controller
{
    /**
     * Catégorie d'altitude pour la représentation visuelle (couleur) des
     * exports KML/GeoJSON — permet de repérer en un coup d'œil les
     * plantations de plaine/colline par rapport à celles en moyenne/haute
     * montagne. Seuils indicatifs pour le relief burundais (café cultivé
     * typiquement entre ~1200 et ~2000 m).
     */
    private function categorieAltitude(?float $altitude): array
    {
        if ($altitude === null) {
            return ['id' => 'altitude-inconnue', 'label' => 'Altitude non mesurée', 'hex' => '95a5a6'];
        }

        return match (true) {
            $altitude < 1400 => ['id' => 'altitude-basse', 'label' => 'Basse altitude (< 1400 m)', 'hex' => '2ecc71'],
            $altitude < 1700 => ['id' => 'altitude-moyenne', 'label' => 'Altitude moyenne (1400–1700 m)', 'hex' => 'f1c40f'],
            $altitude < 2000 => ['id' => 'altitude-haute', 'label' => 'Haute altitude (1700–2000 m)', 'hex' => 'e67e22'],
            default => ['id' => 'altitude-montagne', 'label' => 'Très haute altitude / montagne (≥ 2000 m)', 'hex' => '8b4513'],
        };
    }

    /** Convertit un hex 'RRGGBB' en couleur KML 'aabbggrr' (ordre inversé). */
    private function couleurKml(string $hexRrggbb, string $alphaHex = 'ff'): string
    {
        $rr = substr($hexRrggbb, 0, 2);
        $gg = substr($hexRrggbb, 2, 2);
        $bb = substr($hexRrggbb, 4, 2);

        return strtolower($alphaHex . $bb . $gg . $rr);
    }

    /**
     * Décode un polygone, même s'il a été encodé deux fois (chaîne JSON
     * contenant elle-même le tableau JSON). Retourne un tableau ou null.
     */
    private function normaliserPolygone(mixed $valeur): ?array
    {
        for ($i = 0; $i < 3 && is_string($valeur); $i++) {
            $valeur = json_decode($valeur, true);
        }

        return is_array($valeur) ? $valeur : null;
    }

    /** Polygone d'une parcelle, normalisé (gère le double encodage). */
    private function polygoneDe(Parcelle $parcelle): ?array
    {
        return $this->normaliserPolygone($parcelle->polygone);
    }

    /**
     * Géométrie GeoJSON d'une parcelle : Polygon si un polygone a été
     * capturé (>= 3 sommets), sinon Point. L'altitude est incluse par
     * sommet quand elle est disponible (polygone) ou via la colonne
     * altitude (point).
     */
    private function geometrieParcelle(Parcelle $parcelle): array
    {
        $polygone = $this->polygoneDe($parcelle); // array de ["latitude" => .., "longitude" => .., "altitude" => ..?] ou null

        if (is_array($polygone) && count($polygone) >= 3) {
            $coordonnees = array_values(array_map(function ($sommet) {
                return array_values(array_filter([
                    (float) $sommet['longitude'],
                    (float) $sommet['latitude'],
                    isset($sommet['altitude']) && $sommet['altitude'] !== null
                        ? (float) $sommet['altitude']
                        : null,
                ], fn($v) => $v !== null));
            }, $polygone));

            if ($coordonnees[0] !== end($coordonnees)) {
                $coordonnees[] = $coordonnees[0];
            }

            return ['type' => 'Polygon', 'coordinates' => [$coordonnees]];
        }

        return [
            'type' => 'Point',
            'coordinates' => array_values(array_filter([
                (float) $parcelle->longitude,
                (float) $parcelle->latitude,
                $parcelle->altitude !== null ? (float) $parcelle->altitude : null,
            ], fn($v) => $v !== null)),
        ];
    }

    /**
     * Altitude "représentative" d'une parcelle, pour affichage tabulaire
     * (CSV/XLSX/PDF) et pour la propriété GeoJSON `altitude` : la valeur
     * de la colonne pour une parcelle ponctuelle, ou la moyenne des
     * altitudes des sommets pour un polygone (si au moins un sommet en a
     * une — les anciens polygones capturés avant l'ajout de l'altitude
     * côté mobile n'en ont aucune, auquel cas on renvoie null).
     */
    private function altitudeParcelle(Parcelle $parcelle): ?float
    {
        $polygone = $this->polygoneDe($parcelle);

        if (is_array($polygone) && count($polygone) >= 3) {
            $altitudes = array_values(array_filter(
                array_map(
                    fn($s) => isset($s['altitude']) && $s['altitude'] !== null ? (float) $s['altitude'] : null,
                    $polygone
                ),
                fn($v) => $v !== null
            ));

            if (count($altitudes) > 0) {
                return array_sum($altitudes) / count($altitudes);
            }

            return $parcelle->altitude !== null ? (float) $parcelle->altitude : null;
        }

        return $parcelle->altitude !== null ? (float) $parcelle->altitude : null;
    }

    /**
     * Résout le superviseur affecté à chaque colline.
     * Priorité : superviseur communal affecté à la colline, superviseur
     * communal couvrant la commune, puis superviseur provincial et national.
     */
    private function superviseursParColline(?array $collineIds = null): array
    {
        $collines = Colline::query()
            ->with('zone.commune')
            ->when($collineIds !== null, fn ($query) => $query->whereIn('id', $collineIds))
            ->get(['id', 'zone_id'])
            ->keyBy('id');

        $superviseurs = User::query()
            ->whereIn('role', [
                'superviseur_national',
                'superviseur_provincial',
                'superviseur_communal',
            ])
            ->with(['collines:id', 'communes:id'])
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'province_id']);

        $resultat = [];

        foreach ($collines as $colline) {
            $communeId = $colline->zone?->commune?->id;
            $provinceId = $colline->zone?->commune?->province_id;

            $superviseur = $superviseurs->first(function (User $user) use ($colline, $communeId) {
                return $user->role === 'superviseur_communal'
                    && ($user->collines->contains('id', $colline->id)
                        || ($communeId && $user->communes->contains('id', $communeId)));
            });

            $superviseur ??= $superviseurs->first(
                fn (User $user) => $user->role === 'superviseur_provincial'
                    && $provinceId
                    && (int) $user->province_id === (int) $provinceId
            );

            $superviseur ??= $superviseurs->first(
                fn (User $user) => $user->role === 'superviseur_national'
            );

            $resultat[$colline->id] = $superviseur
                ? ['id' => $superviseur->id, 'name' => $superviseur->name]
                : ['id' => null, 'name' => 'Non affecté'];
        }

        return $resultat;
    }

    private function enqueteurUniqueParCollineQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('colline_user')
            ->join('users as affectation_enqueteurs', 'affectation_enqueteurs.id', '=', 'colline_user.user_id')
            ->where('affectation_enqueteurs.role', 'enqueteur')
            ->select('colline_user.colline_id')
            ->selectRaw('MIN(affectation_enqueteurs.id) as enqueteur_id')
            ->groupBy('colline_user.colline_id')
            ->havingRaw('COUNT(DISTINCT affectation_enqueteurs.id) = 1');
    }

    /**
     * Retourne les collines accessibles au compte connecté.
     * - Admin / superviseur national : null (périmètre national).
     * - Superviseur provincial : collines de sa province.
     * - Superviseur communal : intersection entre ses collines autorisées
     *   et les collines des communes qui lui sont attribuées.
     * - Tout autre rôle : tableau vide (aucune donnée de rapport).
     */
    private function collinesIdsVisiblesPour(User $utilisateur): ?array
    {
        if (in_array($utilisateur->role, ['admin', 'administrateur', 'superviseur_national'], true)) {
            return null;
        }

        if ($utilisateur->role === 'superviseur_provincial') {
            if (! $utilisateur->province_id) {
                return [];
            }

            return Colline::query()
                ->whereHas('zone.commune', fn ($q) => $q->where('province_id', $utilisateur->province_id))
                ->pluck('collines.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($utilisateur->role === 'superviseur_communal') {
            $communeIds = collect($utilisateur->communesIds())->map(fn ($id) => (int) $id)->unique()->values();
            $collinesAutorisees = collect($utilisateur->collinesIdsAutorisees())->map(fn ($id) => (int) $id)->unique()->values();

            if ($communeIds->isEmpty() || $collinesAutorisees->isEmpty()) {
                return [];
            }

            return Colline::query()
                ->whereIn('collines.id', $collinesAutorisees)
                ->whereHas('zone', fn ($q) => $q->whereIn('commune_id', $communeIds))
                ->pluck('collines.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return [];
    }

    /**
     * Retourne les enquêteurs confirmés directement rattachés au superviseur
     * connecté et affectés à au moins une colline de son périmètre.
     * null signifie qu'il n'y a pas de restriction (administration nationale).
     */
    private function enqueteurIdsVisiblesPour(User $utilisateur, ?array $collineIds = null): ?array
    {
        if (in_array($utilisateur->role, ['admin', 'administrateur', 'superviseur_national'], true)) {
            return null;
        }

        if (! in_array($utilisateur->role, ['superviseur_provincial', 'superviseur_communal'], true)) {
            return [];
        }

        $collineIds ??= $this->collinesIdsVisiblesPour($utilisateur);
        if (empty($collineIds)) {
            return [];
        }

        return User::query()
            ->where('role', 'enqueteur')
            ->where('superviseur_id', $utilisateur->id)
            ->whereNotNull('affectation_confirmee_at')
            ->whereHas('collines', fn ($q) => $q->whereIn('collines.id', $collineIds))
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Construit la requête des parcelles géolocalisées selon les filtres
     * du module Rapports : province, enquêteur + intervalle de dates
     * (date de géolocalisation = date de création de la parcelle, faute
     * d'un champ dédié dans le schéma actuel), ou recherche d'un ménage
     * précis (code ou nom du chef de ménage).
     *
     * Le périmètre du compte connecté est appliqué explicitement ci-dessous :
     * un superviseur ne peut consulter que les parcelles de ses enquêteurs
     * confirmés et de ses collines autorisées. Les filtres de la requête
     * s'ajoutent à ce périmètre sans jamais pouvoir l'élargir.
     */
    private function parcellesFiltrees(Request $request)
    {
        $filtres = $request->only(['province_id', 'commune_id', 'zone_id', 'colline_id', 'enqueteur_id', 'date_debut', 'date_fin', 'menage']);

        $utilisateur = $request->user();
        $collineIdsVisibles = $utilisateur
            ? $this->collinesIdsVisiblesPour($utilisateur)
            : [];
        $enqueteurIdsVisibles = $utilisateur
            ? $this->enqueteurIdsVisiblesPour($utilisateur, $collineIdsVisibles)
            : [];

        $requete = Parcelle::query()
            ->select([
                'id',
                'menage_id',
                'enqueteur_id',
                'nombre_pieds',
                'annee_mise_en_place',
                'etat_verger',
                'latitude',
                'longitude',
                'altitude',
                'polygone',
                'mode_positionnement',
                'mode_acquisition',
                'type',
                'created_at',
            ])
            ->where(function ($q) {
                $q->whereNotNull('latitude')->whereNotNull('longitude')
                    ->orWhereNotNull('polygone');
            })
            ->with([
                'menage:id,code_menage,type_menage,source,nom_chef_menage,prenom_chef_menage,cni,telephone,colline_id,enqueteur_id',
                'menage.colline:id,nom,zone_id',
                'menage.colline.zone:id,nom,commune_id',
                'menage.colline.zone.commune:id,nom,province_id',
                'menage.colline.zone.commune.province:id,nom',
                'menage.enqueteur:id,name',
                'enqueteur:id,name',
            ])
            ->when($filtres['colline_id'] ?? null, fn($q, $v) => $q->whereHas(
                'menage',
                fn($q) => $q->where('colline_id', $v)
            ))
            ->when($filtres['zone_id'] ?? null, fn($q, $v) => $q->whereHas(
                'menage.colline',
                fn($q) => $q->where('zone_id', $v)
            ))
            ->when($filtres['commune_id'] ?? null, fn($q, $v) => $q->whereHas(
                'menage.colline.zone',
                fn($q) => $q->where('commune_id', $v)
            ))
            ->when($filtres['province_id'] ?? null, fn($q, $v) => $q->whereHas(
                'menage.colline.zone.commune',
                fn($q) => $q->where('province_id', $v)
            ))
            ->when($filtres['enqueteur_id'] ?? null, function ($query, $enqueteurId): void {
                $affectationsUniques = DB::query()
                    ->fromSub($this->enqueteurUniqueParCollineQuery(), 'affectations_uniques')
                    ->where('affectations_uniques.enqueteur_id', $enqueteurId)
                    ->select('affectations_uniques.colline_id');

                $query->where(function ($query) use ($enqueteurId, $affectationsUniques): void {
                    $query->where('parcelles.enqueteur_id', $enqueteurId)
                        ->orWhere(function ($query) use ($enqueteurId, $affectationsUniques): void {
                            $query->whereNull('parcelles.enqueteur_id')
                                ->whereHas('menage', function ($menage) use ($enqueteurId, $affectationsUniques): void {
                                    $menage->where('menages.enqueteur_id', $enqueteurId)
                                        ->orWhere(function ($menage) use ($enqueteurId, $affectationsUniques): void {
                                            $menage->whereNull('menages.enqueteur_id')
                                                ->whereIn(
                                                    'menages.colline_id',
                                                    clone $affectationsUniques
                                                );
                                        });
                                });
                        });
                });
            })
            ->when($filtres['date_debut'] ?? null, fn($q, $v) => $q->whereDate('parcelles.created_at', '>=', $v))
            ->when($filtres['date_fin'] ?? null, fn($q, $v) => $q->whereDate('parcelles.created_at', '<=', $v))
            ->when($filtres['menage'] ?? null, fn($q, $v) => $q->whereHas(
                'menage',
                fn($q) => $q->whereRaw('LOWER(code_menage) LIKE ?', ['%'.mb_strtolower($v).'%'])
                    ->orWhereRaw('LOWER(nom_chef_menage) LIKE ?', ['%'.mb_strtolower($v).'%'])
                    ->orWhereRaw('LOWER(prenom_chef_menage) LIKE ?', ['%'.mb_strtolower($v).'%'])
            ));

        // Sécurité obligatoire : les filtres de l'URL ne peuvent jamais
        // sortir du périmètre territorial et hiérarchique de l'utilisateur.
        if ($utilisateur && $collineIdsVisibles !== null) {
            if (empty($collineIdsVisibles) || empty($enqueteurIdsVisibles)) {
                $requete->whereRaw('1 = 0');
            } else {
                $requete->whereIn('parcelles.enqueteur_id', $enqueteurIdsVisibles)
                    ->whereHas('menage', fn ($q) => $q->whereIn('menages.colline_id', $collineIdsVisibles));
            }
        }

        return $requete;
    }

    /**
     * Enquêteurs à proposer dans le filtre "Enquêteur", restreints au
     * niveau territorial le plus précis déjà sélectionné (colline > zone
     * > commune > province). Même correctif que StatistiqueController :
     * un enquêteur n'apparaît dans ce filtre que s'il est affecté
     * (colline_user) quelque part dans le périmètre déjà choisi.
     */
    private function enqueteursFiltres(array $filtres, ?User $utilisateur = null)
    {
        $query = User::where('role', 'enqueteur');

        $utilisateur ??= request()->user();

        if (in_array($utilisateur?->role, ['superviseur_provincial', 'superviseur_communal'], true)) {
            $idsVisibles = $this->enqueteurIdsVisiblesPour($utilisateur);
            if (empty($idsVisibles)) {
                return $query->whereRaw('1 = 0')->orderBy('name')->get(['id', 'name', 'actif']);
            }
            $query->whereIn('users.id', $idsVisibles);
        } elseif ($utilisateur && ! in_array($utilisateur->role, ['admin', 'administrateur', 'superviseur_national'], true)) {
            return $query->whereRaw('1 = 0')->orderBy('name')->get(['id', 'name', 'actif']);
        }

        if ($collineId = $filtres['colline_id'] ?? null) {
            $query->whereHas('collines', fn($q) => $q->where('collines.id', $collineId));
        } elseif ($zoneId = $filtres['zone_id'] ?? null) {
            $query->whereHas('collines', fn($q) => $q->where('zone_id', $zoneId));
        } elseif ($communeId = $filtres['commune_id'] ?? null) {
            $query->whereHas('collines.zone', fn($q) => $q->where('commune_id', $communeId));
        } elseif ($provinceId = $filtres['province_id'] ?? null) {
            $query->whereHas('collines.zone.commune', fn($q) => $q->where('province_id', $provinceId));
        }

        return $query->orderBy('name')->get(['id', 'name', 'actif']);
    }

    private function listesGeographiques(User $utilisateur): array
    {
        $provinces = Province::query();
        $communes = Commune::query();
        $zones = Zone::query();
        $collines = Colline::query();

        if ($utilisateur->role === 'superviseur_provincial') {
            if (!$utilisateur->province_id) {
                return ['provinces' => collect(), 'communes' => collect(), 'zones' => collect(), 'collines' => collect()];
            }

            $communes->where('province_id', $utilisateur->province_id);
            $zones->whereHas('commune', fn ($q) => $q->where('province_id', $utilisateur->province_id));
            $collines->whereHas('zone.commune', fn ($q) => $q->where('province_id', $utilisateur->province_id));

            return [
                'provinces' => $provinces->whereKey($utilisateur->province_id)->get(['id', 'nom']),
                'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
                'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
                'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
            ];
        }

        if ($utilisateur->role === 'superviseur_communal') {
            $communeIds = $utilisateur->communesIds();
            $collineIds = $utilisateur->collinesIdsAutorisees();

            $communes->whereIn('id', $communeIds);
            $zones->whereIn('commune_id', $communeIds);
            $collines->whereIn('id', $collineIds);
            $provinces->whereHas('communes', fn ($q) => $q->whereIn('communes.id', $communeIds));

            return [
                'provinces' => $provinces->orderBy('nom')->get(['id', 'nom']),
                'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
                'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
                'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
            ];
        }

        return [
            'provinces' => $provinces->orderBy('nom')->get(['id', 'nom']),
            'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
            'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
            'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
        ];
    }

    public function index(Request $request): Response
    {
        $filtres = $request->only(['province_id', 'commune_id', 'zone_id', 'colline_id', 'enqueteur_id', 'date_debut', 'date_fin', 'menage']);
        $geographie = $this->listesGeographiques($request->user());

        $requeteParcelles = $this->parcellesFiltrees($request);
        $limitePointsCarte = 2000;
        $pointsAvecCoordonnees = (clone $requeteParcelles)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->count();

        $superficieTotaleHa = 0.0;
        $pointsPolygoneSansCoordonnees = 0;
        (clone $requeteParcelles)
            ->whereNotNull('polygone')
            ->select(['id', 'latitude', 'longitude', 'polygone'])
            ->get()
            ->each(function (Parcelle $parcelle) use (&$superficieTotaleHa, &$pointsPolygoneSansCoordonnees) {
                $polygone = $this->polygoneDe($parcelle);
                if (! is_array($polygone) || count($polygone) < 3) {
                    return;
                }

                $superficieTotaleHa += $this->superficieHectares($polygone) ?? 0;
                if ($parcelle->latitude === null || $parcelle->longitude === null) {
                    $pointsPolygoneSansCoordonnees++;
                }
            });

        $parcellesCarte = (clone $requeteParcelles)
            ->where(function ($query) {
                $query->where(function ($point) {
                    $point->whereNotNull('latitude')->whereNotNull('longitude');
                })->orWhereNotNull('polygone');
            })
            ->orderBy('parcelles.id')
            ->limit($limitePointsCarte)
            ->get();

        $points = $parcellesCarte->map(function (Parcelle $parcelle) {
            $polygone = $this->polygoneDe($parcelle);
            $estPolygone = is_array($polygone) && count($polygone) >= 3;

            if ($estPolygone) {
                $latitude = collect($polygone)->avg(fn($s) => (float) $s['latitude']);
                $longitude = collect($polygone)->avg(fn($s) => (float) $s['longitude']);
            } else {
                $latitude = $parcelle->latitude !== null ? (float) $parcelle->latitude : null;
                $longitude = $parcelle->longitude !== null ? (float) $parcelle->longitude : null;
            }

            if ($latitude === null || $longitude === null) {
                return null; // parcelle sans géométrie exploitable
            }

            return [
                'id' => $parcelle->id,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'altitude' => $this->altitudeParcelle($parcelle),
                'superficie_ha' => $this->superficieHectares($polygone),
                'polygone' => $estPolygone ? array_map(fn($s) => [
                    'latitude' => (float) $s['latitude'],
                    'longitude' => (float) $s['longitude'],
                    'altitude' => isset($s['altitude']) && $s['altitude'] !== null ? (float) $s['altitude'] : null,
                ], $polygone) : null,
                'nombre_pieds' => $parcelle->nombre_pieds,
                'etat_verger' => $parcelle->etat_verger,
                'date_geolocalisation' => $parcelle->created_at->format('d/m/Y'),
                'menage_id' => $parcelle->menage->id,
                'code_menage' => $parcelle->menage->code_menage,
                'nom_chef_menage' => trim($parcelle->menage->prenom_chef_menage . ' ' . $parcelle->menage->nom_chef_menage),
                'province' => $parcelle->menage->colline?->zone?->commune?->province?->nom,
                'commune' => $parcelle->menage->colline?->zone?->commune?->nom,
                'enqueteur' => $parcelle->enqueteur?->name
                    ?? $parcelle->menage->enqueteur?->name,
            ];
        })->filter()->values();

        // Si la recherche cible un ménage précis, on renvoie aussi sa
        // fiche complète (toutes ses parcelles) pour l'affichage dédié.
        $menageCible = null;
        if ($filtres['menage'] ?? null) {
            $menageCible = Menage::query()
                ->where(function ($q) use ($filtres) {
                    $terme = '%'.mb_strtolower($filtres['menage']).'%';
                    $q->whereRaw('LOWER(code_menage) LIKE ?', [$terme])
                        ->orWhereRaw('LOWER(nom_chef_menage) LIKE ?', [$terme])
                        ->orWhereRaw('LOWER(prenom_chef_menage) LIKE ?', [$terme]);
                })
                ->with(['colline.zone.commune.province', 'enqueteur:id,name', 'parcelles'])
                ->first();
        }

        // --- Enquêteurs affectés à la colline sélectionnée ---
        //
        // Dès qu'une colline précise est choisie dans les filtres, on
        // affiche TOUS les enquêteurs qui y sont affectés (table pivot
        // colline_user, cf. User::collines()), y compris ceux qui n'ont
        // encore rien géolocalisé — utile pour repérer un enquêteur
        // affecté mais inactif sur le terrain, ou une colline sans
        // personne affectée. Les statistiques affichées portent sur les
        // parcelles déjà filtrées ci-dessus (donc déjà restreintes à
        // cette colline et aux autres filtres actifs).
        $collineSelectionnee = null;
        $enqueteursColline = collect();

        if (($collineId = $filtres['colline_id'] ?? null)
            && $geographie['collines']->firstWhere('id', (int) $collineId)
        ) {
            $collineSelectionnee = $geographie['collines']->firstWhere('id', (int) $collineId);

            $statsParEnqueteurId = (clone $requeteParcelles)
                ->join('menages as stats_menages', 'stats_menages.id', '=', 'parcelles.menage_id')
                ->select([])
                ->selectRaw('COALESCE(parcelles.enqueteur_id, stats_menages.enqueteur_id) AS stats_enqueteur_id')
                ->selectRaw('COUNT(DISTINCT parcelles.menage_id) AS menages')
                ->selectRaw('COUNT(*) AS parcelles')
                ->selectRaw('COALESCE(SUM(parcelles.nombre_pieds), 0) AS pieds')
                ->whereRaw('COALESCE(parcelles.enqueteur_id, stats_menages.enqueteur_id) IS NOT NULL')
                ->groupByRaw('COALESCE(parcelles.enqueteur_id, stats_menages.enqueteur_id)')
                ->get()
                ->keyBy('stats_enqueteur_id');

            $enqueteursColline = $this->enqueteursFiltres($filtres, $request->user())
                ->map(function ($u) use ($statsParEnqueteurId) {
                    $stats = $statsParEnqueteurId->get($u->id, [
                        'menages' => 0,
                        'parcelles' => 0,
                        'pieds' => 0,
                    ]);

                    return array_merge([
                        'id' => $u->id,
                        'enqueteur' => $u->name,
                        'actif' => (bool) $u->actif,
                    ], $stats);
                })
                ->values();
        }

        return Inertia::render('Rapports/Index', [
            'filtres' => $filtres,
            'points' => $points,
            'menageCible' => $menageCible,
            'provinces' => $geographie['provinces'],
            'communes' => $geographie['communes'],
            'zones' => $geographie['zones'],
            'collines' => $geographie['collines'],
            'enqueteurs' => $this->enqueteursFiltres($filtres, $request->user()),
            'collineSelectionnee' => $collineSelectionnee,
            'enqueteursColline' => $enqueteursColline,
            'total' => $pointsAvecCoordonnees + $pointsPolygoneSansCoordonnees,
            'pointsLimite' => $pointsAvecCoordonnees + $pointsPolygoneSansCoordonnees > $limitePointsCarte,
            'superficieTotaleHa' => round($superficieTotaleHa, 2),
        ]);
    }

    /**
     * Rapport général — document PDF destiné à la direction (résumé +
     * détail complet de la géolocalisation), mêmes filtres que l'écran.
     */
    public function pdf(Request $request)
    {
        $parcelles = $this->parcellesFiltrees($request)->get();
        $parcelles->each(function (Parcelle $parcelle) {
            $parcelle->superficie_ha = $this->superficieHectares($this->polygoneDe($parcelle));
        });

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('rapports.general-pdf', [
            'parcelles' => $parcelles,
            'genereLe' => now()->format('d/m/Y H:i'),
            'totalPieds' => $parcelles->sum('nombre_pieds'),
            'totalMenages' => $parcelles->pluck('menage_id')->unique()->count(),
            'totalSuperficieHa' => round($parcelles->sum('superficie_ha'), 2),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('rapport_geolocalisation_' . now()->format('Y-m-d_His') . '.pdf');
    }

    /**
     * Données globales — classeur Excel : chaque feuille est produite par
     * une requête SQL (filtres de l'écran + périmètre du compte appliqués).
     */
    public function xlsx(Request $request)
    {
        set_time_limit(180);
        ini_set('memory_limit', '512M');

        $utilisateur = $request->user();
        $collinesVisibles = $this->collinesIdsVisiblesPour($utilisateur);          // null = national
        $enqueteursVisibles = $this->enqueteurIdsVisiblesPour($utilisateur, $collinesVisibles);

        $f = $this->filtresSql($request);
        $cte = $this->ctesGlobales($request, $collinesVisibles, $enqueteursVisibles);
        $superviseursParColline = $this->superviseursParColline($collinesVisibles);

        $classeur = new \PhpOffice\PhpSpreadsheet\Spreadsheet;

        // ───────── Feuille 1 : données brutes ─────────
        $f1 = $classeur->getActiveSheet();
        $f1->setTitle('Données géolocalisation');
        $f1->fromArray([
            'Code ménage', 'Caféiculteurs', 'Type de caféiculteur', 'CNI', 'Téléphone',
            'Province', 'Commune', 'Zone', 'Colline', 'ID enquêteur', 'Nom enquêteur',
            'ID superviseur', 'Nom superviseur', 'Latitude', 'Longitude', 'Altitude',
            'Superficie (ha)', 'Géométrie', 'Coordonnées polygone (JSON)',
            'Mode positionnement', 'Mode acquisition', 'Nombre de pieds', 'État du verger',
            'Type', 'Type de parcelle', 'Année mise en place', 'Pièce justificative',
            'Notes', 'Date de géolocalisation',
        ], null, 'A1');

        $sqlDonnees = $cte . <<<SQL

SELECT m.code_menage,
       trim(COALESCE(m.prenom_chef_menage,'') || ' ' || COALESCE(m.nom_chef_menage,'')) AS cafeiculteur,
       m.type_menage, m.cni, m.telephone,
       pr.nom AS province, cm.nom AS commune, z.nom AS zone, c.nom AS colline,
       COALESCE(p.enqueteur_id, m.enqueteur_id) AS enqueteur_id,
       COALESCE(ep.name, em.name, 'Non affecté') AS enqueteur_nom,
       NULL::bigint AS superviseur_id, NULL::text AS superviseur_nom,
       CASE WHEN sp.parcelle_id IS NULL THEN p.latitude  END AS latitude,
       CASE WHEN sp.parcelle_id IS NULL THEN p.longitude END AS longitude,
       COALESCE(
         (SELECT avg((v->>'altitude')::float8)
            FROM jsonb_array_elements(p.poly) v
           WHERE v->>'altitude' IS NOT NULL),
         p.altitude) AS altitude,
       sp.ha AS superficie_ha,
       CASE WHEN sp.parcelle_id IS NULL THEN 'Point'
            ELSE 'Polygone (' || jsonb_array_length(p.poly) || ' sommets)' END AS geometrie,
       CASE WHEN sp.parcelle_id IS NULL THEN NULL ELSE (
           SELECT '[' || string_agg(
               '{"latitude":'  || (v->>'latitude')::float8::text ||
               ',"longitude":' || (v->>'longitude')::float8::text ||
               ',"altitude":'  || COALESCE((v->>'altitude')::float8::text, 'null') || '}',
               ',' ORDER BY ord) || ']'
           FROM jsonb_array_elements(p.poly) WITH ORDINALITY AS t(v, ord)
       ) END AS polygone_json,
       p.mode_positionnement, p.mode_acquisition, p.nombre_pieds, p.etat_verger,
       p.type, p.type_parcelle, p.annee_mise_en_place, p.piece_justificative, p.notes,
       to_char(p.created_at, 'DD/MM/YYYY') AS date_geoloc,
       m.colline_id AS colline_id_technique
FROM parcelles_f p
JOIN menages m         ON m.id = p.menage_id
LEFT JOIN collines c   ON c.id = m.colline_id
LEFT JOIN zones z      ON z.id = c.zone_id
LEFT JOIN communes cm  ON cm.id = z.commune_id
LEFT JOIN provinces pr ON pr.id = cm.province_id
LEFT JOIN users ep     ON ep.id = p.enqueteur_id
LEFT JOIN users em     ON em.id = m.enqueteur_id
LEFT JOIN superficies sp ON sp.parcelle_id = p.id
ORDER BY pr.nom, cm.nom, z.nom, c.nom, m.code_menage
SQL;

        $derniere = $this->remplirFeuille($f1, $sqlDonnees, function (array $v) use ($superviseursParColline) {
            $collineId = array_pop($v); // colonne technique
            $sup = $superviseursParColline[$collineId] ?? ['id' => null, 'name' => 'Non affecté'];
            $v[11] = $sup['id'];
            $v[12] = $sup['name'];

            return $v;
        }) - 1;

        $f1->getStyle('A1:AC1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'CE1126']],
        ]);
        $f1->setAutoFilter('A1:AC' . max(1, $derniere));
        $f1->freezePane('A2');
        foreach (array_merge(range('A', 'Z'), ['AA', 'AB', 'AC']) as $col) {
            $f1->getColumnDimension($col)->setAutoSize(true);
        }

        // ───────── Feuille 2 : synthèse par province ─────────
        $f2 = $classeur->createSheet();
        $f2->setTitle('Synthèse par province');
        $f2->fromArray(['Province', 'Nombre de parcelles', 'Nombre de Caféiculteurs',
            'Total pieds de café', 'Superficie totale (ha)'], null, 'A1');

        $sqlProvince = $cte . <<<SQL

SELECT COALESCE(pr.nom, 'Non renseigné') AS province,
       count(*) AS nb_parcelles,
       count(DISTINCT p.menage_id) AS nb_cafeiculteurs,
       COALESCE(sum(p.nombre_pieds), 0) AS pieds,
       round(COALESCE(sum(sp.ha), 0)::numeric, 2) AS superficie
FROM parcelles_f p
JOIN menages m         ON m.id = p.menage_id
LEFT JOIN collines c   ON c.id = m.colline_id
LEFT JOIN zones z      ON z.id = c.zone_id
LEFT JOIN communes cm  ON cm.id = z.commune_id
LEFT JOIN provinces pr ON pr.id = cm.province_id
LEFT JOIN superficies sp ON sp.parcelle_id = p.id
GROUP BY 1
ORDER BY 1
SQL;
        $this->remplirFeuille($f2, $sqlProvince);

        $f2->getStyle('A1:E1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1EB53A']],
        ]);
        foreach (range('A', 'E') as $col) {
            $f2->getColumnDimension($col)->setAutoSize(true);
        }

        // ───────── Feuille 3 : synthèse par enquêteur ─────────
        $f3 = $classeur->createSheet();
        $f3->setTitle('Synthèse par enquêteur');
        $f3->fromArray([
            'Province(s) affectée(s)', 'Commune(s) affectée(s)', 'Zone(s) affectée(s)',
            'Colline(s) affectée(s)', 'Nom et prénom de l’enquêteur',
            'Caféiculteurs pré-enregistrés', 'Nouveaux caféiculteurs',
            'Total caféiculteurs recensés', 'Parcelles réellement géolocalisées',
            'Enquêteur ID', 'Nom(s) superviseur(s)', "Jours d'activité géolocalisation",
            'Moyenne parcelles / jour', 'Total pieds de café', 'Superficie totale (ha)',
            'Actif', 'Affectation confirmée',
        ], null, 'A1');

        // Mettre à true pour ne lister que les enquêteurs à affectation confirmée
        // (comportement de l'ancienne version PHP).
        $seulementConfirmes = false;

        $filtreEnq = $f['enqueteur_id'];
        $condEnq = '';
        if ($filtreEnq) {
            $condEnq .= " AND e.id = {$filtreEnq}";
        }
        if ($enqueteursVisibles !== null) {
            $condEnq .= ' AND e.id IN ' . $this->listeSql($enqueteursVisibles);
        }
        if ($seulementConfirmes) {
            $condEnq .= ' AND e.affectation_confirmee_at IS NOT NULL AND e.superviseur_id IS NOT NULL';
        }
        // Filtre territorial / dates / ménage : ne garder que les enquêteurs concernés
        if ($f['province_id'] || $f['commune_id'] || $f['zone_id'] || $f['colline_id']
            || $f['date_debut'] || $f['date_fin'] || $f['menage']) {
            $condEnq .= ' AND (e.id IN (SELECT enqueteur_id FROM affectations)'
                . ' OR e.id IN (SELECT enqueteur_id FROM parcelles_g WHERE enqueteur_id IS NOT NULL)'
                . ' OR e.id IN (SELECT enq_eff FROM menages_f WHERE enq_eff IS NOT NULL))';
        }

        // La ligne « Non attribué » n'est montrée qu'au niveau national et sans filtre enquêteur
        $ligneNonAttribue = ($enqueteursVisibles === null && ! $filtreEnq);

        $sqlEnqueteurs = $cte . <<<SQL

SELECT * FROM (
    SELECT COALESCE(t.provinces,'-') AS c1,
           COALESCE(t.communes,'-') AS c2,
           COALESCE(t.zones,'-') AS c3,
           COALESCE(t.collines,'Aucune colline affectée') AS c4,
           e.name::text AS enqueteur_nom,
           COALESCE(r.pre_enregistres,0) AS c6,
           COALESCE(r.nouveaux,0) AS c7,
           COALESCE(r.total_menages,0) AS c8,
           COALESCE(g.nb_parcelles,0) AS c9,
           e.id::bigint AS c10,
           COALESCE(s.name::text,'Non associé') AS c11,
           COALESCE(g.jours,0) AS c12,
           CASE WHEN COALESCE(g.jours,0) > 0 THEN round(g.nb_parcelles::numeric / g.jours, 2) ELSE 0 END AS c13,
           COALESCE(g.pieds,0) AS c14,
           round(COALESCE(g.superficie,0)::numeric, 2) AS c15,
           CASE WHEN e.actif::text IN ('true','t','1') THEN 'Oui' ELSE 'Non' END AS c16,
           CASE WHEN e.affectation_confirmee_at IS NOT NULL THEN 'Oui' ELSE 'Non' END AS c17,
           0 AS ordre
    FROM users e
    LEFT JOIN territoires t ON t.enqueteur_id = e.id
    LEFT JOIN users s       ON s.id = e.superviseur_id
    LEFT JOIN recensement r ON r.enqueteur_id = e.id
    LEFT JOIN geoloc g      ON g.enqueteur_id = e.id
    WHERE e.role = 'enqueteur' {$condEnq}
SQL;

        if ($ligneNonAttribue) {
            $sqlEnqueteurs .= <<<SQL

    UNION ALL
    SELECT '-','-','-','-','Non attribué',
           COALESCE(r.pre_enregistres,0), COALESCE(r.nouveaux,0), COALESCE(r.total_menages,0),
           COALESCE(g.nb_parcelles,0), NULL::bigint, '-',
           COALESCE(g.jours,0),
           CASE WHEN COALESCE(g.jours,0) > 0 THEN round(g.nb_parcelles::numeric / g.jours, 2) ELSE 0 END,
           COALESCE(g.pieds,0), round(COALESCE(g.superficie,0)::numeric, 2),
           '-','-', 1
    FROM (SELECT 1) x
    LEFT JOIN recensement r ON r.enqueteur_id IS NULL
    LEFT JOIN geoloc g      ON g.enqueteur_id IS NULL
SQL;
        }

        $sqlEnqueteurs .= "\n) z ORDER BY ordre, lower(enqueteur_nom)";

        $derniereEnq = max(1, $this->remplirFeuille($f3, $sqlEnqueteurs, function (array $v) {
            array_pop($v); // retire la colonne technique « ordre »

            return $v;
        }) - 1);

        $f3->getStyle('A1:Q1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '14532D']],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);
        $f3->getRowDimension(1)->setRowHeight(42);
        $f3->freezePane('A2');
        $f3->setAutoFilter("A1:Q{$derniereEnq}");
        $f3->getStyle("A2:D{$derniereEnq}")->getAlignment()->setWrapText(true);
        $f3->getStyle("K2:K{$derniereEnq}")->getAlignment()->setWrapText(true);
        $f3->getStyle("A2:Q{$derniereEnq}")->getAlignment()
            ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
        $f3->getStyle("F2:J{$derniereEnq}")->getNumberFormat()->setFormatCode('#,##0');
        $f3->getStyle("L2:L{$derniereEnq}")->getNumberFormat()->setFormatCode('#,##0');
        $f3->getStyle("M2:M{$derniereEnq}")->getNumberFormat()->setFormatCode('#,##0.00');
        $f3->getStyle("N2:N{$derniereEnq}")->getNumberFormat()->setFormatCode('#,##0');
        $f3->getStyle("O2:O{$derniereEnq}")->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (range('A', 'Q') as $col) {
            $f3->getColumnDimension($col)->setAutoSize(true);
        }
        foreach (['A' => 24, 'B' => 24, 'C' => 28, 'D' => 55, 'K' => 30] as $col => $largeur) {
            $f3->getColumnDimension($col)->setWidth($largeur);
        }

        $classeur->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($classeur) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($classeur))->save('php://output');
        }, 'donnees_globales_' . now()->format('Y-m-d_His') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Filtres normalisés (entiers castés, dates validées) : sûrs à inliner dans le SQL. */
    private function filtresSql(Request $request): array
    {
        $f = $request->only(['province_id', 'commune_id', 'zone_id', 'colline_id', 'enqueteur_id', 'date_debut', 'date_fin', 'menage']);
        $int = fn ($k) => isset($f[$k]) && $f[$k] !== '' ? (int) $f[$k] : null;
        $date = function ($k) use ($f) {
            try {
                return ! empty($f[$k]) ? \Illuminate\Support\Carbon::parse($f[$k])->toDateString() : null;
            } catch (\Throwable) {
                return null;
            }
        };

        return [
            'province_id' => $int('province_id'),
            'commune_id' => $int('commune_id'),
            'zone_id' => $int('zone_id'),
            'colline_id' => $int('colline_id'),
            'enqueteur_id' => $int('enqueteur_id'),
            'date_debut' => $date('date_debut'),
            'date_fin' => $date('date_fin'),
            'menage' => ! empty($f['menage'])
                ? DB::getPdo()->quote('%' . mb_strtolower($f['menage']) . '%') : null,
        ];
    }

    private function listeSql(array $ids): string
    {
        $ids = array_map('intval', $ids);

        return $ids ? '(' . implode(',', $ids) . ')' : '(NULL)';
    }

    /**
     * Exécute la requête et écrit les lignes dans la feuille ; retourne la
     * prochaine ligne libre. Lecture en FETCH_NUM : les noms de colonnes
     * dupliqués ne posent donc aucun problème.
     */
    private function remplirFeuille(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $feuille, string $sql, ?callable $transformer = null, int $ligne = 2): int
    {
        $stmt = DB::connection()->getPdo()->query($sql);

        while (($row = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
            if ($transformer) {
                $row = $transformer($row);
            }
            $feuille->fromArray($row, null, "A{$ligne}");
            $ligne++;
        }
        $stmt->closeCursor();

        return $ligne;
    }

    /**
     * CTE communes aux 3 feuilles : filtres de l'écran + périmètre du compte.
     * Le polygone est normalisé (colonne `poly`), y compris s'il est stocké
     * en double encodage (chaîne JSON contenant le tableau JSON).
     * Se termine par une CTE ; le SELECT final est ajouté à la suite.
     */
    private function ctesGlobales(Request $request, ?array $collinesVisibles, ?array $enqueteursVisibles): string
    {
        $f = $this->filtresSql($request);

        // Territoire (filtres + périmètre du compte)
        $geo = '';
        if ($f['province_id']) $geo .= " AND cm.province_id = {$f['province_id']}";
        if ($f['commune_id'])  $geo .= " AND z.commune_id = {$f['commune_id']}";
        if ($f['zone_id'])     $geo .= " AND c.zone_id = {$f['zone_id']}";
        if ($f['colline_id'])  $geo .= " AND c.id = {$f['colline_id']}";
        if ($collinesVisibles !== null) $geo .= ' AND c.id IN ' . $this->listeSql($collinesVisibles);

        $filtreColline = $geo !== '' ? ' AND m.colline_id IN (SELECT id FROM collines_ok)' : '';
        $enqEff = 'COALESCE(m.enqueteur_id, cu.enqueteur_id)';

        // Parcelles (feuilles 1 et 2) : même logique que parcellesFiltrees()
        $condP = '';
        if ($f['date_debut']) $condP .= " AND p.created_at::date >= '{$f['date_debut']}'";
        if ($f['date_fin'])   $condP .= " AND p.created_at::date <= '{$f['date_fin']}'";
        if ($f['menage'])     $condP .= " AND (lower(m.code_menage) LIKE {$f['menage']} OR lower(m.nom_chef_menage) LIKE {$f['menage']} OR lower(m.prenom_chef_menage) LIKE {$f['menage']})";
        if ($f['enqueteur_id']) {
            $e = $f['enqueteur_id'];
            $condP .= " AND (p.enqueteur_id = {$e} OR (p.enqueteur_id IS NULL AND (m.enqueteur_id = {$e}"
                . " OR (m.enqueteur_id IS NULL AND m.colline_id IN (SELECT colline_id FROM col_unique WHERE enqueteur_id = {$e})))))";
        }
        if ($enqueteursVisibles !== null) $condP .= ' AND p.enqueteur_id IN ' . $this->listeSql($enqueteursVisibles);

        // Géolocalisation (feuille 3) : strictement parcelles.enqueteur_id
        $condGeoStrict = $f['enqueteur_id'] ? "WHERE p.enqueteur_id = {$f['enqueteur_id']}" : '';

        // Ménages (recensement)
        $condM = '';
        if ($f['date_debut']) $condM .= " AND m.created_at::date >= '{$f['date_debut']}'";
        if ($f['date_fin'])   $condM .= " AND m.created_at::date <= '{$f['date_fin']}'";
        if ($f['menage'])     $condM .= " AND (lower(m.code_menage) LIKE {$f['menage']} OR lower(m.nom_chef_menage) LIKE {$f['menage']} OR lower(m.prenom_chef_menage) LIKE {$f['menage']})";
        if ($f['enqueteur_id']) $condM .= " AND {$enqEff} = {$f['enqueteur_id']}";
        if ($enqueteursVisibles !== null) $condM .= " AND {$enqEff} IN " . $this->listeSql($enqueteursVisibles);

        $condAff = $f['enqueteur_id'] ? " AND cu.user_id = {$f['enqueteur_id']}" : '';

        return <<<SQL
WITH collines_ok AS (
    SELECT c.id FROM collines c
    JOIN zones z     ON z.id = c.zone_id
    JOIN communes cm ON cm.id = z.commune_id
    WHERE TRUE {$geo}
),
col_unique AS (
    SELECT cu.colline_id, MIN(u.id) AS enqueteur_id
    FROM colline_user cu
    JOIN users u ON u.id = cu.user_id AND u.role = 'enqueteur'
    GROUP BY cu.colline_id
    HAVING COUNT(DISTINCT u.id) = 1
),
parcelles_f AS (
    SELECT p.*,
           CASE jsonb_typeof(p.polygone::jsonb)
                WHEN 'string' THEN (p.polygone::jsonb #>> '{}')::jsonb
                WHEN 'array'  THEN p.polygone::jsonb
           END AS poly
    FROM parcelles p
    JOIN menages m ON m.id = p.menage_id
    WHERE ((p.latitude IS NOT NULL AND p.longitude IS NOT NULL) OR p.polygone IS NOT NULL)
      {$filtreColline}
      {$condP}
),
sommets AS (
    SELECT p.id AS parcelle_id, s.ord,
           (s.v->>'latitude')::float8  AS lat,
           (s.v->>'longitude')::float8 AS lng
    FROM parcelles_f p
    CROSS JOIN LATERAL jsonb_array_elements(p.poly) WITH ORDINALITY AS s(v, ord)
    WHERE p.poly IS NOT NULL
),
fermes AS (
    SELECT parcelle_id, lat, lng,
           COALESCE(lead(lat) OVER w, first_value(lat) OVER w) AS lat_suiv,
           COALESCE(lead(lng) OVER w, first_value(lng) OVER w) AS lng_suiv
    FROM sommets
    WINDOW w AS (PARTITION BY parcelle_id ORDER BY ord)
),
superficies AS (
    SELECT parcelle_id,
           round((abs(sum(radians(lng_suiv - lng)
                          * (2 + sin(radians(lat)) + sin(radians(lat_suiv)))))
                  * power(6378137::float8, 2) / 2 / 10000)::numeric, 2) AS ha
    FROM fermes
    GROUP BY parcelle_id
    HAVING count(*) >= 3
),
parcelles_g AS (
    SELECT p.* FROM parcelles_f p {$condGeoStrict}
),
geoloc AS (
    SELECT p.enqueteur_id,
           count(*)                           AS nb_parcelles,
           count(DISTINCT p.created_at::date) AS jours,
           COALESCE(sum(p.nombre_pieds), 0)   AS pieds,
           COALESCE(sum(sp.ha), 0)            AS superficie
    FROM parcelles_g p
    LEFT JOIN superficies sp ON sp.parcelle_id = p.id
    GROUP BY p.enqueteur_id
),
menages_f AS (
    SELECT m.*, {$enqEff} AS enq_eff
    FROM menages m
    LEFT JOIN col_unique cu ON cu.colline_id = m.colline_id
    WHERE TRUE {$filtreColline} {$condM}
),
recensement AS (
    SELECT enq_eff AS enqueteur_id,
           COUNT(DISTINCT id) FILTER (WHERE source = 'pre_enregistre') AS pre_enregistres,
           COUNT(DISTINCT id) FILTER (WHERE source = 'terrain')        AS nouveaux,
           COUNT(DISTINCT id)                                          AS total_menages
    FROM menages_f
    GROUP BY 1
),
affectations AS (
    SELECT DISTINCT cu.user_id AS enqueteur_id,
           pr.nom AS province, cm.nom AS commune,
           z.id AS zone_id, z.nom AS zone,
           c.id AS colline_id, c.nom AS colline
    FROM colline_user cu
    JOIN collines  c  ON c.id  = cu.colline_id AND c.id IN (SELECT id FROM collines_ok)
    JOIN zones     z  ON z.id  = c.zone_id
    JOIN communes  cm ON cm.id = z.commune_id
    JOIN provinces pr ON pr.id = cm.province_id
    WHERE TRUE {$condAff}
),
territoires AS (
    SELECT a.enqueteur_id,
           string_agg(DISTINCT a.province, ', ' ORDER BY a.province) AS provinces,
           string_agg(DISTINCT a.commune,  ', ' ORDER BY a.commune)  AS communes,
           (SELECT string_agg(q.zone, ', ' ORDER BY q.zone)
              FROM (SELECT DISTINCT b.zone_id, b.zone FROM affectations b
                     WHERE b.enqueteur_id = a.enqueteur_id) q)       AS zones,
           (SELECT string_agg(q.colline, ', ' ORDER BY q.colline)
              FROM (SELECT DISTINCT b.colline_id, b.colline FROM affectations b
                     WHERE b.enqueteur_id = a.enqueteur_id) q)       AS collines
    FROM affectations a
    GROUP BY a.enqueteur_id
)
SQL;
    }

    /**
     * Exporte l'avancement du recensement et de la géolocalisation par territoire.
     */
    public function avancementXlsx(Request $request)
    {
        set_time_limit(180);

        $filtres = $request->only([
            'province_id',
            'commune_id',
            'zone_id',
            'colline_id',
            'enqueteur_id',
            'date_debut',
            'date_fin',
            'menage',
        ]);

        $dateDebut = $filtres['date_debut'] ?? null;
        $dateFin = $filtres['date_fin'] ?? null;
        $conditionGeolocalisation = '((latitude IS NOT NULL AND longitude IS NOT NULL) OR polygone IS NOT NULL)';
        $liaisonsDates = [];
        if ($dateDebut) {
            $conditionGeolocalisation .= ' AND DATE(created_at) >= ?';
            $liaisonsDates[] = $dateDebut;
        }
        if ($dateFin) {
            $conditionGeolocalisation .= ' AND DATE(created_at) <= ?';
            $liaisonsDates[] = $dateFin;
        }

        $parcelleStats = DB::table('parcelles')
            ->select('menage_id')
            ->selectRaw(
                "SUM(CASE WHEN {$conditionGeolocalisation} THEN 1 ELSE 0 END) AS parcelles_geolocalisees",
                $liaisonsDates,
            )
            ->groupBy('menage_id');

        $visibleMenages = Menage::query()->select('menages.id');
        $menages = DB::table('menages')
            ->whereIn('menages.id', $visibleMenages)
            ->leftJoin('collines', 'collines.id', '=', 'menages.colline_id')
            ->leftJoin('zones', 'zones.id', '=', 'collines.zone_id')
            ->leftJoin('communes', 'communes.id', '=', 'zones.commune_id')
            ->leftJoin('provinces', 'provinces.id', '=', 'communes.province_id')
            ->leftJoinSub($parcelleStats, 'parcelle_stats', fn ($join) => $join->on('parcelle_stats.menage_id', '=', 'menages.id'))
            ->select([
                'menages.id',
                'menages.colline_id',
                'menages.source',
                'menages.statut',
                'collines.nom as colline_nom',
                'zones.nom as zone_nom',
                'communes.nom as commune_nom',
                'provinces.nom as province_nom',
            ])
            ->selectRaw('COALESCE(parcelle_stats.parcelles_geolocalisees, 0) AS parcelles_geolocalisees')
            ->when($filtres['colline_id'] ?? null, fn ($query, $value) => $query->where('menages.colline_id', $value))
            ->when($filtres['zone_id'] ?? null, fn ($query, $value) => $query->where('zones.id', $value))
            ->when($filtres['commune_id'] ?? null, fn ($query, $value) => $query->where('communes.id', $value))
            ->when($filtres['province_id'] ?? null, fn ($query, $value) => $query->where('provinces.id', $value))
            ->when($filtres['enqueteur_id'] ?? null, function ($query, $value) {
                $query->where(function ($query) use ($value): void {
                    $query->where('menages.enqueteur_id', $value)
                        ->orWhereExists(function ($parcelle) use ($value): void {
                            $parcelle->selectRaw('1')
                                ->from('parcelles')
                                ->whereColumn('parcelles.menage_id', 'menages.id')
                                ->where('parcelles.enqueteur_id', $value);
                        });
                });
            })
            ->when($filtres['menage'] ?? null, function ($query, $value): void {
                $terme = '%' . mb_strtolower($value) . '%';
                $query->where(function ($query) use ($terme): void {
                    $query->whereRaw('LOWER(menages.code_menage) LIKE ?', [$terme])
                        ->orWhereRaw('LOWER(menages.nom_chef_menage) LIKE ?', [$terme])
                        ->orWhereRaw('LOWER(menages.prenom_chef_menage) LIKE ?', [$terme]);
                });
            })
            ->when($dateDebut || $dateFin, function ($query) use ($dateDebut, $dateFin): void {
                $query->whereExists(function ($parcelle) use ($dateDebut, $dateFin): void {
                    $parcelle->selectRaw('1')
                        ->from('parcelles')
                        ->whereColumn('parcelles.menage_id', 'menages.id')
                        ->where(function ($geometrie): void {
                            $geometrie->where(function ($point): void {
                                $point->whereNotNull('parcelles.latitude')
                                    ->whereNotNull('parcelles.longitude');
                            })->orWhereNotNull('parcelles.polygone');
                        });
                    if ($dateDebut) {
                        $parcelle->whereDate('parcelles.created_at', '>=', $dateDebut);
                    }
                    if ($dateFin) {
                        $parcelle->whereDate('parcelles.created_at', '<=', $dateFin);
                    }
                });
            });

        $agregats = ['collines' => []];
        $questionnaireActif = DB::table('questionnaire_versions')
            ->where('actif', true)
            ->first();
        $questionsQuestionnaire = $questionnaireActif
            ? DB::table('questions')
                ->where('questionnaire_version_id', $questionnaireActif->id)
                ->get()
            : collect();
        $questionIds = $questionsQuestionnaire->pluck('id')->all();
        $evaluateurQuestionnaire = new Menage;

        $menages->chunkById(10000, function ($groupe) use (
            &$agregats,
            $questionsQuestionnaire,
            $questionIds,
            $evaluateurQuestionnaire
        ): void {
            $menagesPreEnregistres = $groupe->where('source', 'pre_enregistre');
            $reponsesParMenage = $menagesPreEnregistres->isEmpty() || $questionIds === []
                ? collect()
                : DB::table('reponses_questionnaire')
                    ->whereIn('menage_id', $menagesPreEnregistres->pluck('id'))
                    ->whereIn('question_id', $questionIds)
                    ->orderByDesc('id')
                    ->get(['menage_id', 'question_id', 'valeur'])
                    ->groupBy('menage_id');

            foreach ($groupe as $menage) {
                $collineId = $menage->colline_id;
                if ($collineId === null) {
                    continue;
                }

                if (! isset($agregats['collines'][$collineId])) {
                    $agregats['collines'][$collineId] = [
                        'id' => $collineId,
                        'nom' => $menage->colline_nom ?? 'Non renseignée',
                        'zone' => $menage->zone_nom ?? 'Non renseignée',
                        'commune' => $menage->commune_nom ?? 'Non renseignée',
                        'province' => $menage->province_nom ?? 'Non renseignée',
                        'pre_enregistres' => 0,
                        'pre_enregistres_visites' => 0,
                        'nouveaux_terrain' => 0,
                        'parcelles_geolocalisees' => 0,
                    ];
                }

                if ($menage->source === 'pre_enregistre') {
                    $agregats['collines'][$collineId]['pre_enregistres']++;
                    if ($evaluateurQuestionnaire->questionnaireEstCompletAvecContexte(
                        $questionsQuestionnaire,
                        $reponsesParMenage->get($menage->id, collect())
                    )) {
                        $agregats['collines'][$collineId]['pre_enregistres_visites']++;
                    }
                } elseif ($menage->source === 'terrain') {
                    $agregats['collines'][$collineId]['nouveaux_terrain']++;
                }
                $agregats['collines'][$collineId]['parcelles_geolocalisees'] += (int) $menage->parcelles_geolocalisees;
            }
        }, 'menages.id', 'id');

        $finaliser = function (array $lignes): array {
            usort($lignes, fn ($a, $b) => strcasecmp(
                implode('|', [$a['province'] ?? '', $a['commune'] ?? '', $a['zone'] ?? '', $a['nom'] ?? '']),
                implode('|', [$b['province'] ?? '', $b['commune'] ?? '', $b['zone'] ?? '', $b['nom'] ?? ''])
            ));

            return array_values($lignes);
        };

        $collinesVisibles = $this->listesGeographiques($request->user())['collines']
            ->pluck('id')
            ->all();
        $collinesRapport = DB::table('collines')
            ->join('zones', 'zones.id', '=', 'collines.zone_id')
            ->join('communes', 'communes.id', '=', 'zones.commune_id')
            ->join('provinces', 'provinces.id', '=', 'communes.province_id')
            ->whereIn('collines.id', $collinesVisibles ?: [-1])
            ->when($filtres['colline_id'] ?? null, fn ($query, $id) => $query->where('collines.id', $id))
            ->when($filtres['zone_id'] ?? null, fn ($query, $id) => $query->where('zones.id', $id))
            ->when($filtres['commune_id'] ?? null, fn ($query, $id) => $query->where('communes.id', $id))
            ->when($filtres['province_id'] ?? null, fn ($query, $id) => $query->where('provinces.id', $id))
            ->when($filtres['enqueteur_id'] ?? null, function ($query, $id): void {
                $query->whereExists(function ($affectation) use ($id): void {
                    $affectation->selectRaw('1')
                        ->from('colline_user')
                        ->whereColumn('colline_user.colline_id', 'collines.id')
                        ->where('colline_user.user_id', $id);
                });
            })
            ->when($filtres['menage'] ?? null, function ($query, $value) use ($visibleMenages): void {
                $terme = '%' . mb_strtolower($value) . '%';
                $query->whereExists(function ($menages) use ($visibleMenages, $terme): void {
                    $menages->selectRaw('1')
                        ->from('menages')
                        ->whereColumn('menages.colline_id', 'collines.id')
                        ->whereIn('menages.id', $visibleMenages)
                        ->where(function ($recherche) use ($terme): void {
                            $recherche->whereRaw('LOWER(menages.code_menage) LIKE ?', [$terme])
                                ->orWhereRaw('LOWER(menages.nom_chef_menage) LIKE ?', [$terme])
                                ->orWhereRaw('LOWER(menages.prenom_chef_menage) LIKE ?', [$terme]);
                        });
                });
            })
            ->orderBy('provinces.nom')
            ->orderBy('communes.nom')
            ->orderBy('zones.nom')
            ->orderBy('collines.nom')
            ->get([
                'collines.id',
                'collines.nom',
                'zones.nom as zone',
                'communes.nom as commune',
                'provinces.nom as province',
            ]);

        $agregatsParColline = collect($agregats['collines'])->keyBy('id');
        $collinesRapport = $collinesRapport->map(function ($colline) use ($agregatsParColline): array {
            $stats = $agregatsParColline->get($colline->id, []);

            return array_merge([
                'id' => $colline->id,
                'nom' => $colline->nom,
                'zone' => $colline->zone,
                'commune' => $colline->commune,
                'province' => $colline->province,
                'pre_enregistres' => 0,
                'pre_enregistres_visites' => 0,
                'nouveaux_terrain' => 0,
                'parcelles_geolocalisees' => 0,
            ], $stats);
        });
        $syntheses = ['collines' => $finaliser($collinesRapport->all())];
        $collineIds = $collinesRapport->pluck('id')->all();
        $superviseursParColline = $this->superviseursParColline($collineIds);
        $affectationsDirectesParColline = DB::table('colline_user')
            ->join('users as enqueteurs', 'enqueteurs.id', '=', 'colline_user.user_id')
            ->leftJoin('users as superviseurs', function ($join): void {
                $join->on('superviseurs.id', '=', 'enqueteurs.superviseur_id')
                    ->whereIn('superviseurs.role', [
                        'superviseur_national',
                        'superviseur_provincial',
                        'superviseur_communal',
                    ]);
            })
            ->where('enqueteurs.role', 'enqueteur')
            ->whereIn('colline_user.colline_id', $collineIds ?: [-1])
            ->when($filtres['enqueteur_id'] ?? null, fn ($query, $id) => $query->where('enqueteurs.id', $id))
            ->orderBy('enqueteurs.name')
            ->get([
                'colline_user.colline_id',
                'enqueteurs.name as enqueteur',
                'superviseurs.name as superviseur',
            ])
            ->groupBy('colline_id')
            ->map(fn ($groupe) => [
                'superviseurs' => $groupe->pluck('superviseur')->filter()->unique()->values()->all(),
                'enqueteurs' => $groupe->pluck('enqueteur')->filter()->unique()->values()->all(),
                'sans_superviseur' => $groupe->contains(fn ($affectation) => $affectation->superviseur === null),
            ]);

        $affectationsParColline = [];
        foreach ($collineIds as $collineId) {
            $affectation = $affectationsDirectesParColline->get($collineId, [
                'superviseurs' => [],
                'enqueteurs' => [],
                'sans_superviseur' => true,
            ]);
            if ($affectation['superviseurs'] === [] || $affectation['sans_superviseur']) {
                $superviseurTerritorial = $superviseursParColline[$collineId]['name'] ?? 'Non affecté';
                if ($superviseurTerritorial !== 'Non affecté') {
                    $affectation['superviseurs'][] = $superviseurTerritorial;
                }
            }
            unset($affectation['sans_superviseur']);
            $affectation['superviseurs'] = array_values(array_unique($affectation['superviseurs'] ?: ['Non affecté']));
            $affectationsParColline[$collineId] = $affectation;
        }

        $classeur = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle('Avancement territorial');
        $feuille->mergeCells('A1:J1');
        $feuille->setCellValue('A1', 'RAPPORT D’AVANCEMENT DU RECENSEMENT ET DE LA GÉOLOCALISATION');
        $feuille->mergeCells('A2:J2');
        $feuille->setCellValue('A2', 'Détail des caféiculteurs et des parcelles géolocalisées par colline');
        $feuille->mergeCells('A3:J3');
        $periode = match (true) {
            $dateDebut && $dateFin => 'du ' . date('d/m/Y', strtotime($dateDebut)) . ' au ' . date('d/m/Y', strtotime($dateFin)),
            $dateDebut => 'à partir du ' . date('d/m/Y', strtotime($dateDebut)),
            $dateFin => "jusqu’au " . date('d/m/Y', strtotime($dateFin)),
            default => 'toutes dates',
        };
        $feuille->setCellValue('A3', 'Généré le ' . now()->format('d/m/Y à H:i') . ' | Période : ' . $periode);
        $feuille->fromArray([
            'Province',
            'Commune',
            'Zone',
            'Colline',
            'Enquêteurs affectés à la colline',
            'Superviseur(s) affecté(s) à la colline',
            'Caféiculteurs pré-enregistrés',
            'Caféiculteurs pré-enregistrés visités (questionnaire terminé)',
            'Nouveaux caféiculteurs sur le terrain',
            'Parcelles géolocalisées (tous les caféiculteurs)',
        ], null, 'A5');

        $ligne = 6;
        foreach ($syntheses['collines'] as $item) {
            $affectation = $affectationsParColline[$item['id']] ?? [
                'superviseurs' => ['Non affecté'],
                'enqueteurs' => [],
            ];
            $feuille->fromArray([
                $item['province'] ?? '',
                $item['commune'] ?? '',
                $item['zone'] ?? '',
                $item['nom'],
                implode(', ', $affectation['enqueteurs'] ?: ['Non affecté']),
                implode(', ', $affectation['superviseurs'] ?: ['Non affecté']),
                $item['pre_enregistres'],
                $item['pre_enregistres_visites'],
                $item['nouveaux_terrain'],
                $item['parcelles_geolocalisees'],
            ], null, "A{$ligne}");
            $ligne++;
        }

        $collines = $syntheses['collines'];
        $total = [
            'cafeiculteurs_pre_enregistres' => array_sum(array_column($collines, 'pre_enregistres')),
            'cafeiculteurs_pre_enregistres_visites' => array_sum(array_column($collines, 'pre_enregistres_visites')),
            'nouveaux_cafeiculteurs' => array_sum(array_column($collines, 'nouveaux_terrain')),
            'parcelles_geolocalisees' => array_sum(array_column($collines, 'parcelles_geolocalisees')),
        ];
        $feuille->fromArray([
            'TOTAL GÉNÉRAL',
            '',
            '',
            '',
            '',
            '',
            $total['cafeiculteurs_pre_enregistres'],
            $total['cafeiculteurs_pre_enregistres_visites'],
            $total['nouveaux_cafeiculteurs'],
            $total['parcelles_geolocalisees'],
        ], null, "A{$ligne}");
        $ligneNote = $ligne + 2;
        $feuille->mergeCells("A{$ligneNote}:J{$ligneNote}");
        $feuille->setCellValue(
            "A{$ligneNote}",
            'Méthodologie : les caféiculteurs sont comptés une seule fois par colline selon leur source. Un caféiculteur pré-enregistré est compté comme visité dès que toutes les questions obligatoires applicables sont répondues, même s’il ne possède aucune parcelle. Les parcelles géolocalisées comprennent toutes les parcelles disposant de coordonnées GPS ou d’un polygone.',
        );
        $feuille->getStyle("A{$ligneNote}:J{$ligneNote}")->getAlignment()->setWrapText(true);

        $feuille->getStyle('A1:J1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '14532D']],
            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $feuille->getStyle('A2:J2')->applyFromArray([
            'font' => ['size' => 12, 'color' => ['rgb' => '374151']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E8F5E9']],
        ]);
        $feuille->getStyle('A3:J3')->getFont()->setItalic(true)->getColor()->setRGB('6B7280');
        $feuille->getStyle('A5:J5')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1EB53A']],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);
        $feuille->getStyle("A6:J{$ligne}")->applyFromArray([
            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            'borders' => [
                'bottom' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_HAIR,
                    'color' => ['rgb' => 'D1D5DB'],
                ],
            ],
        ]);
        $feuille->getStyle("E6:F{$ligne}")->getAlignment()->setWrapText(true);
        $feuille->getStyle("G6:J{$ligne}")->getNumberFormat()->setFormatCode('#,##0');
        $feuille->getStyle("A{$ligne}:J{$ligne}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E8F5E9']],
            'borders' => [
                'top' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM,
                    'color' => ['rgb' => '1EB53A'],
                ],
            ],
        ]);
        $feuille->getStyle("A{$ligneNote}:J{$ligneNote}")->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '4B5563']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
        ]);
        $feuille->getStyle("A{$ligneNote}:J{$ligneNote}")->getAlignment()->setVertical(
            \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER
        );
        $feuille->getRowDimension(1)->setRowHeight(30);
        $feuille->getRowDimension(2)->setRowHeight(22);
        $feuille->getRowDimension(5)->setRowHeight(42);
        $feuille->getRowDimension($ligneNote)->setRowHeight(32);
        $feuille->setAutoFilter('A5:J' . max(5, $ligne - 1));
        $feuille->freezePane('A6');
        $feuille->setShowGridLines(false);
        foreach (['A' => 20, 'B' => 20, 'C' => 22, 'D' => 24, 'E' => 36, 'F' => 36, 'H' => 20] as $colonne => $largeur) {
            $feuille->getColumnDimension($colonne)->setWidth($largeur);
        }
        foreach (['G', 'I', 'J'] as $colonne) {
            $feuille->getColumnDimension($colonne)->setWidth(24);
        }
        $feuille->getPageSetup()
            ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $feuille->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 5);
        $feuille->getPageSetup()->setPrintArea("A1:J{$ligneNote}");
        $feuille->getPageMargins()->setTop(0.5)->setRight(0.3)->setLeft(0.3)->setBottom(0.5);

        $nomFichier = 'rapport_avancement_territorial_' . now()->format('Y-m-d_His') . '.xlsx';

        return response()->streamDownload(function () use ($classeur) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($classeur))->save('php://output');
        }, $nomFichier, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Données brutes — CSV complet avec tous les champs de
     * géolocalisation, pour traitement dans Excel/Power BI.
     */
    public function csv(Request $request)
    {
        set_time_limit(180);

        $parcelles = $this->parcellesFiltrees($request)->get();
        $collineIds = $parcelles->pluck('menage.colline_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
        $superviseursParColline = $this->superviseursParColline($collineIds);

        $nomFichier = 'donnees_brutes_' . now()->format('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($parcelles, $superviseursParColline) {
            $sortie = fopen('php://output', 'w');
            fwrite($sortie, "\xEF\xBB\xBF");

            fputcsv($sortie, [
                'Code ménage',
                'Caféiculteurs',
                'Type de caféiculteur',
                'CNI',
                'Téléphone',
                'Province',
                'Commune',
                'Zone',
                'Colline',
                'ID enquêteur',
                'Nom enquêteur',
                'ID superviseur',
                'Nom superviseur',
                'Latitude',
                'Longitude',
                'Altitude',
                'Superficie (ha)',
                'Géométrie',
                'Coordonnées polygone (JSON)',
                'Mode positionnement',
                'Mode acquisition',
                'Nombre de pieds',
                'État du verger',
                'Type',
                'Année mise en place',
                'Pièce justificative',
                'Notes',
                'Date de géolocalisation',
            ]);

            foreach ($parcelles as $parcelle) {
                $menage = $parcelle->menage;
                $polygone = $this->polygoneDe($parcelle);
                $estPolygone = is_array($polygone) && count($polygone) >= 3;

                fputcsv($sortie, [
                    $menage->code_menage,
                    trim($menage->prenom_chef_menage . ' ' . $menage->nom_chef_menage),
                    $menage->type_menage,
                    $menage->cni,
                    $menage->telephone,
                    $menage->colline?->zone?->commune?->province?->nom,
                    $menage->colline?->zone?->commune?->nom,
                    $menage->colline?->zone?->nom,
                    $menage->colline?->nom,
                    $parcelle->enqueteur_id ?? $menage->enqueteur_id,
                    $parcelle->enqueteur?->name ?? $menage->enqueteur?->name ?? 'Non affecté',
                    $superviseursParColline[$menage->colline_id]['id'] ?? null,
                    $superviseursParColline[$menage->colline_id]['name'] ?? 'Non affecté',
                    $estPolygone ? '' : $parcelle->latitude,
                    $estPolygone ? '' : $parcelle->longitude,
                    $this->altitudeParcelle($parcelle),
                    $this->superficieHectares($polygone),
                    $estPolygone ? ('Polygone (' . count($polygone) . ' sommets)') : 'Point',
                    $estPolygone ? json_encode(array_map(fn($s) => [
                        'latitude' => (float) $s['latitude'],
                        'longitude' => (float) $s['longitude'],
                        'altitude' => isset($s['altitude']) && $s['altitude'] !== null ? (float) $s['altitude'] : null,
                    ], $polygone), JSON_UNESCAPED_UNICODE) : '',
                    $parcelle->mode_positionnement,
                    $parcelle->mode_acquisition,
                    $parcelle->nombre_pieds,
                    $parcelle->etat_verger,
                    $parcelle->type,
                    $parcelle->annee_mise_en_place,
                    $parcelle->piece_justificative,
                    $parcelle->notes,
                    $parcelle->created_at->format('d/m/Y'),
                ]);
            }

            fclose($sortie);
        }, $nomFichier, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Données cartographiques — KML, pour ouverture directe dans
     * Google Earth. Polygone si capturé (avec altitude par sommet
     * quand disponible), sinon Point.
     */
    public function kml(Request $request)
    {
        $parcelles = $this->parcellesFiltrees($request)->get();

        $nomFichier = 'donnees_cartographiques_' . now()->format('Y-m-d_His') . '.kml';

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><kml xmlns="http://www.opengis.net/kml/2.2"></kml>');
        $document = $xml->addChild('Document');
        $document->addChild('name', 'Plantations de café géolocalisées — LNC Burundi');

        // Styles par catégorie d'altitude, définis une seule fois et
        // référencés par styleUrl sur chaque Placemark.
        $categories = [
            ['id' => 'altitude-basse', 'hex' => '2ecc71'],
            ['id' => 'altitude-moyenne', 'hex' => 'f1c40f'],
            ['id' => 'altitude-haute', 'hex' => 'e67e22'],
            ['id' => 'altitude-montagne', 'hex' => '8b4513'],
            ['id' => 'altitude-inconnue', 'hex' => '95a5a6'],
        ];

        foreach ($categories as $categorie) {
            $style = $document->addChild('Style');
            $style->addAttribute('id', $categorie['id']);

            $iconStyle = $style->addChild('IconStyle');
            $iconStyle->addChild('color', $this->couleurKml($categorie['hex']));
            $iconStyle->addChild('scale', '1.1');
            $iconStyle->addChild('Icon')->addChild('href', 'https://maps.google.com/mapfiles/kml/paddle/wht-blank.png');

            $lineStyle = $style->addChild('LineStyle');
            $lineStyle->addChild('color', $this->couleurKml($categorie['hex']));
            $lineStyle->addChild('width', '2');

            $polyStyle = $style->addChild('PolyStyle');
            $polyStyle->addChild('color', $this->couleurKml($categorie['hex'], '99')); // semi-transparent
        }

        foreach ($parcelles as $parcelle) {
            $menage = $parcelle->menage;
            $polygone = $this->polygoneDe($parcelle);
            $placemark = $document->addChild('Placemark');
            $nom = trim(($menage->prenom_chef_menage ?? '') . ' ' . ($menage->nom_chef_menage ?? ''));

            $placemark->addChild('name', htmlspecialchars($nom));

            $altitude = $this->altitudeParcelle($parcelle);
            $categorie = $this->categorieAltitude($altitude);
            $placemark->addChild('styleUrl', '#' . $categorie['id']);

            $altitudeTexte = $altitude !== null ? round($altitude) . ' m' : 'non mesurée';
            $superficieHa = $this->superficieHectares($polygone);
            $superficieTexte = $superficieHa !== null ? number_format($superficieHa, 2, ',', ' ') . ' ha' : 'non calculée';

            $description = sprintf(
                'Chef de ménage : %s | Code : %s | Province : %s | Commune : %s | Pieds de café : %s | Superficie : %s | État du verger : %s | Type : %s | Altitude : %s (%s)',
                trim($menage->prenom_chef_menage . ' ' . $menage->nom_chef_menage),
                $menage->code_menage,
                $menage->colline?->zone?->commune?->province?->nom,
                $menage->colline?->zone?->commune?->nom,
                $parcelle->nombre_pieds ?? '—',
                $superficieTexte,
                $parcelle->etat_verger ?? '—',
                $parcelle->type ?? '—',
                $altitudeTexte,
                $categorie['label'],
            );
            $placemark->addChild('description', htmlspecialchars($description));

            if (is_array($polygone) && count($polygone) >= 3) {
                $polygon = $placemark->addChild('Polygon');

                // Le polygone a-t-il une altitude exploitable sur tous les sommets ?
                $hasAltitude = collect($polygone)->every(
                    fn ($point) => isset($point['altitude']) && is_numeric($point['altitude'])
                );

                if ($hasAltitude) {
                    // Google Earth : altitude mesurée depuis le niveau de la mer
                    $polygon->addChild('altitudeMode', 'absolute');
                } else {
                    $polygon->addChild('altitudeMode', 'clampToGround');
                    $polygon->addChild('tessellate', '1');
                }

                $coordinates = [];
                foreach ($polygone as $point) {
                    $longitude = (float) $point['longitude'];
                    $latitude = (float) $point['latitude'];

                    $coordinates[] = $hasAltitude
                        ? sprintf('%.7f,%.7f,%.3f', $longitude, $latitude, (float) $point['altitude'])
                        : sprintf('%.7f,%.7f', $longitude, $latitude);
                }

                // Fermeture du LinearRing
                $coordinates[] = $coordinates[0];

                $outerBoundary = $polygon->addChild('outerBoundaryIs');
                $linearRing = $outerBoundary->addChild('LinearRing');
                $linearRing->addChild('coordinates', implode(' ', $coordinates));
            } elseif ($parcelle->latitude !== null && $parcelle->longitude !== null) {
                $point = $placemark->addChild('Point');

                if ($parcelle->altitude !== null) {
                    $point->addChild('extrude', '1');
                    $point->addChild('altitudeMode', 'absolute');
                    $point->addChild('coordinates', "{$parcelle->longitude},{$parcelle->latitude},{$parcelle->altitude}");
                } else {
                    $point->addChild('altitudeMode', 'clampToGround');
                    $point->addChild('coordinates', "{$parcelle->longitude},{$parcelle->latitude}");
                }
            }
        }

        return response($xml->asXML(), 200, [
            'Content-Type' => 'application/vnd.google-earth.kml+xml',
            'Content-Disposition' => "attachment; filename=\"{$nomFichier}\"",
        ]);
    }

    /**
     * Données géographiques — GeoJSON complet, pour SIG (QGIS) et
     * cartes web. Polygone si capturé (altitude par sommet quand
     * disponible), sinon Point.
     */
    public function geojson(Request $request)
    {
        $parcelles = $this->parcellesFiltrees($request)->get();

        $featureCollection = [
            'type' => 'FeatureCollection',
            'features' => $parcelles->map(function (Parcelle $parcelle) {
                $menage = $parcelle->menage;
                $altitude = $this->altitudeParcelle($parcelle);
                $categorie = $this->categorieAltitude($altitude);
                $couleurHex = '#' . $categorie['hex'];
                $geometrie = $this->geometrieParcelle($parcelle);
                $estPolygone = $geometrie['type'] === 'Polygon';

                $proprietesStyle = $estPolygone
                    ? ['stroke' => $couleurHex, 'stroke-width' => 2, 'stroke-opacity' => 1, 'fill' => $couleurHex, 'fill-opacity' => 0.4]
                    : ['marker-color' => $couleurHex, 'marker-symbol' => 'circle'];

                return [
                    'type' => 'Feature',
                    'geometry' => $geometrie,
                    'properties' => array_merge([
                        'code_menage' => $menage->code_menage,
                        'chef_menage' => trim($menage->prenom_chef_menage . ' ' . $menage->nom_chef_menage),
                        'type_menage' => $menage->type_menage,
                        'province' => $menage->colline?->zone?->commune?->province?->nom,
                        'commune' => $menage->colline?->zone?->commune?->nom,
                        'zone' => $menage->colline?->zone?->nom,
                        'colline' => $menage->colline?->nom,
                        'enqueteur' => $menage->enqueteur?->name,
                        'nombre_pieds' => $parcelle->nombre_pieds,
                        'superficie_ha' => $this->superficieHectares($this->polygoneDe($parcelle)),
                        'etat_verger' => $parcelle->etat_verger,
                        'type' => $parcelle->type ?? '—',
                        'altitude' => $altitude,
                        'categorie_altitude' => $categorie['label'],
                        'annee_mise_en_place' => $parcelle->annee_mise_en_place,
                        'mode_acquisition' => $parcelle->mode_acquisition,
                        'date_geolocalisation' => $parcelle->created_at->format('Y-m-d'),
                    ], $proprietesStyle),
                ];
            })->values(),
        ];

        $nomFichier = 'donnees_geographiques_' . now()->format('Y-m-d_His') . '.geojson';

        return response()->json($featureCollection)
            ->header('Content-Disposition', "attachment; filename=\"{$nomFichier}\"");
    }

    /**
     * Superficie en hectares d'un polygone (formule sphérique, rayon WGS84).
     * Accepte un tableau ou la valeur brute stockée (y compris double encodage).
     */
    private function superficieHectares(mixed $polygone): ?float
    {
        $polygone = $this->normaliserPolygone($polygone);

        if (! is_array($polygone) || count($polygone) < 3) {
            return null;
        }

        $coords = collect($polygone)
            ->map(function ($point) {
                if (is_array($point) && array_key_exists(0, $point) && array_key_exists(1, $point)) {
                    return [(float) $point[0], (float) $point[1]];
                }

                if (is_array($point) && isset($point['latitude'], $point['longitude'])) {
                    return [(float) $point['latitude'], (float) $point['longitude']];
                }

                return null;
            })
            ->filter()
            ->values();

        if ($coords->count() < 3) {
            return null;
        }

        // Rayon équatorial WGS84 (mètres)
        $rayonTerre = 6378137;
        $aire = 0.0;
        $n = $coords->count();

        for ($i = 0; $i < $n; $i++) {
            [$lat1, $lng1] = $coords[$i];
            [$lat2, $lng2] = $coords[($i + 1) % $n];

            $aire += deg2rad($lng2 - $lng1) * (2 + sin(deg2rad($lat1)) + sin(deg2rad($lat2)));
        }

        $aire = abs($aire * $rayonTerre * $rayonTerre / 2);

        return round($aire / 10000, 2); // m² → hectares
    }
}