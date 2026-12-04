<?php

namespace App\Http\Controllers;

use App\Models\Colline;
use App\Models\Commune;
use App\Models\Province;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserController extends Controller
{
   
public function index(Request $request): Response
{
    $this->authorize('viewAny', User::class);

    // Paramètres autorisés pour le tri et la pagination
    $perPage = (int) $request->query('per_page', 10);
    $perPage = in_array($perPage, [10, 25, 50, 100], true)
        ? $perPage
        : 10;

    $sortBy = $request->query('sort_by', 'name');
    $sortBy = in_array(
        $sortBy,
        ['name', 'email', 'role', 'created_at'],
        true
    ) ? $sortBy : 'name';

    $sortDir = $request->query('sort_dir', 'asc');
    $sortDir = in_array($sortDir, ['asc', 'desc'], true)
        ? $sortDir
        : 'asc';

    $roles = [
        'admin',
        'superviseur_national',
        'superviseur_provincial',
        'superviseur_communal',
        'enqueteur',
    ];

    $query = $this->utilisateursVisiblesPour($request->user());

    $query
        ->select([
            'id',
            'name',
            'email',
            'role',
            'province_id',
            'commune_id',
            'actif',
            'is_super_admin',
            'superviseur_id',
            'affectation_confirmee_at',
            'affectation_confirmee_par',
            'created_at',
        ])
        ->with([
            'province:id,nom',
            'commune:id,nom',
            'communes:id,nom,province_id',
            'communes.province:id,nom',
            'superviseurResponsable:id,name,role',
            'affectationConfirmeePar:id,name',
            'enqueteursAffectes:id,name,superviseur_id,affectation_confirmee_at,actif',
        ])
        ->withCount(['collines', 'enqueteursAffectes']);

    // Recherche par nom, e-mail ou identifiant
    $recherche = trim((string) $request->query('q', ''));

    if ($recherche !== '') {
        $query->where(function ($q) use ($recherche) {
            $rechercheMinuscule = mb_strtolower($recherche);
            $q->whereRaw('LOWER(name) LIKE ?', ["%{$rechercheMinuscule}%"])
                ->orWhereRaw('LOWER(email) LIKE ?', ["%{$rechercheMinuscule}%"]);

            if (ctype_digit($recherche)) {
                $q->orWhere('id', (int) $recherche);
            }
        });
    }

    // Filtre par rôle
    $role = $request->query('role');

    if (in_array($role, $roles, true)) {
        $query->where('role', $role);
    } else {
        $role = '';
    }

    // Filtre par statut : actif ou désactivé
    $actif = $request->query('actif');

    if (in_array($actif, ['0', '1'], true)) {
        $query->where('actif', (int) $actif);
    } else {
        $actif = '';
    }

    // Filtre géographique
    $provinceId = $request->query('province_id');
    $communeId = $request->query('commune_id');

    if (ctype_digit((string) $provinceId) && (int) $provinceId > 0) {
        $provinceId = (int) $provinceId;
        $query->where(function ($q) use ($provinceId) {
            $q->where('province_id', $provinceId)
                ->orWhereHas('commune', fn ($commune) => $commune->where('province_id', $provinceId))
                ->orWhereHas('communes', fn ($commune) => $commune->where('province_id', $provinceId))
                ->orWhereHas('collines.zone.commune', fn ($commune) => $commune->where('province_id', $provinceId));
        });
    } else {
        $provinceId = '';
    }

    if (ctype_digit((string) $communeId) && (int) $communeId > 0) {
        $communeId = (int) $communeId;
        $query->where(function ($q) use ($communeId) {
            $q->where('commune_id', $communeId)
                ->orWhereHas('communes', fn ($commune) => $commune->whereKey($communeId))
                ->orWhereHas('collines.zone', fn ($zone) => $zone->where('commune_id', $communeId));
        });
    } else {
        $communeId = '';
    }

    $utilisateurs = $query
        ->orderBy($sortBy, $sortDir)
        ->orderBy('id')
        ->paginate($perPage)
        ->withQueryString();

    $utilisateurs->getCollection()->each(function (User $cible) use ($request): void {
        $cible->setAttribute('est_superviseur', $cible->estSuperviseur());
        $cible->setAttribute(
            'peut_modifier',
            $request->user()->can('update', $cible),
        );
        $cible->setAttribute(
            'peut_desactiver',
            $request->user()->can('delete', $cible),
        );
        $cible->setAttribute(
            'peut_confirmer_affectation',
            $cible->estEnqueteur()
                && $cible->actif
                && $cible->affectation_confirmee_at === null
                && $request->user()->estSuperviseur()
                && $this->superviseurPeutConfirmerEnqueteur(
                    $request->user(),
                    $cible,
                    $cible->collinesIds(),
                ),
        );
        $cible->setAttribute(
            'peut_associer_superviseur',
            $cible->estEnqueteur() && $request->user()->estAdmin(),
        );
        $cible->setAttribute(
            'superviseur_responsable',
            $cible->superviseurResponsable?->only(['id', 'name', 'role']),
        );
        $enqueteursAssocies = $cible->enqueteursAffectes;
        $enqueteursAConfirmer = (int) $enqueteursAssocies
            ->where('actif', true)
            ->whereNull('affectation_confirmee_at')
            ->count();

        if (
            $cible->estSuperviseur()
            && (int) $cible->id === (int) $request->user()->id
            && $cible->role === 'superviseur_provincial'
        ) {
            $enqueteursAConfirmer = $this->enqueteursAConfirmerPour($cible)->count();
        }

        $cible->setAttribute(
            'enqueteurs_a_confirmer',
            $enqueteursAConfirmer,
        );
        $cible->setAttribute(
            'enqueteurs_associes',
            $enqueteursAssocies
                ->map(fn (User $enqueteur): array => [
                    'id' => $enqueteur->id,
                    'name' => $enqueteur->name,
                    'actif' => $enqueteur->actif,
                    'confirmee' => $enqueteur->affectation_confirmee_at !== null,
                ])
                ->values(),
        );
    });

    return Inertia::render('Utilisateurs/Index', [
        'utilisateurs' => $utilisateurs,
        'superviseurs' => $request->user()->estAdmin()
            ? User::query()
                ->where('actif', true)
                ->whereIn('role', [
                    'superviseur_national',
                    'superviseur_provincial',
                    'superviseur_communal',
                ])
                ->orderBy('role')
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'province_id'])
            : [],
        'peutGerer' => $request->user()->estAdmin(),
        'peutModifier' => $request->user()->estAdmin() || $request->user()->estSuperviseur(),
        'peutDesactiver' => $request->user()->estAdmin() || $request->user()->estSuperviseur(),
        'peutAjouter' => $request->user()->estAdmin() || $request->user()->estSuperviseur(),
        'roles' => $this->roles(),
        'provinces' => Province::when(
            $request->user()->role === 'superviseur_provincial',
            fn ($query) => $query->whereKey($request->user()->province_id)
        )->orderBy('nom')->get(['id', 'nom']),
        'communes' => Commune::orderBy('nom')->get([
            'id',
            'nom',
            'province_id',
        ])->when(
            $request->user()->role === 'superviseur_provincial',
            fn ($communes) => $communes->where('province_id', $request->user()->province_id)->values()
        ),
        'filters' => [
            'q' => $recherche,
            'role' => $role,
            'actif' => $actif,
            'province_id' => (string) $provinceId,
            'commune_id' => (string) $communeId,
            'per_page' => $perPage,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
        ],
    ]);
}


    public function create(): Response
    {
        $this->authorize('create', User::class);

        return Inertia::render('Utilisateurs/Creer', $this->donneesFormulaire(request()->user()));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', User::class);

        $donnees = $this->valider($request);
        $donnees = $this->normaliserPorteeTerritoriale($request->user(), $donnees);
        $superviseurId = $donnees['role'] === 'enqueteur' && $request->user()->estSuperviseur()
            ? $request->user()->id
            : null;

        DB::transaction(function () use ($donnees, $superviseurId): void {
            $utilisateur = User::create([
                ...Arr::except($donnees, ['communes_ids', 'collines_ids', 'password']),
                'password' => bcrypt($donnees['password']),
                'superviseur_id' => $superviseurId,
            ]);

            $utilisateur->collines()->sync(
                in_array($donnees['role'], ['enqueteur', 'superviseur_communal'], true)
                    ? ($donnees['collines_ids'] ?? [])
                    : []
            );
            $utilisateur->communes()->sync(
                $donnees['role'] === 'superviseur_communal' ? ($donnees['communes_ids'] ?? []) : []
            );
        });

        return redirect()->route('utilisateurs.index')->with('succes', 'Compte créé.');
    }

    public function edit(User $utilisateur): Response
    {
        $this->authorize('update', $utilisateur);

        $collinesIds = $utilisateur->role === 'superviseur_communal'
            ? $utilisateur->collinesIdsAutorisees()
            : $utilisateur->collinesIds();

        if (request()->user()->role === 'superviseur_provincial') {
            $collinesIds = Colline::whereIn('id', $collinesIds)
                ->whereHas('zone.commune', fn ($query) => $query->where('province_id', request()->user()->province_id))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } elseif (request()->user()->role === 'superviseur_communal') {
            $collinesIds = array_values(array_intersect(
                $collinesIds,
                request()->user()->collinesIdsAutorisees(),
            ));
        }

        return Inertia::render('Utilisateurs/Modifier', [
            'utilisateur' => [
                ...$utilisateur->only(['id', 'name', 'email', 'role', 'province_id', 'commune_id']),
                'collines_ids' => $collinesIds,
                'communes_ids' => $utilisateur->communesIds(),
            ],
            ...$this->donneesFormulaire(request()->user()),
        ]);
    }

    public function update(Request $request, User $utilisateur): RedirectResponse
    {
        $this->authorize('update', $utilisateur);

        $donnees = $this->valider($request, $utilisateur->id);
        $donnees = $this->normaliserPorteeTerritoriale($request->user(), $donnees, $utilisateur);
        $superviseurId = $donnees['role'] === 'enqueteur'
            ? ($utilisateur->estEnqueteur()
                ? $utilisateur->superviseur_id
                : ($request->user()->estSuperviseur() ? $request->user()->id : null))
            : null;

        if ($utilisateur->enqueteursAffectes()->exists()) {
            $perimetreModifie = match ($utilisateur->role) {
                'superviseur_provincial' => (int) $utilisateur->province_id
                    !== (int) ($donnees['province_id'] ?? 0),
                'superviseur_communal' => $this->collinesDifferentes(
                    $utilisateur->collinesIdsAutorisees(),
                    $donnees['collines_ids'] ?? [],
                ),
                default => false,
            };

            if ($donnees['role'] !== $utilisateur->role || $perimetreModifie) {
                throw ValidationException::withMessages([
                    'role' => 'Transférez d’abord les enquêteurs associés avant de modifier le rôle ou le périmètre de ce superviseur.',
                ]);
            }
        }

        if ($superviseurId !== null) {
            $superviseur = User::query()->findOrFail($superviseurId);
            if (! $this->superviseurCouvreCollines($superviseur, $donnees['collines_ids'] ?? [])) {
                throw ValidationException::withMessages([
                    'collines_ids' => 'Les nouvelles collines ne correspondent plus au périmètre du superviseur associé. Demandez à l’administration de réaffecter cet enquêteur.',
                ]);
            }
        }

        DB::transaction(function () use ($utilisateur, $donnees, $superviseurId): void {
            $utilisateur->update([
                'name' => $donnees['name'],
                'email' => $donnees['email'],
                'role' => $donnees['role'],
                'province_id' => $donnees['province_id'] ?? null,
                'commune_id' => $donnees['commune_id'] ?? null,
                'superviseur_id' => $superviseurId,
                ...($utilisateur->superviseur_id !== $superviseurId
                    ? [
                        'affectation_confirmee_at' => null,
                        'affectation_confirmee_par' => null,
                    ]
                    : []),
                ...(filled($donnees['password'] ?? null) ? ['password' => bcrypt($donnees['password'])] : []),
            ]);

            $utilisateur->collines()->sync(
                in_array($donnees['role'], ['enqueteur', 'superviseur_communal'], true)
                    ? ($donnees['collines_ids'] ?? [])
                    : []
            );
            $utilisateur->communes()->sync(
                $donnees['role'] === 'superviseur_communal' ? ($donnees['communes_ids'] ?? []) : []
            );
        });

        return redirect()->route('utilisateurs.index')->with('succes', 'Compte mis à jour.');
    }

    public function associerSuperviseur(Request $request, User $utilisateur): RedirectResponse
    {
        abort_unless($request->user()->estAdmin(), 403);
        abort_unless($utilisateur->estEnqueteur(), 404);

        $donnees = $request->validate([
            'superviseur_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('actif', true)
                    ->whereIn('role', [
                        'superviseur_national',
                        'superviseur_provincial',
                        'superviseur_communal',
                    ])),
            ],
        ]);
        $superviseur = User::query()->findOrFail($donnees['superviseur_id']);

        DB::transaction(function () use ($utilisateur, $superviseur): void {
            $enqueteur = User::query()->lockForUpdate()->findOrFail($utilisateur->id);

            if (! $this->superviseurCouvreCollines($superviseur, $enqueteur->collinesIds())) {
                throw ValidationException::withMessages([
                    'superviseur_id' => 'Le périmètre du superviseur ne couvre pas toutes les collines affectées à cet enquêteur.',
                ]);
            }

            $enqueteur->update([
                'superviseur_id' => $superviseur->id,
                'affectation_confirmee_at' => null,
                'affectation_confirmee_par' => null,
            ]);
        });

        return back()->with('succes', "L’enquêteur {$utilisateur->name} est associé au superviseur {$superviseur->name}. Sa confirmation est en attente.");
    }

    public function confirmerAffectation(Request $request, User $utilisateur): RedirectResponse
    {
        abort_unless($request->user()->estSuperviseur(), 403);
        abort_unless($utilisateur->estEnqueteur(), 404);

        $nouvelleAffectation = DB::transaction(function () use ($request, $utilisateur): bool {
            $enqueteur = User::query()->lockForUpdate()->findOrFail($utilisateur->id);
            $collinesEnqueteur = $enqueteur->collinesIds();

            if (
                $enqueteur->superviseur_id !== null
                && (int) $enqueteur->superviseur_id !== (int) $request->user()->id
                && ! $this->superviseurPeutConfirmerEnqueteur(
                    $request->user(),
                    $enqueteur,
                    $collinesEnqueteur,
                )
            ) {
                abort(403, 'Vous ne pouvez confirmer que les enquêteurs de votre périmètre.');
            }

            if (! $enqueteur->actif) {
                throw ValidationException::withMessages([
                    'affectation' => 'Le compte de cet enquêteur est désactivé.',
                ]);
            }

            if ($enqueteur->affectation_confirmee_at !== null) {
                throw ValidationException::withMessages([
                    'affectation' => 'Cette association a déjà été confirmée.',
                ]);
            }

            if (! $this->superviseurPeutConfirmerEnqueteur(
                $request->user(),
                $enqueteur,
                $collinesEnqueteur,
            )) {
                throw ValidationException::withMessages([
                    'affectation' => 'Le périmètre de cet enquêteur ne correspond plus au vôtre. Contactez l’administration.',
                ]);
            }

            $nouvelleAffectation = $enqueteur->superviseur_id === null;
            $attributs = [
                'affectation_confirmee_at' => now(),
                'affectation_confirmee_par' => $request->user()->id,
            ];
            if ($nouvelleAffectation) {
                $attributs['superviseur_id'] = $request->user()->id;
            }
            $enqueteur->update($attributs);

            return $nouvelleAffectation;
        });

        return back()->with(
            'succes',
            $nouvelleAffectation
                ? "L’enquêteur {$utilisateur->name} vous a été associé et son affectation est confirmée."
                : "L’association de {$utilisateur->name} a été confirmée.",
        );
    }

    public function confirmerEnqueteursAffectes(Request $request): RedirectResponse
    {
        $superviseur = $request->user();
        abort_unless($superviseur->estSuperviseur(), 403);

        $nombreConfirme = DB::transaction(function () use ($superviseur): int {
            $enqueteurs = $this->enqueteursAConfirmerPour($superviseur, true);

            if ($enqueteurs->isEmpty()) {
                throw ValidationException::withMessages([
                    'affectation' => 'Aucun enquêteur actif en attente de confirmation ne vous est associé.',
                ]);
            }

            $horsPerimetre = $enqueteurs
                ->filter(fn (User $enqueteur): bool => ! $this->superviseurCouvreCollines(
                    $superviseur,
                    $this->collinesPourConfirmation($enqueteur),
                ))
                ->pluck('id');

            if ($horsPerimetre->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'affectation' => 'Certains enquêteurs dépassent votre périmètre (IDs : '
                        .$horsPerimetre->implode(', ').'). Contactez l’administration.',
                ]);
            }

            $dateConfirmation = now();
            foreach ($enqueteurs as $enqueteur) {
                $enqueteur->update([
                    'superviseur_id' => $enqueteur->superviseur_id ?? $superviseur->id,
                    'affectation_confirmee_at' => $dateConfirmation,
                    'affectation_confirmee_par' => $superviseur->id,
                ]);
            }

            return $enqueteurs->count();
        });

        return back()->with(
            'succes',
            "{$nombreConfirme} affectation(s) d’enquêteur(s) confirmée(s).",
        );
    }

    public function basculerStatut(User $utilisateur): RedirectResponse
    {
        $this->authorize('delete', $utilisateur);

        $utilisateur->update(['actif' => ! $utilisateur->actif]);

        return back()->with('succes', $utilisateur->actif ? 'Compte réactivé.' : 'Compte désactivé.');
    }

    public function destroy(User $utilisateur): RedirectResponse
    {
        $this->authorize('destroy', $utilisateur);

        DB::transaction(function () use ($utilisateur): void {
            $utilisateur->enqueteursAffectes()->update([
                'superviseur_id' => null,
                'affectation_confirmee_at' => null,
                'affectation_confirmee_par' => null,
            ]);

            $utilisateur->delete();
        });

        return back()->with('succes', 'Utilisateur supprimé définitivement.');
    }

    public function exporter(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', User::class);

        $utilisateurs = $this->utilisateursVisiblesPour($request->user())
            ->with([
                'province:id,nom',
                'commune:id,nom,province_id',
                'commune.province:id,nom',
                'communes:id,nom,province_id',
                'communes.province:id,nom',
                'collines:id,nom,zone_id',
                'collines.zone.commune.province',
            ])
            ->whereIn('role', ['admin', 'superviseur_national', 'superviseur_provincial', 'superviseur_communal', 'enqueteur'])
            ->when(trim((string) $request->query('q', '')) !== '', function ($query) use ($request) {
                $recherche = trim((string) $request->query('q', ''));
                $query->where(function ($q) use ($recherche) {
                    $rechercheMinuscule = mb_strtolower($recherche);
                    $q->whereRaw('LOWER(name) LIKE ?', ["%{$rechercheMinuscule}%"])
                        ->orWhereRaw('LOWER(email) LIKE ?', ["%{$rechercheMinuscule}%"]);
                    if (ctype_digit($recherche)) {
                        $q->orWhere('id', (int) $recherche);
                    }
                });
            })
            ->when(in_array($request->query('role'), ['admin', 'superviseur_national', 'superviseur_provincial', 'superviseur_communal', 'enqueteur'], true), fn ($query) => $query->where('role', $request->query('role')))
            ->when(in_array($request->query('actif'), ['0', '1'], true), fn ($query) => $query->where('actif', (int) $request->query('actif')))
            ->when(ctype_digit((string) $request->query('province_id')) && (int) $request->query('province_id') > 0, function ($query) use ($request) {
                $provinceId = (int) $request->query('province_id');
                $query->where(function ($q) use ($provinceId) {
                    $q->where('province_id', $provinceId)
                        ->orWhereHas('commune', fn ($commune) => $commune->where('province_id', $provinceId))
                        ->orWhereHas('communes', fn ($commune) => $commune->where('province_id', $provinceId))
                        ->orWhereHas('collines.zone.commune', fn ($commune) => $commune->where('province_id', $provinceId));
                });
            })
            ->when(ctype_digit((string) $request->query('commune_id')) && (int) $request->query('commune_id') > 0, function ($query) use ($request) {
                $communeId = (int) $request->query('commune_id');
                $query->where(function ($q) use ($communeId) {
                    $q->where('commune_id', $communeId)
                        ->orWhereHas('communes', fn ($commune) => $commune->whereKey($communeId))
                        ->orWhereHas('collines.zone', fn ($zone) => $zone->where('commune_id', $communeId));
                });
            })
            ->orderBy('role')
            ->orderBy('name')
            ->get();

        $classeur = new Spreadsheet();
        $classeur->removeSheetByIndex(0);

        $superviseurs = $classeur->createSheet();
        $superviseurs->setTitle('Superviseurs');
        $superviseurs->fromArray([
            ['Nom', 'E-mail', 'Fonction', 'Province', 'Commune', 'Collines de supervision', 'Statut'],
        ], null, 'A1');
        $ligne = 2;

        foreach ($utilisateurs->where('role', '!=', 'enqueteur') as $utilisateur) {
            $communesAffectees = $utilisateur->communes->isNotEmpty()
                ? $utilisateur->communes
                : collect([$utilisateur->commune])->filter();
            $provincesAffectees = $communesAffectees
                ->map(fn (Commune $commune) => $commune->province?->nom)
                ->filter()
                ->unique()
                ->implode(', ');

            $superviseurs->fromArray([
                $utilisateur->name,
                $utilisateur->email,
                $this->roles()[$utilisateur->role] ?? $utilisateur->role,
                $utilisateur->province?->nom ?? ($provincesAffectees ?: '-'),
                $communesAffectees->pluck('nom')->filter()->unique()->implode(', ') ?: '-',
                $utilisateur->role === 'superviseur_communal'
                    ? ($utilisateur->collines->pluck('nom')->unique()->implode(', ') ?: '-')
                    : '-',
                $utilisateur->actif ? 'Actif' : 'Désactivé',
            ], null, "A{$ligne}");
            $ligne++;
        }

        $enqueteurs = $classeur->createSheet();
        $enqueteurs->setTitle('Enqueteurs');
        $enqueteurs->fromArray([
            ['Nom', 'E-mail', 'Province', 'Commune', 'Zone', 'Colline', 'Statut'],
        ], null, 'A1');
        $ligne = 2;

        foreach ($utilisateurs->where('role', 'enqueteur') as $utilisateur) {
            $collines = $utilisateur->collines->sortBy('nom')->values();

            if ($collines->isEmpty()) {
                $enqueteurs->fromArray([
                    $utilisateur->name,
                    $utilisateur->email,
                    '-',
                    '-',
                    '-',
                    '-',
                    $utilisateur->actif ? 'Actif' : 'Désactivé',
                ], null, "A{$ligne}");
                $ligne++;
            } else {
                $affectationsParCommune = $collines->groupBy(function (Colline $colline) {
                    return $colline->zone?->commune_id ?? 0;
                });

                foreach ($affectationsParCommune as $collinesCommune) {
                    $commune = $collinesCommune->first()?->zone?->commune;
                    $province = $commune?->province;
                    $zones = $collinesCommune
                        ->map(fn (Colline $colline) => $colline->zone?->nom)
                        ->filter()
                        ->unique()
                        ->sort()
                        ->implode(', ');
                    $collinesAffectees = $collinesCommune
                        ->pluck('nom')
                        ->filter()
                        ->unique()
                        ->sort()
                        ->implode(', ');
                    $enqueteurs->fromArray([
                        $utilisateur->name,
                        $utilisateur->email,
                        $province?->nom ?? '-',
                        $commune?->nom ?? '-',
                        $zones !== '' ? $zones : '-',
                        $collinesAffectees !== '' ? $collinesAffectees : '-',
                        $utilisateur->actif ? 'Actif' : 'Désactivé',
                    ], null, "A{$ligne}");
                    $ligne++;
                }
            }
        }

        foreach ([$superviseurs, $enqueteurs] as $feuille) {
            $feuille->getStyle('A1:'.$feuille->getHighestColumn().'1')->getFont()->setBold(true);
            $feuille->freezePane('A2');
            foreach (range('A', $feuille->getHighestColumn()) as $colonne) {
                $feuille->getColumnDimension($colonne)->setAutoSize(true);
            }
        }

        $enqueteurs->getStyle('A2:G'.$enqueteurs->getHighestRow())->getAlignment()->setWrapText(true);
        foreach (range(2, max(2, $enqueteurs->getHighestRow())) as $numeroLigne) {
            $enqueteurs->getRowDimension($numeroLigne)->setRowHeight(30);
        }
        $writer = new Xlsx($classeur);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, 'utilisateurs-superviseurs-enqueteurs.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function donneesFormulaire(?User $utilisateurConnecte = null): array
    {
        $roles = $this->roles();

        if ($utilisateurConnecte?->role === 'superviseur_provincial') {
            $roles = Arr::only($roles, ['superviseur_communal', 'enqueteur']);
        } elseif ($utilisateurConnecte?->role === 'superviseur_communal') {
            $roles = Arr::only($roles, ['enqueteur']);
        } elseif ($utilisateurConnecte?->role === 'superviseur_national') {
            $roles = Arr::except($roles, ['admin', 'superviseur_provincial']);
        }

        $provinces = Province::query();
        $communes = Commune::query();
        $zones = Zone::query();
        $collines = Colline::query();

        if ($utilisateurConnecte?->role === 'superviseur_provincial') {
            $provinces->whereKey($utilisateurConnecte->province_id);
            $communes->where('province_id', $utilisateurConnecte->province_id);
            $zones->whereHas('commune', fn ($query) => $query->where('province_id', $utilisateurConnecte->province_id));
            $collines->whereHas('zone.commune', fn ($query) => $query->where('province_id', $utilisateurConnecte->province_id));
        } elseif ($utilisateurConnecte?->role === 'superviseur_communal') {
            $collinesIds = $utilisateurConnecte->collinesIdsAutorisees();
            $provinces->whereHas('communes.zones.collines', fn ($query) => $query->whereIn('collines.id', $collinesIds));
            $communes->whereHas('zones.collines', fn ($query) => $query->whereIn('collines.id', $collinesIds));
            $zones->whereHas('collines', fn ($query) => $query->whereIn('collines.id', $collinesIds));
            $collines->whereIn('id', $collinesIds);
        }

        return [
            'roles' => $roles,
            'provinces' => $provinces->orderBy('nom')->get(['id', 'nom']),
            'communes' => $communes->orderBy('nom')->get(['id', 'nom', 'province_id']),
            'zones' => $zones->orderBy('nom')->get(['id', 'nom', 'commune_id']),
            'collines' => $collines->orderBy('nom')->get(['id', 'nom', 'zone_id']),
        ];
    }

    private function roles(): array
    {
        return [
            'admin' => 'Administrateur',
            'superviseur_national' => 'Superviseur national',
            'superviseur_provincial' => 'Superviseur provincial',
            'superviseur_communal' => 'Superviseur communal',
            'enqueteur' => 'Enquêteur',
        ];
    }

    private function valider(Request $request, ?int $idIgnore = null): array
    {
        $rolesAutorises = array_keys($this->rolesAutorisesPour($request->user()));

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($idIgnore)],
            'role' => ['required', Rule::in($rolesAutorises)],
            'province_id' => ['nullable', 'exists:provinces,id', 'required_if:role,superviseur_provincial'],
            'communes_ids' => ['nullable', 'array'],
            'communes_ids.*' => ['integer', 'distinct', 'exists:communes,id'],
            'collines_ids' => ['nullable', 'array', 'required_if:role,enqueteur', 'required_if:role,superviseur_communal', 'min:1'],
            'collines_ids.*' => ['integer', 'distinct', 'exists:collines,id'],
            'password' => [$idIgnore ? 'nullable' : 'required', 'string', 'min:8'],
        ]);
    }

    private function rolesAutorisesPour(User $utilisateur): array
    {
        $roles = $this->roles();

        return match ($utilisateur->role) {
            'superviseur_provincial' => Arr::only($roles, ['superviseur_communal', 'enqueteur']),
            'superviseur_communal' => Arr::only($roles, ['enqueteur']),
            'superviseur_national' => Arr::except($roles, ['admin', 'superviseur_provincial']),
            default => $roles,
        };
    }

    private function normaliserPorteeTerritoriale(User $utilisateur, array $donnees, ?User $cible = null): array
    {
        if ($utilisateur->role === 'superviseur_provincial') {
            $donnees['province_id'] = $utilisateur->province_id;

            $collinesIds = array_map('intval', $donnees['collines_ids'] ?? []);
            if ($collinesIds !== []
                && Colline::whereIn('id', $collinesIds)
                    ->whereHas('zone.commune', fn ($query) => $query->where('province_id', $utilisateur->province_id))
                    ->count() !== count(array_unique($collinesIds))) {
                throw ValidationException::withMessages([
                    'collines_ids' => 'Une colline sélectionnée est hors de votre province.',
                ]);
            }

            if (in_array($cible?->role, ['enqueteur', 'superviseur_communal'], true)) {
                $collinesCible = $cible->role === 'superviseur_communal'
                    ? $cible->collinesIdsAutorisees()
                    : $cible->collinesIds();
                $collinesHorsProvince = Colline::whereIn('id', $collinesCible)
                    ->whereDoesntHave('zone.commune', fn ($query) => $query->where('province_id', $utilisateur->province_id))
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $donnees['collines_ids'] = array_values(array_unique([...$collinesIds, ...$collinesHorsProvince]));
            }
        }

        if ($utilisateur->role === 'superviseur_communal') {
            $collinesAutorisees = $utilisateur->collinesIdsAutorisees();
            $collinesSelectionnees = array_map('intval', $donnees['collines_ids'] ?? []);

            if (array_diff($collinesSelectionnees, $collinesAutorisees) !== []) {
                throw ValidationException::withMessages([
                    'collines_ids' => 'Une colline sélectionnée est hors de votre périmètre de supervision.',
                ]);
            }

            if (in_array($cible?->role, ['enqueteur', 'superviseur_communal'], true)) {
                $collinesCible = $cible->role === 'superviseur_communal'
                    ? $cible->collinesIdsAutorisees()
                    : $cible->collinesIds();
                $donnees['collines_ids'] = array_values(array_unique([
                    ...$collinesSelectionnees,
                    ...array_diff($collinesCible, $collinesAutorisees),
                ]));
            }
        }

        if (($donnees['role'] ?? null) === 'superviseur_communal') {
            $communes = Commune::whereHas(
                'zones.collines',
                fn ($query) => $query->whereIn('collines.id', $donnees['collines_ids'] ?? [])
            )->orderBy('id')->get(['id', 'province_id']);
            $donnees['communes_ids'] = $communes->pluck('id')->map(fn ($id) => (int) $id)->all();
            $donnees['commune_id'] = $communes->first()?->id;
            $provinceIds = $communes->pluck('province_id')->unique();
            $donnees['province_id'] = $provinceIds->count() === 1
                ? $provinceIds->first()
                : null;
        }

        return $donnees;
    }

    private function utilisateursVisiblesPour(User $utilisateur): Builder
    {
        return User::query()->where(function (Builder $query) use ($utilisateur): void {
            $query->visiblePour($utilisateur);

            if (in_array($utilisateur->role, ['superviseur_provincial', 'superviseur_communal'], true)) {
                $query->orWhere('id', $utilisateur->id);
            }
        });
    }

    private function superviseurPeutAffecterEnqueteur(User $superviseur, array $collinesIds): bool
    {
        if (! $this->superviseurCouvreCollines($superviseur, $collinesIds)) {
            return false;
        }

        $rolesPlusLocaux = match ($superviseur->role) {
            'superviseur_communal' => [],
            'superviseur_provincial' => ['superviseur_communal'],
            'superviseur_national' => ['superviseur_communal', 'superviseur_provincial'],
            default => null,
        };

        if ($rolesPlusLocaux === null) {
            return false;
        }

        if ($rolesPlusLocaux === []) {
            return true;
        }

        return ! User::query()
            ->where('actif', true)
            ->whereIn('role', $rolesPlusLocaux)
            ->get()
            ->contains(fn (User $candidat): bool => $this->superviseurCouvreCollines($candidat, $collinesIds));
    }

    private function superviseurPeutConfirmerEnqueteur(
        User $superviseur,
        User $enqueteur,
        ?array $collinesIds = null,
    ): bool {
        $collinesIds ??= $enqueteur->collinesIds();
        $collinesIds = $this->collinesPourConfirmation($enqueteur, $collinesIds);

        if (! $this->superviseurCouvreCollines($superviseur, $collinesIds)) {
            return false;
        }

        if ((int) $enqueteur->superviseur_id === (int) $superviseur->id) {
            return true;
        }

        if ($enqueteur->superviseur_id === null) {
            return $superviseur->role === 'superviseur_provincial'
                || $this->superviseurPeutAffecterEnqueteur($superviseur, $collinesIds);
        }

        if ($superviseur->role !== 'superviseur_provincial') {
            return false;
        }

        $responsable = $enqueteur->superviseurResponsable;

        return $responsable?->role === 'superviseur_communal';
    }

    private function collinesPourConfirmation(User $enqueteur, ?array $collinesIds = null): array
    {
        $collinesIds ??= $enqueteur->collinesIds();
        if ($collinesIds !== []) {
            return $collinesIds;
        }

        $communesIds = $enqueteur->communesIds();
        if ($communesIds !== []) {
            return Colline::query()
                ->whereHas('zone', fn ($zone) => $zone->whereIn('commune_id', $communesIds))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($enqueteur->province_id !== null) {
            return Colline::query()
                ->whereHas(
                    'zone.commune',
                    fn ($commune) => $commune->where('province_id', $enqueteur->province_id),
                )
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($enqueteur->superviseur_id !== null) {
            $responsable = $enqueteur->superviseurResponsable;
            $collinesResponsable = $responsable?->role === 'superviseur_communal'
                ? $responsable->collinesIdsAutorisees()
                : [];

            if ($collinesResponsable !== []) {
                return $collinesResponsable;
            }
        }

        return [];
    }

    private function enqueteursAConfirmerPour(
        User $superviseur,
        bool $verrouiller = false,
    ): Collection {
        $query = User::query()
            ->where('role', 'enqueteur')
            ->where('actif', true)
            ->whereNull('affectation_confirmee_at')
            ->where(function ($enqueteurs) use ($superviseur): void {
                $enqueteurs->where('superviseur_id', $superviseur->id);

                if ($superviseur->role === 'superviseur_provincial' && $superviseur->province_id !== null) {
                    $enqueteurs->orWhere(function ($enqueteursDuTerritoire) use ($superviseur): void {
                        $enqueteursDuTerritoire
                            ->where(function ($territoire) use ($superviseur): void {
                                $territoire
                                    ->where('province_id', $superviseur->province_id)
                                    ->orWhereHas(
                                        'commune',
                                        fn ($commune) => $commune->where(
                                            'province_id',
                                            $superviseur->province_id,
                                        ),
                                    )
                                    ->orWhereHas(
                                        'communes',
                                        fn ($communes) => $communes->where(
                                            'province_id',
                                            $superviseur->province_id,
                                        ),
                                    )
                                    ->orWhereHas(
                                        'collines.zone.commune',
                                        fn ($commune) => $commune->where(
                                            'province_id',
                                            $superviseur->province_id,
                                        ),
                                    );
                            })
                            ->orWhere(function ($enqueteurAssocieCommunal) use ($superviseur): void {
                                $enqueteurAssocieCommunal
                                    ->whereHas(
                                        'superviseurResponsable',
                                        function ($responsable) use ($superviseur): void {
                                            $responsable
                                                ->where('role', 'superviseur_communal')
                                                ->where(function ($territoire) use ($superviseur): void {
                                                    $territoire
                                                        ->where('province_id', $superviseur->province_id)
                                                        ->orWhereHas(
                                                            'commune',
                                                            fn ($commune) => $commune->where(
                                                                'province_id',
                                                                $superviseur->province_id,
                                                            ),
                                                        )
                                                        ->orWhereHas(
                                                            'communes',
                                                            fn ($communes) => $communes->where(
                                                                'province_id',
                                                                $superviseur->province_id,
                                                            ),
                                                        )
                                                        ->orWhereHas(
                                                            'collines.zone.commune',
                                                            fn ($commune) => $commune->where(
                                                                'province_id',
                                                                $superviseur->province_id,
                                                            ),
                                                        );
                                                });
                                        },
                                    );
                            });
                    });
                }
            })
            ->with('superviseurResponsable')
            ->orderBy('id');

        if ($verrouiller) {
            $query->lockForUpdate();
        }

        $enqueteurs = $query->get();
        if ($superviseur->role !== 'superviseur_provincial') {
            return $enqueteurs;
        }

        return $enqueteurs
            ->filter(fn (User $enqueteur): bool => (int) $enqueteur->superviseur_id === (int) $superviseur->id
                || $this->superviseurPeutConfirmerEnqueteur($superviseur, $enqueteur))
            ->values();
    }

    private function superviseurCouvreCollines(User $superviseur, array $collinesIds): bool
    {
        $collinesIds = array_values(array_unique(array_map('intval', $collinesIds)));

        if ($collinesIds === []) {
            return false;
        }

        if ($superviseur->role === 'superviseur_national') {
            return Colline::query()->whereIn('id', $collinesIds)->count() === count($collinesIds);
        }

        if ($superviseur->role === 'superviseur_provincial') {
            return Colline::query()
                ->whereIn('id', $collinesIds)
                ->whereHas('zone.commune', fn ($commune) => $commune
                    ->where('province_id', $superviseur->province_id))
                ->count() === count($collinesIds);
        }

        if ($superviseur->role === 'superviseur_communal') {
            return array_diff($collinesIds, $superviseur->collinesIdsAutorisees()) === [];
        }

        return false;
    }

    private function collinesDifferentes(array $premiereListe, array $secondeListe): bool
    {
        $premiereListe = array_values(array_unique(array_map('intval', $premiereListe)));
        $secondeListe = array_values(array_unique(array_map('intval', $secondeListe)));
        sort($premiereListe);
        sort($secondeListe);

        return $premiereListe !== $secondeListe;
    }
}
