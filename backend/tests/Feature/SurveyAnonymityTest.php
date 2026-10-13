<?php
namespace Tests\Feature;

use Tests\TestCase;
use App\Models\{User, Role, Event, EventCategory, Survey, SurveyQuestion, SurveyAnswer, SurveySubmission};
use App\Services\SurveyService;
use Tests\Support\UsesEunifySchema;
use Illuminate\Support\Facades\{Hash, DB};

/**
 * ==========================================================================
 * THIS IS THE ETHICS COMPLIANCE EVIDENCE.
 * ==========================================================================
 *
 * The Ethics Committee asked the proponents to state explicitly how survey
 * participants are anonymized. A design document is a claim; THIS TEST is the
 * evidence. Do not describe the safeguard as operating until this test passes.
 *
 * The mechanism under test:
 *   surveys.anonymous_mode = false -> survey_answers.submission_id is set
 *   surveys.anonymous_mode = true  -> survey_answers.submission_id is NULL
 *
 * When NULL there is no join, no view and no API path from an answer back to
 * a person, because the value was never written.
 */
class SurveyAnonymityTest extends TestCase
{
    use UsesEunifySchema;

    private function scaffold(bool $anonymous): array
    {
        $role = Role::firstOrCreate(['role_name'=>'Participant']);
        $organizer = User::create([
            'first_name'=>'Org','last_name'=>'Anizer','email'=>'org@mseuf.edu.ph',
            'employee_number'=>'EMP-1','password_hash'=>Hash::make('Password123'),
            'account_type'=>'Faculty','account_status'=>'Active',
        ]);
        $participant = User::create([
            'first_name'=>'Ana','last_name'=>'Reyes','email'=>'ana@mseuf.edu.ph',
            'student_number'=>'2022-1','password_hash'=>Hash::make('Password123'),
            'account_type'=>'Student','account_status'=>'Active',
        ]);
        $participant->roles()->attach($role->role_id, ['assigned_at'=>now()]);

        $category = EventCategory::firstOrCreate(['category_name'=>'Seminar']);
        $event = Event::create([
            'organizer_id'=>$organizer->user_id,'category_id'=>$category->category_id,
            'title'=>'Test Event','description'=>'d','event_mode'=>'On-Ground','venue_text'=>'Hall',
            'start_datetime'=>now()->subDays(2),'end_datetime'=>now()->subDay(),
            'visibility_type'=>'Public','event_status'=>'Completed',
            // This suite tests ANONYMITY, not attendance eligibility. The schema
            // defaults enable_attendance to TRUE, which would make the scaffold
            // participant ineligible and mask what these tests actually check.
            // Turning both off keeps the production eligibility rule intact and
            // simply removes it from the scenario under test.
            'enable_registration'=>false,
            'enable_attendance'=>false,
            'enable_surveys'=>true,
        ]);

        $survey = Survey::create([
            'event_id'=>$event->event_id,'title'=>'Evaluation',
            'opening_datetime'=>now()->subHour(),'closing_datetime'=>now()->addDay(),
            'anonymous_mode'=>$anonymous,'survey_status'=>'Open',
        ]);

        $q1 = SurveyQuestion::create(['survey_id'=>$survey->survey_id,
            'question_text'=>'Rate the speaker','question_type'=>'Rating','display_order'=>1]);
        $q2 = SurveyQuestion::create(['survey_id'=>$survey->survey_id,
            'question_text'=>'Key takeaways?','question_type'=>'ShortText','display_order'=>2]);

        return compact('participant','survey','q1','q2');
    }

    /** ===== THE CENTRAL ASSERTION ===== */
    public function test_anonymous_survey_stores_no_link_to_the_respondent(): void
    {
        ['participant'=>$p,'survey'=>$s,'q1'=>$q1,'q2'=>$q2] = $this->scaffold(anonymous: true);

        app(SurveyService::class)->submitResponse($s, $p->user_id, null, [
            ['question_id'=>$q1->question_id,'rating_value'=>5],
            ['question_id'=>$q2->question_id,'answer_text'=>'It was useful.'],
        ]);

        // Answers exist...
        $answers = SurveyAnswer::where('survey_id',$s->survey_id)->get();
        $this->assertCount(2, $answers);

        // ...and NOT ONE of them carries a link back to a person.
        foreach ($answers as $answer) {
            $this->assertNull($answer->submission_id,
                'An anonymous survey answer must not store a submission link.');
            $this->assertFalse($answer->isAttributable());
        }

        // A raw SQL check, phrased the way a panel would ask it:
        // "show me that no answer can be joined back to a user".
        $linked = DB::table('survey_answers')
            ->where('survey_id',$s->survey_id)->whereNotNull('submission_id')->count();
        $this->assertSame(0, $linked);
    }

