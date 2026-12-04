<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\DonneeATraiter;
use App\Models\Menage;
use App\Services\DonneesATraiterService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SuiviEnqueteursController extends Controller
{
    private const ROLES_SUPERVISEUR = [
        'superviseur_national',
        'superviseur_provincial',
        'superviseur_communal',
    ];

    public function show(Request $request, User $enqueteur): Response
    {
        $connecte = $request->user();
        $this->autoriserSuiviEnqueteur($connecte, $enqueteur);

        $filtres = $request->validate([
            'type' => ['nullable', Rule::in(['parcelle', 'reponse'])],
            'statut' => ['nullable', Rule::in(['a_traiter', 'traite'])],
            'per_page' => ['nullable', Rule::in([10, 25, 50])],
        ]);

        $query = DonneeATraiter::query()
            ->with([
                'menage:id,code_menage,nom_chef_menage,prenom_chef_menage,source',
                'validePar:id,name',
            ])
            ->where('enqueteur_id', $enqueteur->id)
            ->when($filtres['type'] ?? null, fn ($donnees, $type) => $donnees->where('type', $type))
            ->when($filtres['statut'] ?? null, fn ($donnees, $statut) => $donnees->where('statut', $statut));

        $totaux = (clone $query)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN type = 'parcelle' AND statut = 'a_traiter' THEN 1 ELSE 0 END) AS parcelles_a_traiter")
            ->selectRaw("SUM(CASE WHEN type = 'parcelle' AND statut = 'traite' THEN 1 ELSE 0 END) AS parcelles_traitees")
            ->selectRaw("SUM(CASE WHEN type = 'reponse' AND statut = 'a_traiter' THEN 1 ELSE 0 END) AS reponses_a_traiter")
            ->selectRaw("SUM(CASE WHEN type = 'reponse' AND statut = 'traite' THEN 1 ELSE 0 END) AS reponses_traitees")
            ->first();

        $donnees = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($filtres['per_page'] ?? 25))
            ->withQueryString();

        $donnees->getCollection()->transform(function (DonneeATraiter $donnee) use ($connecte): array {
            $menage = $donnee->menage;
            $peutModifierSource = $menage !== null && $connecte->can(
                $donnee->type === 'parcelle' ? 'updateParcelle' : 'updateReponse',
                $menage,
            );

            return [
                'id' => $donnee->id,
                'type' => $donnee->type,
                'source_id' => $donnee->source_id,
                'statut' => $donnee->statut,
                'created_at' => $donnee->created_at?->toIso8601String(),
                'traite_at' => $donnee->traite_at?->toIso8601String(),
                'valide_par' => $donnee->validePar?->only(['id', 'name']),
                'menage' => $menage ? [
                    'id' => $menage->id,
                    'code_menage' => $menage->code_menage,
                    'nom_chef_menage' => $menage->nom_chef_menage,
                    'prenom_chef_menage' => $menage->prenom_chef_menage,
                    'peut_modifier' => $peutModifierSource,
                ] : null,
            ];
        });

        $enqueteursCibles = User::query()
            ->where('role', 'enqueteur')
            ->where('actif', true)
            ->when(
                ! $connecte->estAdmin(),
                fn ($users) => $users->where('superviseur_id', $connecte->id),
            )
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('SuiviEnqueteurs/Details', [
            'enqueteur' => $enqueteur->only(['id', 'name', 'email', 'actif']),
            'donnees' => $donnees,
            'enqueteursCibles' => $enqueteursCibles,
            'filtres' => [
                'type' => $filtres['type'] ?? '',
                'statut' => $filtres['statut'] ?? '',
                'per_page' => (int) ($filtres['per_page'] ?? 25),
            ],
            'totaux' => [
                'total' => (int) ($totaux->total ?? 0),
                'parcelles_a_traiter' => (int) ($totaux->parcelles_a_traiter ?? 0),
                'parcelles_traitees' => (int) ($totaux->parcelles_traitees ?? 0),
                'reponses_a_traiter' => (int) ($totaux->reponses_a_traiter ?? 0),
                'reponses_traitees' => (int) ($totaux->reponses_traitees ?? 0),
            ],
        ]);
    }

    public function confirmer(
        Request $request,
        User $enqueteur,
        DonneeATraiter $donnee,
        DonneesATraiterService $service,
    ): RedirectResponse {
        $connecte = $request->user();
        $this->autoriserSuiviEnqueteur($connecte, $enqueteur);
        $this->verifierLigneEtMenage($donnee, $enqueteur);
        abort_unless($enqueteur->actif, 409);
        abort_unless($donnee->statut === 'a_traiter', 409);

        $service->confirmer(
            [(int) $donnee->id],
            (int) $enqueteur->id,
            (int) $connecte->id,
        );

        return redirect()
            ->route('suivi-enqueteurs.show', $enqueteur)
            ->with('succes', 'La donnée a été validée et attribuée à l’enquêteur.');
    }

    public function reouvrir(
        Request $request,
        User $enqueteur,
        DonneeATraiter $donnee,
        DonneesATraiterService $service,
    ): RedirectResponse {
        $connecte = $request->user();
        $this->autoriserSuiviEnqueteur($connecte, $enqueteur);
        $this->verifierLigneEtMenage($donnee, $enqueteur);

        $regleEnqueteur = Rule::exists('users', 'id')
            ->where('role', 'enqueteur')
            ->where('actif', true);
        if (! $connecte->estAdmin()) {
            $regleEnqueteur->where('superviseur_id', $connecte->id);
        }

        $donneesValidees = $request->validate([
            'enqueteur_id' => ['required', 'integer', $regleEnqueteur],
        ]);
        $nouvelEnqueteurId = (int) $donneesValidees['enqueteur_id'];
        $nouvelEnqueteur = User::query()->findOrFail($nouvelEnqueteurId);
        abort_unless(
            Menage::withoutGlobalScopes()
                ->whereKey($donnee->menage_id)
                ->visiblePour($nouvelEnqueteur)
                ->exists(),
            422,
            'Le ménage de cette donnée ne fait pas partie du périmètre du nouvel enquêteur.',
        );

        $service->reouvrir($donnee, (int) $enqueteur->id, $nouvelEnqueteurId);

        return redirect()
            ->route('suivi-enqueteurs.show', $nouvelEnqueteurId)
            ->with('succes', 'La donnée est de nouveau en attente de validation pour l’enquêteur sélectionné.');
    }

    public function index(Request $request): Response
    {
        $connecte = $request->user();
        abort_unless($connecte->estAdmin() || $connecte->estSuperviseur(), 403);

        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'superviseur_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->whereIn('role', self::ROLES_SUPERVISEUR)),
            ],
            'per_page' => ['nullable', Rule::in([10, 25, 50])],
        ]);

        $superviseurId = $connecte->estSuperviseur()
            ? $connecte->id
            : ($filtres['superviseur_id'] ?? null);

        $recherche = trim((string) ($filtres['q'] ?? ''));
        $enqueteursQuery = User::query()
            ->where('users.role', 'enqueteur')
            ->whereNotNull('users.superviseur_id')
            ->when(
                $superviseurId !== null,
                fn ($users) => $users->where('users.superviseur_id', $superviseurId),
            );

        if ($recherche !== '') {
            $enqueteursQuery->where(function ($users) use ($recherche): void {
                $terme = mb_strtolower($recherche);
                $users->whereRaw('LOWER(users.name) LIKE ?', ["%{$terme}%"])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', ["%{$terme}%"]);

                if (ctype_digit($recherche)) {
                    $users->orWhere('users.id', (int) $recherche);
                }
            });
        }

        $donneesAgregees = DB::table('donnees_a_traiter')
            ->whereIn('enqueteur_id', (clone $enqueteursQuery)->select('users.id'))
            ->select('enqueteur_id')
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN type = ? AND statut = ? THEN source_id END) AS parcelles_a_traiter',
                ['parcelle', 'a_traiter'],
            )
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN type = ? AND statut = ? THEN source_id END) AS parcelles_traitees',
                ['parcelle', 'traite'],
            )
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN type = ? AND statut = ? THEN source_id END) AS reponses_a_traiter',
                ['reponse', 'a_traiter'],
            )
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN type = ? AND statut = ? THEN source_id END) AS reponses_traitees',
                ['reponse', 'traite'],
            )
            ->groupBy('enqueteur_id');

        $totaux = (clone $enqueteursQuery)
            ->leftJoinSub(clone $donneesAgregees, 'suivi_donnees', function ($join): void {
                $join->on('suivi_donnees.enqueteur_id', '=', 'users.id');
            })
            ->selectRaw('COUNT(users.id) AS enqueteurs')
            ->selectRaw('COALESCE(SUM(suivi_donnees.parcelles_a_traiter), 0) AS parcelles_a_traiter')
            ->selectRaw('COALESCE(SUM(suivi_donnees.parcelles_traitees), 0) AS parcelles_traitees')
            ->selectRaw('COALESCE(SUM(suivi_donnees.reponses_a_traiter), 0) AS reponses_a_traiter')
            ->selectRaw('COALESCE(SUM(suivi_donnees.reponses_traitees), 0) AS reponses_traitees')
            ->first();

        $enqueteurs = (clone $enqueteursQuery)
            ->leftJoinSub(clone $donneesAgregees, 'suivi_donnees', function ($join): void {
                $join->on('suivi_donnees.enqueteur_id', '=', 'users.id');
            })
            ->with('superviseurResponsable:id,name,role')
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'users.superviseur_id',
            ])
            ->selectRaw('COALESCE(suivi_donnees.parcelles_a_traiter, 0) AS parcelles_a_traiter')
            ->selectRaw('COALESCE(suivi_donnees.parcelles_traitees, 0) AS parcelles_traitees')
            ->selectRaw('COALESCE(suivi_donnees.reponses_a_traiter, 0) AS reponses_a_traiter')
            ->selectRaw('COALESCE(suivi_donnees.reponses_traitees, 0) AS reponses_traitees')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->paginate((int) ($filtres['per_page'] ?? 25))
            ->withQueryString();

        $enqueteurs->getCollection()->transform(function (User $enqueteur): array {
            return [
                'id' => $enqueteur->id,
                'name' => $enqueteur->name,
                'email' => $enqueteur->email,
                'superviseur' => $enqueteur->superviseurResponsable?->only(['id', 'name', 'role']),
                'donnees' => [
                    'parcelle' => [
                        'a_traiter' => (int) $enqueteur->parcelles_a_traiter,
                        'traite' => (int) $enqueteur->parcelles_traitees,
                    ],
                    'reponse' => [
                        'a_traiter' => (int) $enqueteur->reponses_a_traiter,
                        'traite' => (int) $enqueteur->reponses_traitees,
                    ],
                ],
            ];
        });

        return Inertia::render('SuiviEnqueteurs/Index', [
            'enqueteurs' => $enqueteurs,
            'superviseurs' => $connecte->estAdmin()
                ? User::query()
                    ->whereIn('role', self::ROLES_SUPERVISEUR)
                    ->orderBy('role')
                    ->orderBy('name')
                    ->get(['id', 'name', 'role'])
                : [],
            'peutChoisirSuperviseur' => $connecte->estAdmin(),
            'filtres' => [
                'q' => $recherche,
                'superviseur_id' => $superviseurId ? (string) $superviseurId : '',
                'per_page' => (int) ($filtres['per_page'] ?? 25),
            ],
            'totaux' => [
                'enqueteurs' => (int) $totaux->enqueteurs,
                'parcelles_a_traiter' => (int) $totaux->parcelles_a_traiter,
                'parcelles_traitees' => (int) $totaux->parcelles_traitees,
                'reponses_a_traiter' => (int) $totaux->reponses_a_traiter,
                'reponses_traitees' => (int) $totaux->reponses_traitees,
            ],
        ]);
    }

    private function autoriserSuiviEnqueteur(User $connecte, User $enqueteur): void
    {
        abort_unless($connecte->estAdmin() || $connecte->estSuperviseur(), 403);
        abort_unless($enqueteur->role === 'enqueteur', 404);
        abort_unless(
            $connecte->estAdmin() || (int) $enqueteur->superviseur_id === (int) $connecte->id,
            403,
        );
    }

    private function verifierLigneEtMenage(DonneeATraiter $donnee, User $enqueteur): void
    {
        abort_unless((int) $donnee->enqueteur_id === (int) $enqueteur->id, 404);
        abort_unless($donnee->menage !== null, 404);
        $tableSource = match ($donnee->type) {
            'parcelle' => 'parcelles',
            'reponse' => 'reponses_questionnaire',
            default => null,
        };
        abort_if($tableSource === null, 404);
        abort_unless(
            DB::table($tableSource)
                ->where('id', $donnee->source_id)
                ->where('menage_id', $donnee->menage_id)
                ->exists(),
            404,
        );
        abort_unless(
            Menage::withoutGlobalScopes()
                ->whereKey($donnee->menage_id)
                ->visiblePour($enqueteur)
                ->exists(),
            404,
        );
    }
}
