<?php

namespace App\Http\Controllers;

use App\Models\Menage;
use App\Models\User;
use App\Services\DonneesATraiterService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SuiviEnqueteursController extends Controller
{
    public function index(Request $request): Response
    {
        $connecte = $request->user();
        $this->autoriserSuivi($connecte);

        $menages = Menage::query()
            ->visiblePour($connecte)
            ->where(function (Builder $query): void {
                $query->whereHas(
                    'parcelles',
                    fn (Builder $parcelles) => $parcelles->whereNull('parcelles.enqueteur_id'),
                )->orWhereHas(
                    'reponses',
                    fn (Builder $reponses) => $reponses->whereNull('reponses_questionnaire.enqueteur_id'),
                );
            })
            ->with([
                'colline:id,nom',
                'collines:id,nom',
            ])
            ->withCount([
                'parcelles as parcelles_sans_enqueteur' => fn (Builder $parcelles) => $parcelles
                    ->whereNull('parcelles.enqueteur_id'),
                'reponses as reponses_sans_enqueteur' => fn (Builder $reponses) => $reponses
                    ->whereNull('reponses_questionnaire.enqueteur_id'),
            ])
            ->orderBy('code_menage')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('SuiviEnqueteurs/Menages', [
            'menages' => $menages,
        ]);
    }

    public function detailsMenage(Request $request, Menage $menage): Response
    {
        $connecte = $request->user();
        $this->autoriserSuivi($connecte);

        $menage = Menage::query()
            ->visiblePour($connecte)
            ->with([
                'colline:id,nom',
                'collines:id,nom',
                'parcelles.enqueteur:id,name',
                'reponses.question:id,code,libelle',
                'reponses.enqueteur:id,name',
            ])
            ->whereKey($menage->id)
            ->firstOrFail();

        $collineIds = collect([$menage->colline_id])
            ->merge($menage->collines->pluck('id'))
            ->filter()
            ->unique()
            ->values();

        $enqueteursCibles = User::query()
            ->where('role', 'enqueteur')
            ->whereHas(
                'collines',
                fn (Builder $collines) => $collines->whereIn('collines.id', $collineIds),
            )
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'actif']);

        return Inertia::render('SuiviEnqueteurs/Menage', [
            'menage' => $menage,
            'enqueteursCibles' => $enqueteursCibles,
        ]);
    }

    public function confirmerAttribution(
        Request $request,
        Menage $menage,
        string $type,
        int $source,
        DonneesATraiterService $service,
    ): RedirectResponse {
        $connecte = $request->user();
        $this->autoriserSuivi($connecte);
        abort_unless($type === 'parcelle', 404);

        $menage = Menage::query()
            ->visiblePour($connecte)
            ->whereKey($menage->id)
            ->firstOrFail();

        $donneesValidees = $request->validate([
            'enqueteur_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where('role', 'enqueteur'),
            ],
        ]);
        $enqueteurId = (int) $donneesValidees['enqueteur_id'];

        $collineIds = collect([$menage->colline_id])
            ->merge($menage->collines()->pluck('collines.id'))
            ->filter()
            ->unique()
            ->values();
        $enqueteurAssocie = User::query()
            ->whereKey($enqueteurId)
            ->where('role', 'enqueteur')
            ->whereHas(
                'collines',
                fn (Builder $collines) => $collines->whereIn('collines.id', $collineIds),
            )
            ->exists();

        if (! $enqueteurAssocie) {
            throw ValidationException::withMessages([
                'enqueteur_id' => ['Choisissez un enquêteur affecté à une colline associée à ce ménage.'],
            ]);
        }

        $service->confirmerAttributionSource(
            $type,
            $source,
            (int) $menage->id,
            $enqueteurId,
            (int) $connecte->id,
        );

        return redirect()
            ->route('suivi-enqueteurs.menages.show', $menage)
            ->with('succes', 'L’attribution de la donnée a été confirmée.');
    }

    public function confirmerToutesLesReponses(
        Request $request,
        Menage $menage,
        DonneesATraiterService $service,
    ): RedirectResponse {
        $connecte = $request->user();
        $this->autoriserSuivi($connecte);

        $menage = Menage::query()
            ->visiblePour($connecte)
            ->whereKey($menage->id)
            ->firstOrFail();

        $donneesValidees = $request->validate([
            'enqueteur_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where('role', 'enqueteur'),
            ],
        ]);
        $enqueteurId = (int) $donneesValidees['enqueteur_id'];

        $collineIds = collect([$menage->colline_id])
            ->merge($menage->collines()->pluck('collines.id'))
            ->filter()
            ->unique()
            ->values();
        $enqueteurAssocie = User::query()
            ->whereKey($enqueteurId)
            ->where('role', 'enqueteur')
            ->whereHas(
                'collines',
                fn (Builder $collines) => $collines->whereIn('collines.id', $collineIds),
            )
            ->exists();

        if (! $enqueteurAssocie) {
            throw ValidationException::withMessages([
                'enqueteur_id' => ['Choisissez un enquêteur affecté à une colline associée à ce ménage.'],
            ]);
        }

        $nombreReponses = $service->confirmerAttributionReponsesMenage(
            (int) $menage->id,
            $enqueteurId,
            (int) $connecte->id,
        );

        return redirect()
            ->route('suivi-enqueteurs.menages.show', $menage)
            ->with('succes', "{$nombreReponses} réponse(s) au questionnaire confirmée(s).");
    }

    private function autoriserSuivi(User $connecte): void
    {
        abort_unless($connecte->estAdmin() || $connecte->estSuperviseur(), 403);
    }
}