    /** The submission row still exists - that is what prevents duplicates. */
    public function test_anonymous_survey_still_records_that_the_user_submitted(): void
    {
        ['participant'=>$p,'survey'=>$s,'q1'=>$q1,'q2'=>$q2] = $this->scaffold(anonymous: true);

        app(SurveyService::class)->submitResponse($s, $p->user_id, null, [
            ['question_id'=>$q1->question_id,'rating_value'=>4],
            ['question_id'=>$q2->question_id,'answer_text'=>'Good.'],
        ]);

        // WHO submitted is known...
        $this->assertTrue(SurveySubmission::where('survey_id',$s->survey_id)
            ->where('user_id',$p->user_id)->exists());

        // ...but the submission row holds no answer content whatsoever.
        $submission = SurveySubmission::where('survey_id',$s->survey_id)->first();
        $this->assertEmpty(array_intersect(
            array_keys($submission->getAttributes()),
            ['answer_text','rating_value','selected_option_id']
        ));
    }

    /** The contrast case: a NON-anonymous survey deliberately DOES link. */
    public function test_non_anonymous_survey_does_link_answers_to_the_submission(): void
    {
        ['participant'=>$p,'survey'=>$s,'q1'=>$q1,'q2'=>$q2] = $this->scaffold(anonymous: false);

        $submission = app(SurveyService::class)->submitResponse($s, $p->user_id, null, [
            ['question_id'=>$q1->question_id,'rating_value'=>3],
            ['question_id'=>$q2->question_id,'answer_text'=>'Fine.'],
        ]);

        foreach (SurveyAnswer::where('survey_id',$s->survey_id)->get() as $answer) {
            $this->assertSame($submission->submission_id, $answer->submission_id);
            $this->assertTrue($answer->isAttributable());
        }
    }

    /** answer_group keeps one respondent's answers analysable without identity. */
    public function test_answer_group_links_answers_to_each_other_but_not_to_a_person(): void
    {
        ['participant'=>$p,'survey'=>$s,'q1'=>$q1,'q2'=>$q2] = $this->scaffold(anonymous: true);

        app(SurveyService::class)->submitResponse($s, $p->user_id, null, [
            ['question_id'=>$q1->question_id,'rating_value'=>5],
            ['question_id'=>$q2->question_id,'answer_text'=>'Great.'],
        ]);

        $groups = SurveyAnswer::where('survey_id',$s->survey_id)->pluck('answer_group')->unique();
        $this->assertCount(1, $groups, 'One respondent produces exactly one answer group.');

        // The group id appears nowhere on the submission table, so it cannot
        // be used to identify the respondent.
        $this->assertArrayNotHasKey('answer_group',
            SurveySubmission::where('survey_id',$s->survey_id)->first()->getAttributes());
    }

    public function test_duplicate_submission_is_refused(): void
    {
        ['participant'=>$p,'survey'=>$s,'q1'=>$q1,'q2'=>$q2] = $this->scaffold(anonymous: true);
        $payload = [
            ['question_id'=>$q1->question_id,'rating_value'=>5],
            ['question_id'=>$q2->question_id,'answer_text'=>'Once.'],
        ];

        app(SurveyService::class)->submitResponse($s, $p->user_id, null, $payload);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        app(SurveyService::class)->submitResponse($s, $p->user_id, null, $payload);
    }

    /** An anonymity promise may never be revoked after the fact. */
    public function test_anonymity_is_locked_once_responses_exist(): void
    {
        ['participant'=>$p,'survey'=>$s,'q1'=>$q1,'q2'=>$q2] = $this->scaffold(anonymous: true);

        $this->assertFalse($s->anonymityIsLocked());

        app(SurveyService::class)->submitResponse($s, $p->user_id, null, [
            ['question_id'=>$q1->question_id,'rating_value'=>5],
            ['question_id'=>$q2->question_id,'answer_text'=>'Locked now.'],
        ]);

        $this->assertTrue($s->fresh()->anonymityIsLocked());
    }
}
