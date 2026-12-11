<?php

namespace App\Models;

use App\Models\Scopes\PorteeTerritorialeScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Menage extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::addGlobalScope(new PorteeTerritorialeScope);
    }

    protected $fillable = [
        'code_menage',
        'type_menage',
        'nom_chef_menage',
        'prenom_chef_menage',
        'sexe',
        'date_naissance',
        'telephone',
        'photo_proprietaire',
        'photo_piece_identification',
        'cni',
        'colline_id',
        'statut',
        'source',
        'enqueteur_id',
        'cree_par_id',
        'date_derniere_activite',
    ];

    protected $casts = [
        'date_naissance' => 'date',
        'date_derniere_activite' => 'datetime',
    ];

    public function colline(): BelongsTo
    {
        return $this->belongsTo(Colline::class);
    }

    public function collines(): BelongsToMany
    {
        return $this->belongsToMany(Colline::class, 'menage_colline')->withTimestamps();
    }

    public function enqueteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enqueteur_id');
    }

    public function parcelles(): HasMany
    {
        return $this->hasMany(Parcelle::class);
    }

    public function reponses(): HasMany
    {
        return $this->hasMany(ReponseQuestionnaire::class, 'menage_id');
    }

    /**
     * Restreint la requête aux ménages visibles pour l'utilisateur donné,
     * selon son rôle et sa portée territoriale (province/commune).
     * Appliqué au niveau back-end pour garantir qu'aucune donnée hors
     * périmètre ne soit accessible, même via manipulation du front-end.
     */
public function scopeVisiblePour(Builder $query, User $utilisateur): Builder
{
    return match ($utilisateur->role) {
        'admin', 'superviseur_national' => $query,

        'superviseur_provincial' => $query->whereHas(
            'colline.zone.commune',
            fn (Builder $q) => $q->where(
                'province_id',
                $utilisateur->province_id
            )
        ),

        'superviseur_communal' => $query->where(function (Builder $q) use ($utilisateur) {
            $collineIds = $utilisateur->collinesIdsAutorisees();

            if ($collineIds === []) {
                $q->whereRaw('1 = 0');

                return;
            }

            $q->whereIn('menages.colline_id', $collineIds)
                ->orWhereHas('collines', fn (Builder $colline) => $colline->whereIn('collines.id', $collineIds));
        }),

        'enqueteur' => $query->where(
            function (Builder $q) use ($utilisateur) {
                $q->whereHas(
                    'colline.enqueteurs',
                    fn (Builder $collineQuery) =>
                        $collineQuery->where('users.id', $utilisateur->id)
                )->orWhereHas(
                    'collines.enqueteurs',
                    fn (Builder $collineQuery) =>
                        $collineQuery->where('users.id', $utilisateur->id)
                );
            }
        ),

        default => $query->whereRaw('1 = 0'),
    };
}


/**
 * Ramène une valeur de réponse à sa forme simple :
 *   {"valeur":"Non","indexOption":1}   → "Non"
 *   {"valeurs":["A","B"]}              → ["A","B"]
 *   "Oui" / "2" / ["A","B"]            → inchangé
 */
private function normaliserValeur(mixed $valeur): mixed
{
    if (is_string($valeur)) {
        $texte = trim($valeur);
        if ($texte !== '' && in_array($texte[0], ['{', '['], true)) {
            $decode = json_decode($texte, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $valeur = $decode;
            }
        }
    }

    if (is_array($valeur)) {
        if (array_key_exists('valeur', $valeur)) {
            return $this->normaliserValeur($valeur['valeur']);
        }
        if (array_key_exists('valeurs', $valeur)) {
            return $this->normaliserValeur($valeur['valeurs']);
        }
    }

    return $valeur;
}

private function valeurEstVide(mixed $valeur): bool
{
    if ($valeur === null) {
        return true;
    }
    if (is_array($valeur)) {
        foreach ($valeur as $element) {
            if (! $this->valeurEstVide($element)) {
                return false;
            }
        }
        return true; // tableau vide ou sans élément renseigné
    }
    if (is_string($valeur)) {
        return trim($valeur) === '';
    }
    return false;
}


