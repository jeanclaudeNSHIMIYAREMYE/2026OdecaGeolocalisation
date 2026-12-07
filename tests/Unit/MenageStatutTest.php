<?php

namespace Tests\Unit;

use App\Models\Menage;
use Tests\TestCase;

class MenageStatutTest extends TestCase
{
    public function test_completed_questionnaire_is_countable_as_a_visit_without_parcels(): void
    {
        $questions = collect([
            (object) ['id' => 1, 'code' => 'possede_vergers_cafe', 'obligatoire' => true],
            (object) ['id' => 2, 'code' => 'effectif_vergers', 'obligatoire' => true],
            (object) ['id' => 3, 'code' => 'effectif_sous_vergers', 'obligatoire' => true],
        ]);
        $reponses = collect([
            (object) ['question_id' => 1, 'valeur' => 'Oui'],
            (object) ['question_id' => 2, 'valeur' => '1'],
            (object) ['question_id' => 3, 'valeur' => '0'],
        ]);
        $menage = new Menage(['statut' => 'en_attente']);

        $this->assertTrue($menage->questionnaireEstCompletAvecContexte($questions, $reponses));
    }

    public function test_questionnaire_with_a_missing_required_answer_is_not_a_completed_visit(): void
    {
        $questions = collect([
            (object) ['id' => 1, 'code' => 'possede_vergers_cafe', 'obligatoire' => true],
            (object) ['id' => 2, 'code' => 'effectif_vergers', 'obligatoire' => true],
        ]);
        $reponses = collect([
            (object) ['question_id' => 1, 'valeur' => 'Oui'],
        ]);
        $menage = new Menage;

        $this->assertFalse($menage->questionnaireEstCompletAvecContexte($questions, $reponses));
    }

    public function test_zero_vergers_and_a_registered_sub_verger_completes_the_household(): void
    {
        $questions = collect([
            (object) ['id' => 1, 'code' => 'possede_vergers_cafe', 'obligatoire' => true],
            (object) ['id' => 2, 'code' => 'effectif_vergers', 'obligatoire' => true],
            (object) ['id' => 3, 'code' => 'effectif_sous_vergers', 'obligatoire' => true],
        ]);
        $reponses = collect([
            (object) ['question_id' => 1, 'valeur' => 'Oui'],
            (object) ['question_id' => 2, 'valeur' => '0'],
            (object) ['question_id' => 3, 'valeur' => '2'],
        ]);
        $menage = new Menage;

        $this->assertSame(
            'termine',
            $menage->calculerStatutAvecContexte($questions, $reponses, 1, 1)
        );

        $reponses[1]->valeur = '1';
        $reponses[2]->valeur = '0';
        $this->assertSame(
            'termine',
            $menage->calculerStatutAvecContexte($questions, $reponses, 1, 0)
        );

        $reponses[1]->valeur = '0';
        $reponses[2]->valeur = '2';
        $this->assertSame(
            'en_attente',
            $menage->calculerStatutAvecContexte($questions, $reponses, 0, 0)
        );
    }

    public function test_one_registered_sub_verger_represents_multiple_declared_sub_vergers(): void
    {
        $questions = collect([
            (object) ['id' => 1, 'code' => 'possede_vergers_cafe', 'obligatoire' => true],
            (object) ['id' => 2, 'code' => 'effectif_vergers', 'obligatoire' => true],
            (object) ['id' => 3, 'code' => 'effectif_sous_vergers', 'obligatoire' => true],
        ]);
        $reponses = collect([
            (object) ['question_id' => 1, 'valeur' => 'Oui'],
            (object) ['question_id' => 2, 'valeur' => '4'],
            (object) ['question_id' => 3, 'valeur' => '2'],
        ]);
        $menage = new Menage;

        $this->assertSame(
            'termine',
            $menage->calculerStatutAvecContexte($questions, $reponses, 5, 1)
        );

        $this->assertSame(
            'en_attente',
            $menage->calculerStatutAvecContexte($questions, $reponses, 4, 1)
        );
    }
}
