<?php

namespace App\Http\Controllers;

use App\Models\Menage;
use App\Models\Parcelle;
use App\Models\Province;
use App\Models\Commune;
use App\Models\Zone;
use App\Models\Colline;
use App\Models\User;
use App\Models\SyncLog;
use App\Models\ReponseQuestionnaire;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class StatistiqueController extends Controller
{
    private const CLES_FILTRES = [
        'province_id',
        'commune_id',
        'zone_id',
        'colline_id',
        'enqueteur_id',
        'date_debut',
        'date_fin',
    ];

    /**
     * Accès national : super administrateur, administrateur,
     * superviseur national.
     */
    private function accesNational(User $user): bool
    {
        return $user->estSuperAdmin()
            || $user->estAdmin()
            || $user->role === 'superviseur_national';
    }

    /**
     * Retourne le ou les superviseurs correspondant à l'affectation
     * territoriale de chaque enquêteur.
     */
    private function superviseursParEnqueteur($enqueteurs): array
    {
        $superviseurs = User::query()
            ->whereIn('role', [
                'superviseur_national',
                'superviseur_provincial',
                'superviseur_communal',
            ])
            ->with(['collines:id', 'communes:id'])
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'province_id']);

        $collines = Colline::query()
            ->with('zone.commune')
            ->get(['id', 'zone_id'])
            ->keyBy('id');

        return $enqueteurs->mapWithKeys(function (User $enqueteur) use ($superviseurs, $collines) {
            $collinesEnqueteur = $enqueteur->collinesIds();
            $superviseursTrouves = collect();

            foreach ($collinesEnqueteur as $collineId) {
                $colline = $collines->get($collineId);
                $communeId = $colline?->zone?->commune?->id;
                $provinceId = $colline?->zone?->commune?->province_id;

                $superviseur = $superviseurs->first(function (User $user) use ($collineId, $communeId) {
                    return $user->role === 'superviseur_communal'
                        && ($user->collines->contains('id', $collineId)
                            || ($communeId && $user->communes->contains('id', $communeId)));
                });

                $superviseur ??= $superviseurs->first(
                    fn (User $user) => $user->role === 'superviseur_provincial'
                        && $provinceId
                        && (int) $user->province_id === (int) $provinceId
                );

                if ($superviseur) {
                    $superviseursTrouves->push($superviseur->name);
                }
            }

            if ($superviseursTrouves->isEmpty()) {
                $superviseurNational = $superviseurs->first(
                    fn (User $user) => $user->role === 'superviseur_national'
                );

                if ($superviseurNational) {
                    $superviseursTrouves->push($superviseurNational->name);
                }
            }

            return [$enqueteur->id => $superviseursTrouves->unique()->values()->implode(', ') ?: 'Non affecté'];
        })->all();
    }

    /**
     * Applique le périmètre territorial autorisé sur les ménages.
     */
    private function appliquerPorteeTerritoriale(
        Builder $query,
        User $user
    ): Builder {
        if ($this->accesNational($user)) {
            return $query;
        }

        if ($user->role === 'superviseur_provincial') {
            if (!$user->province_id) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereHas(
                'colline.zone.commune',
                fn (Builder $q) => $q->where(
                    'province_id',
                    $user->province_id
                )
            );
        }

        if ($user->role === 'superviseur_communal') {
            $collineIds = $user->collinesIdsAutorisees();

            if (empty($collineIds)) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where(function (Builder $q) use ($collineIds) {
                $q->whereIn('colline_id', $collineIds)
                    ->orWhereHas(
                        'collines',
                        fn (Builder $colline) => $colline->whereIn(
                            'collines.id',
                            $collineIds
                        )
                    );
            });
        }

        if ($user->role === 'enqueteur') {
            return $query->where('enqueteur_id', $user->id);
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Applique les filtres territoriaux et les dates.
     */
    private function appliquerFiltresMenage(
        Builder $query,
        Request $request,
        User $user,
        bool $avecDates = true
    ): Builder {
        $this->appliquerPorteeTerritoriale($query, $user);

        $filtres = $request->only(self::CLES_FILTRES);

        if (!empty($filtres['province_id'])) {
            $query->whereHas(
                'colline.zone.commune',
                fn (Builder $q) => $q->where(
                    'province_id',
                    $filtres['province_id']
                )
            );
        }

        if (!empty($filtres['commune_id'])) {
            $query->whereHas(
                'colline.zone',
                fn (Builder $q) => $q->where(
                    'commune_id',
                    $filtres['commune_id']
                )
            );
        }

        if (!empty($filtres['zone_id'])) {
            $query->whereHas(
                'colline',
                fn (Builder $q) => $q->where(
                    'zone_id',
                    $filtres['zone_id']
                )
            );
        }

        if (!empty($filtres['colline_id'])) {
            $query->where('colline_id', $filtres['colline_id']);
        }

        if (!empty($filtres['enqueteur_id'])) {
            $query->where('enqueteur_id', $filtres['enqueteur_id']);
        }

        if ($avecDates && !empty($filtres['date_debut'])) {
            $query->whereDate('created_at', '>=', $filtres['date_debut']);
        }

        if ($avecDates && !empty($filtres['date_fin'])) {
            $query->whereDate('created_at', '<=', $filtres['date_fin']);
        }

        return $query;
    }

    /**
     * Requête des ménages autorisés.
     */
    private function menagesFiltres(
        Request $request,
        User $user,
        bool $avecDates = true
    ): Builder {
        return $this->appliquerFiltresMenage(
            Menage::query(),
            $request,
            $user,
            $avecDates
        );
    }

    /**
     * Requête des parcelles appartenant aux ménages autorisés.
     */
    private function parcellesFiltrees(
        Request $request,
        User $user
    ): Builder {
        $menages = $this->menagesFiltres($request, $user, false);

        $query = Parcelle::query()->whereIn(
            'menage_id',
            (clone $menages)->select('menages.id')
        );

        $filtres = $request->only(self::CLES_FILTRES);

        if (!empty($filtres['date_debut'])) {
            $query->whereDate('parcelles.created_at', '>=', $filtres['date_debut']);
        }

        if (!empty($filtres['date_fin'])) {
            $query->whereDate('parcelles.created_at', '<=', $filtres['date_fin']);
        }

        return $query;
    }

    /**
     * Liste les enquêteurs accessibles selon le rôle.
     */
    private function enqueteursFiltres(User $user): Builder
    {
        $query = User::query()->where('role', 'enqueteur');

        if ($this->accesNational($user)) {
            return $query;
        }

        if ($user->role === 'superviseur_provincial') {
            if (!$user->province_id) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where(function (Builder $q) use ($user) {
                $q->where('province_id', $user->province_id)
                    ->orWhereHas(
                        'commune',
                        fn (Builder $commune) => $commune->where(
                            'province_id',
                            $user->province_id
                        )
                    )
                    ->orWhereHas(
                        'communes',
                        fn (Builder $commune) => $commune->where(
                            'province_id',
                            $user->province_id
                        )
                    )
                    ->orWhereHas(
                        'collines.zone.commune',
                        fn (Builder $commune) => $commune->where(
                            'province_id',
                            $user->province_id
                        )
                    );
            });
        }

        if ($user->role === 'superviseur_communal') {
            $collineIds = $user->collinesIdsAutorisees();

            if (empty($collineIds)) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereHas(
                'collines',
                fn (Builder $q) => $q->whereIn(
                    'collines.id',
                    $collineIds
                )
            );
        }

        if ($user->role === 'enqueteur') {
            return $query->whereKey($user->id);
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Retourne les listes géographiques autorisées.
     */
    private function listesGeographiques(User $user): array
    {
        $provinces = Province::query();
        $communes = Commune::query();
        $zones = Zone::query();
        $collines = Colline::query();

        if ($this->accesNational($user)) {
            return [
                'provinces' => $provinces->orderBy('nom')->get(['id', 'nom']),
                'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
                'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
                'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
            ];
        }

        if ($user->role === 'superviseur_provincial') {
            $provinceId = $user->province_id;

            if (!$provinceId) {
                return [
                    'provinces' => collect(),
                    'communes' => collect(),
                    'zones' => collect(),
                    'collines' => collect(),
                ];
            }

            $communes->where('province_id', $provinceId);

            $zones->whereHas(
                'commune',
                fn (Builder $q) => $q->where(
                    'province_id',
                    $provinceId
                )
            );

            $collines->whereHas(
                'zone.commune',
                fn (Builder $q) => $q->where(
                    'province_id',
                    $provinceId
                )
            );

            return [
                'provinces' => $provinces->whereKey($provinceId)->get(['id', 'nom']),
                'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
                'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
                'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
            ];
        }

        if ($user->role === 'superviseur_communal') {
            $communeIds = $user->communesIds();
            $collineIds = $user->collinesIdsAutorisees();

            $communes->whereIn('id', $communeIds);
            $zones->whereIn('commune_id', $communeIds);
            $collines->whereIn('id', $collineIds);

            $provinces->whereHas(
                'communes',
                fn (Builder $q) => $q->whereIn(
                    'communes.id',
                    $communeIds
                )
            );

            return [
                'provinces' => $provinces->orderBy('nom')->get(['id', 'nom']),
                'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
                'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
                'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
            ];
        }

        return [
            'provinces' => collect(),
            'communes' => collect(),
            'zones' => collect(),
            'collines' => collect(),
        ];
    }

    /**
     * Page principale des statistiques.
     */
    public function index(Request $request): Response
    {
        $user = auth()->user();

        $menages = $this->menagesFiltres($request, $user);
        $parcelles = $this->parcellesFiltrees($request, $user);
        $questionnaires = ReponseQuestionnaire::query()
            ->whereIn('menage_id', (clone $menages)->select('menages.id'));

        $filtres = $request->only(self::CLES_FILTRES);

        if (!empty($filtres['date_debut'])) {
            $questionnaires->whereDate(
                'reponses_questionnaire.created_at',
                '>=',
                $filtres['date_debut']
            );
        }

        if (!empty($filtres['date_fin'])) {
            $questionnaires->whereDate(
                'reponses_questionnaire.created_at',
                '<=',
                $filtres['date_fin']
            );
        }

        // ----------------------------------------------------
        // INDICATEURS PRINCIPAUX
        // ----------------------------------------------------

        $statistiquesParcelle = (clone $parcelles)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN 1 ELSE 0 END) as geolocalisees, COALESCE(SUM(nombre_pieds), 0) as pieds')
            ->first();

        $totalParcelles = (int) ($statistiquesParcelle->total ?? 0);
        $parcellesGeolocalisees = (int) ($statistiquesParcelle->geolocalisees ?? 0);
        $totalPieds = (int) ($statistiquesParcelle->pieds ?? 0);

        $totalQuestionnaires = (int) (clone $questionnaires)
            ->selectRaw('COUNT(DISTINCT menage_id) as total')
            ->value('total');

        $questionnairesTermines = (int) (clone $questionnaires)
            ->whereHas('menage', fn (Builder $q) => $q->where('statut', 'termine'))
            ->selectRaw('COUNT(DISTINCT menage_id) as total')
            ->value('total');

        // ----------------------------------------------------
        // MENAGES PAR STATUT
        // ----------------------------------------------------

        $menagesParStatut = (clone $menages)
            ->select('statut', DB::raw('COUNT(*) as total'))
            ->groupBy('statut')
            ->orderBy('statut')
            ->get();

        // Le total est déduit du regroupement précédent : une requête de moins.
        $totalMenages = (int) $menagesParStatut->sum('total');

        // ----------------------------------------------------
        // STATISTIQUES PAR PROVINCE
        // ----------------------------------------------------

        $statistiquesProvinces = (clone $menages)
            ->join('collines', 'menages.colline_id', '=', 'collines.id')
            ->join('zones', 'collines.zone_id', '=', 'zones.id')
            ->join('communes', 'zones.commune_id', '=', 'communes.id')
            ->join('provinces', 'communes.province_id', '=', 'provinces.id')
            ->select(
                'provinces.id',
                'provinces.nom',
                DB::raw('COUNT(DISTINCT menages.id) as total_menages')
            )
            ->groupBy('provinces.id', 'provinces.nom')
            ->orderBy('provinces.nom')
            ->get();

        // ----------------------------------------------------
        // STATISTIQUES PAR ENQUETEUR
        // ----------------------------------------------------

        $listeEnqueteurs = $this->enqueteursFiltres($user)
            ->select('users.id', 'users.name', 'users.actif')
            ->with('collines:id')
            ->orderBy('users.name')
            ->get();

        $superviseursParEnqueteur = $this->superviseursParEnqueteur($listeEnqueteurs);

        // Agrégations globales : évite 3 requêtes par enquêteur.
        $menagesParEnqueteur = (clone $menages)
            ->select('enqueteur_id', DB::raw('COUNT(*) as total_menages'))
            ->whereNotNull('enqueteur_id')
            ->groupBy('enqueteur_id')
            ->get()
            ->keyBy('enqueteur_id');

        $menagesParEnqueteurSource = (clone $menages)
            ->select('enqueteur_id', 'source', DB::raw('COUNT(*) as total'))
            ->whereNotNull('enqueteur_id')
            ->groupBy('enqueteur_id', 'source')
            ->get()
            ->groupBy('enqueteur_id');

        $parcellesParEnqueteur = (clone $parcelles)
            ->join('menages', 'parcelles.menage_id', '=', 'menages.id')
            ->selectRaw(
                'COALESCE(parcelles.enqueteur_id, menages.enqueteur_id) as enqueteur_id'
            )
            ->selectRaw(
                'COUNT(parcelles.id) as total_parcelles, COALESCE(SUM(parcelles.nombre_pieds), 0) as total_pieds'
            )
            ->whereRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id) IS NOT NULL')
            ->groupByRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id)')
            ->get()
            ->keyBy('enqueteur_id');

        $questionnairesParEnqueteur = (clone $questionnaires)
            ->join('menages', 'reponses_questionnaire.menage_id', '=', 'menages.id')
            ->selectRaw(
                'COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id) as enqueteur_id'
            )
            ->selectRaw('COUNT(DISTINCT reponses_questionnaire.menage_id) as total_questionnaires')
            ->selectRaw("COUNT(DISTINCT CASE WHEN menages.statut = 'termine' THEN reponses_questionnaire.menage_id END) as questionnaires_termines")
            ->whereRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id) IS NOT NULL')
            ->groupByRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id)')
            ->get()
            ->keyBy('enqueteur_id');

        $derniereActivite = collect();

        // Jours distincts pendant lesquels l'enquêteur a réalisé une activité.
        $joursActiviteParEnqueteur = [];
        $ajouterJoursActivite = function ($lignes) use (&$joursActiviteParEnqueteur): void {
            foreach ($lignes as $ligne) {
                if ($ligne->enqueteur_id && $ligne->date_activite) {
                    $joursActiviteParEnqueteur[$ligne->enqueteur_id][] = Carbon::parse($ligne->date_activite)->toDateString();
                }
            }
        };

        $ajouterJoursActivite((clone $menages)
            ->select('enqueteur_id', DB::raw('created_at as date_activite'))
            ->whereNotNull('enqueteur_id')
            ->whereNotNull('created_at')
            ->get());

        $parcellesAvecDates = (clone $parcelles)
            ->join('menages', 'parcelles.menage_id', '=', 'menages.id')
            ->selectRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id) as enqueteur_id, parcelles.created_at as date_activite')
            ->whereRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id) IS NOT NULL')
            ->whereNotNull('parcelles.created_at')
            ->get();
        $ajouterJoursActivite($parcellesAvecDates);

        $ajouterJoursActivite((clone $questionnaires)
            ->join('menages', 'reponses_questionnaire.menage_id', '=', 'menages.id')
            ->selectRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id) as enqueteur_id, reponses_questionnaire.created_at as date_activite')
            ->whereRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id) IS NOT NULL')
            ->whereNotNull('reponses_questionnaire.created_at')
            ->get());

        foreach ([
            (clone $menages)->select('enqueteur_id', DB::raw('MAX(COALESCE(date_derniere_activite, updated_at)) as derniere_activite'))->whereNotNull('enqueteur_id')->groupBy('enqueteur_id')->get(),
            (clone $parcelles)->join('menages', 'parcelles.menage_id', '=', 'menages.id')->selectRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id) as enqueteur_id, MAX(parcelles.updated_at) as derniere_activite')->whereRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id) IS NOT NULL')->groupByRaw('COALESCE(parcelles.enqueteur_id, menages.enqueteur_id)')->get(),
            (clone $questionnaires)->join('menages', 'reponses_questionnaire.menage_id', '=', 'menages.id')->selectRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id) as enqueteur_id, MAX(reponses_questionnaire.updated_at) as derniere_activite')->whereRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id) IS NOT NULL')->groupByRaw('COALESCE(reponses_questionnaire.enqueteur_id, menages.enqueteur_id)')->get(),
        ] as $activites) {
            foreach ($activites as $activite) {
                if (!$activite->derniere_activite) {
                    continue;
                }
                $ancienne = $derniereActivite->get($activite->enqueteur_id);
                if (!$ancienne || Carbon::parse($activite->derniere_activite)->gt(Carbon::parse($ancienne))) {
                    $derniereActivite->put($activite->enqueteur_id, $activite->derniere_activite);
                }
            }
        }

        $statistiquesEnqueteurs = $listeEnqueteurs->map(function (User $enqueteur) use (
            $menagesParEnqueteur,
            $menagesParEnqueteurSource,
            $parcellesParEnqueteur,
            $questionnairesParEnqueteur,
            $derniereActivite,
            $joursActiviteParEnqueteur,
            $parcellesAvecDates,
            $superviseursParEnqueteur,
        ) {
            $statsMenages = $menagesParEnqueteur->get($enqueteur->id);
            $statsSources = $menagesParEnqueteurSource->get($enqueteur->id, collect())->keyBy('source');
            $statsParcelles = $parcellesParEnqueteur->get($enqueteur->id);
            $statsQuestionnaires = $questionnairesParEnqueteur->get($enqueteur->id);
            $derniere = $derniereActivite->get($enqueteur->id);
            $nombreJoursActivite = collect($joursActiviteParEnqueteur[$enqueteur->id] ?? [])->unique()->count();
            $nombreJoursParcelles = $parcellesAvecDates
                ->where('enqueteur_id', $enqueteur->id)
                ->pluck('date_activite')
                ->map(fn ($date) => Carbon::parse($date)->toDateString())
                ->unique()
                ->count();
            $moyenneParcellesParJour = $nombreJoursParcelles > 0
                ? round(((int) ($statsParcelles->total_parcelles ?? 0)) / $nombreJoursParcelles, 2)
                : 0;
            $etatActivite = !$derniere
                ? 'Aucune activité'
                : (Carbon::parse($derniere)->gte(now()->subDays(7)) ? 'Actif récent' : 'À relancer');

            return [
                'id' => $enqueteur->id,
                'nom' => $enqueteur->name,
                'superviseur' => $superviseursParEnqueteur[$enqueteur->id] ?? 'Non affecté',
                'actif' => (bool) $enqueteur->actif,
                'total_menages' => (int) ($statsMenages->total_menages ?? 0),
                'total_pre_enregistres' => (int) ($statsSources->get('pre_enregistre')->total ?? 0),
                'total_terrain' => (int) ($statsSources->get('terrain')->total ?? 0),
                'total_parcelles' => (int) ($statsParcelles->total_parcelles ?? 0),
                'total_pieds' => (int) ($statsParcelles->total_pieds ?? 0),
                'nombre_jours_activite' => $nombreJoursActivite,
                'moyenne_parcelles_par_jour' => $moyenneParcellesParJour,
                'total_questionnaires' => (int) ($statsQuestionnaires->total_questionnaires ?? 0),
                'questionnaires_termines' => (int) ($statsQuestionnaires->questionnaires_termines ?? 0),
                'derniere_activite' => $derniere,
                'etat_activite' => $etatActivite,
            ];
        })->values();

        // ----------------------------------------------------
        // ENQUETEURS ACTIFS ET INACTIFS
        // ----------------------------------------------------

        $enqueteursActifs = $listeEnqueteurs
            ->filter(fn (User $u) => (bool) $u->actif)
            ->values()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
            ]);

        $enqueteursInactifs = $listeEnqueteurs
            ->filter(fn (User $u) => !(bool) $u->actif)
            ->values()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
            ]);

        // ----------------------------------------------------
        // REPARTITIONS DES PARCELLES
        // ----------------------------------------------------

        $repartitionEtatVerger = (clone $parcelles)
            ->select('etat_verger', DB::raw('COUNT(*) as total'))
            ->groupBy('etat_verger')
            ->orderBy('etat_verger')
            ->get();

        $repartitionPositionnement = (clone $parcelles)
            ->select('mode_positionnement', DB::raw('COUNT(*) as total'))
            ->groupBy('mode_positionnement')
            ->orderBy('mode_positionnement')
            ->get();

        $repartitionAcquisition = (clone $parcelles)
            ->select('mode_acquisition', DB::raw('COUNT(*) as total'))
            ->groupBy('mode_acquisition')
            ->orderBy('mode_acquisition')
            ->get();

        $repartitionTypeParcelle = (clone $parcelles)
            ->select('type_parcelle', DB::raw('COUNT(*) as total'))
            ->groupBy('type_parcelle')
            ->orderBy('type_parcelle')
            ->get();

        // ----------------------------------------------------
        // EVOLUTION HEBDOMADAIRE DES MENAGES (portable)
        // ----------------------------------------------------

        $evolutionHebdomadaire = (clone $menages)
            ->get(['created_at'])
            ->filter(fn (Menage $menage) => $menage->created_at)
            ->groupBy(fn (Menage $menage) => Carbon::parse($menage->created_at)->startOfWeek()->toDateString())
            ->map(fn ($lignes, $semaine) => ['semaine' => $semaine, 'total' => $lignes->count()])
            ->sortBy('semaine')
            ->values();

        // ----------------------------------------------------
        // SYNCHRONISATIONS
        // ----------------------------------------------------

        $syncLogs = SyncLog::query();

        if (!$this->accesNational($user)) {
            if ($user->role === 'enqueteur') {
                $syncLogs->where('enqueteur_id', $user->id);
            } else {
                $idsEnqueteurs = (clone $this->enqueteursFiltres($user))
                    ->select('users.id');

                $syncLogs->whereIn('enqueteur_id', $idsEnqueteurs);
            }
        }

        $statistiquesSynchronisation = $syncLogs
            ->select('statut', DB::raw('COUNT(*) as total'))
            ->groupBy('statut')
            ->orderBy('statut')
            ->get();

        // ----------------------------------------------------
        // ENQUETEURS AFFECTES A LA COLLINE SELECTIONNEE
        // ----------------------------------------------------

        $enqueteursColline = collect();

        if ($request->filled('colline_id')) {
            $collineId = $request->input('colline_id');

            $idsEnqueteursColline = DB::table('colline_user')
                ->where('colline_id', $collineId)
                ->pluck('user_id');

            $enqueteursColline = $listeEnqueteurs
                ->whereIn('id', $idsEnqueteursColline)
                ->values()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'actif' => (bool) $u->actif,
                ]);
        }

        // ----------------------------------------------------
        // LISTES GEOGRAPHIQUES
        // ----------------------------------------------------

        $geographie = $this->listesGeographiques($user);

        // ----------------------------------------------------
        // REPONSE INERTIA
        // ----------------------------------------------------

        return Inertia::render('Statistiques/Index', [
            'filtres' => $request->only(self::CLES_FILTRES),

            'indicateurs' => [
                'total_menages' => $totalMenages,
                'total_parcelles' => $totalParcelles,
                'parcelles_geolocalisees' => $parcellesGeolocalisees,
                'total_pieds' => (int) $totalPieds,
                'total_questionnaires' => $totalQuestionnaires,
                'questionnaires_termines' => $questionnairesTermines,
            ],

            'menagesParStatut' => $menagesParStatut,
            'statistiquesProvinces' => $statistiquesProvinces,
            'statistiquesEnqueteurs' => $statistiquesEnqueteurs,

            'enqueteursActifs' => $enqueteursActifs,
            'enqueteursInactifs' => $enqueteursInactifs,

            'totalEnqueteurs' => $listeEnqueteurs->count(),
            'totalEnqueteursActifs' => $enqueteursActifs->count(),
            'totalEnqueteursInactifs' => $enqueteursInactifs->count(),

            'repartitionEtatVerger' => $repartitionEtatVerger,
            'repartitionPositionnement' => $repartitionPositionnement,
            'repartitionAcquisition' => $repartitionAcquisition,
            'repartitionTypeParcelle' => $repartitionTypeParcelle,

            'evolutionHebdomadaire' => $evolutionHebdomadaire,
            'statistiquesSynchronisation' => $statistiquesSynchronisation,
            'enqueteursColline' => $enqueteursColline,

            'provinces' => $geographie['provinces'],
            'communes' => $geographie['communes'],
            'zones' => $geographie['zones'],
            'collines' => $geographie['collines'],
        ]);
    }
}