/**
 * Récupère la valeur d'une réponse à partir du code de la question.
 *
 * Exemple :
 * valeurReponse('possede_vergers_cafe')
 */
public function valeurReponse(string $codeQuestion): mixed
{
    $questionId = DB::table('questions')
        ->where('code', $codeQuestion)
        ->value('id');

    if ($questionId === null) {
        return null;
    }

    $valeur = $this->reponses()
        ->where('question_id', $questionId)
        ->value('valeur');

    return $this->normaliserValeur($valeur);   // ← changed
}


/**
 * Récupère le nombre de parcelles déclaré dans le questionnaire.
 */
/*public function nombreVergersDeclares(): ?int
{
    $valeur = $this->valeurReponse('effectif_vergers');

    return is_numeric($valeur) && (int) $valeur >= 0
        ? (int) $valeur
        : null;
}*/

public function nombreVergersDeclares(): ?int
{
    $vergers = $this->nombreDeclare('effectif_vergers');
    $sousVergers = $this->nombreDeclare('effectif_sous_vergers');

    if ($vergers === null || $sousVergers === null) {
        return null;
    }

    return $vergers + $sousVergers;
}

private function nombreDeclare(string $codeQuestion): ?int
{
    $valeur = $this->valeurReponse($codeQuestion);
    $valeur = $valeur === null || $valeur === '' ? 0 : $valeur;

    if (!is_numeric($valeur) || (int) $valeur < 0) {
        return null;
    }

    return (int) $valeur;
}

/**
 * Vérifie si toutes les questions obligatoires du questionnaire actif
 * ont reçu une réponse, en tenant compte des questions conditionnelles.
 */
public function questionnaireEstComplet(): bool
{
    $questionnaire = DB::table('questionnaire_versions')
        ->where('actif', true)
        ->first();

    if (!$questionnaire) {
        return false;
    }

    // La réponse Non termine le questionnaire selon la règle métier.
    if ($this->valeurReponse('possede_vergers_cafe') === 'Non') {
        return true;
    }

    $questions = DB::table('questions')
        ->where('questionnaire_version_id', $questionnaire->id)
        ->where('obligatoire', true)
        ->get();

    if ($questions->isEmpty()) {
        return false;
    }

    foreach ($questions->filter(fn ($question) => (bool) $question->obligatoire) as $question) {
        // Question conditionnelle : nom de la coopérative.
        if ($question->code === 'nom_cooperative') {
            if (
                $this->valeurReponse('appartenance_cooperative') !== 'Oui'
            ) {
                continue;
            }
        }

        // Si la réponse obligatoire manque ou est vide,
        // le questionnaire est incomplet.
        $reponse = $this->normaliserValeur(
            $this->reponses()
                ->where('question_id', $question->id)
                ->value('valeur')
        );

        if ($this->valeurEstVide($reponse)) {
            return false;
        }
    }

    return true;
}

/**
 * Calcule le statut réel du ménage.
 */
public function calculerStatut(): string
{
    $nombreParcelles = $this->parcelles()->count();
    $aDesReponses = $this->reponses()->exists();

    // Aucune activité : ménage à faire.
    if (!$aDesReponses && $nombreParcelles === 0) {
        return 'a_faire';
    }

    // Le questionnaire n'est pas encore terminé.
    if (!$this->questionnaireEstComplet()) {
        return 'en_attente';
    }

    // Le ménage ne possède pas de vergers : questionnaire terminé.
    if ($this->valeurReponse('possede_vergers_cafe') === 'Non') {
        return 'termine';
    }

    $vergersDeclares = $this->nombreDeclare('effectif_vergers');
    $sousVergersDeclares = $this->nombreDeclare('effectif_sous_vergers');

    if ($vergersDeclares === null || $sousVergersDeclares === null) {
        return 'en_attente';
    }

    $sousVergersEnregistres = $this->parcelles()
        ->where('type_parcelle', 'sous_verger')
        ->count();

    return $this->parcellesCorrespondentAuxDeclarations(
        $vergersDeclares,
        $sousVergersDeclares,
        $nombreParcelles,
        $sousVergersEnregistres
    )
        ? 'termine'
        : 'en_attente';
}

/**
 * Met à jour le statut uniquement si nécessaire.
 */
/**
 * Version optimisee du calcul pour les traitements par lots.
 * Les relations et les questions sont deja chargees en memoire.
 */
public function calculerStatutAvecContexte(
    Collection $questions,
    Collection $reponses,
    int $nombreParcelles,
    int $nombreSousVergersEnregistres
): string {
    if ($reponses->isEmpty() && $nombreParcelles === 0) {
        return 'a_faire';
    }

    $possedeVergers = $this->valeurReponseAvecContexte(
        'possede_vergers_cafe',
        $questions,
        $reponses
    );

    if (!$this->questionnaireEstCompletAvecContexte($questions, $reponses)) {
        return 'en_attente';
    }

    if ($possedeVergers === 'Non') {
        return 'termine';
    }

    $vergersDeclares = $this->valeurReponseAvecContexte(
        'effectif_vergers',
        $questions,
        $reponses
    );
    $sousVergersDeclares = $this->valeurReponseAvecContexte(
        'effectif_sous_vergers',
        $questions,
        $reponses
    );

    $vergersDeclares = $vergersDeclares === null || $vergersDeclares === '' ? 0 : $vergersDeclares;
    $sousVergersDeclares = $sousVergersDeclares === null || $sousVergersDeclares === '' ? 0 : $sousVergersDeclares;

    if (
        !is_numeric($vergersDeclares) || (int) $vergersDeclares < 0 ||
        !is_numeric($sousVergersDeclares) || (int) $sousVergersDeclares < 0
    ) {
        return 'en_attente';
    }

    return $this->parcellesCorrespondentAuxDeclarations(
        (int) $vergersDeclares,
        (int) $sousVergersDeclares,
        $nombreParcelles,
        $nombreSousVergersEnregistres
    )
        ? 'termine'
        : 'en_attente';
}

private function parcellesCorrespondentAuxDeclarations(
    int $vergersDeclares,
    int $sousVergersDeclares,
    int $nombreParcelles,
    int $nombreSousVergersEnregistres
): bool {
    $vergersEnregistres = $nombreParcelles - $nombreSousVergersEnregistres;

    return $vergersEnregistres === $vergersDeclares
        && ($sousVergersDeclares > 0
            ? $nombreSousVergersEnregistres > 0
            : $nombreSousVergersEnregistres === 0);
}

public function questionnaireEstCompletAvecContexte(
    Collection $questions,
    Collection $reponses
): bool {
    if ($questions->isEmpty()) {
        return false;
    }

    if (
        $this->valeurReponseAvecContexte(
            'possede_vergers_cafe',
            $questions,
            $reponses
        ) === 'Non'
    ) {
        return true;
    }

    foreach ($questions->filter(fn ($question) => (bool) $question->obligatoire) as $question) {
        if ($question->code === 'nom_cooperative') {
            if (
                $this->valeurReponseAvecContexte(
                    'appartenance_cooperative',
                    $questions,
                    $reponses
                ) !== 'Oui'
            ) {
                continue;
            }
        }

        if (
            $this->valeurEstVide(
                $this->valeurReponseAvecContexte(
                    $question->code,
                    $questions,
                    $reponses
                )
            )
        ) {
            return false;
        }
    }

    return true;
}

private function valeurReponseAvecContexte(
    string $codeQuestion,
    Collection $questions,
    Collection $reponses
): mixed {
    $question = $questions->first(
        fn ($element) => $element->code === $codeQuestion
    );

    if (!$question) {
        return null;
    }

    $reponse = $reponses->firstWhere('question_id', $question->id);

    return $reponse ? $this->normaliserValeur($reponse->valeur) : null;
}

public function synchroniserStatut(): void
{
    $statut = $this->calculerStatut();

    if ($statut !== $this->statut) {
        $this->update([
            'statut' => $statut,
            'date_derniere_activite' => now(),
        ]);
    }
}

/**
 * Conserve cette méthode pour la compatibilité avec les contrôleurs.
 * Elle synchronise désormais tous les statuts.
 */
public function verifierStatutTermine(): void
{
    $this->synchroniserStatut();
}






}
