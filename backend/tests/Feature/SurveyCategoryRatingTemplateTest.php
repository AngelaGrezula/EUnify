<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, Survey, SurveyQuestion,
                SurveyTemplate, SurveyTemplateQuestion};
use App\Services\SurveyTemplateService;
use Illuminate\Support\Facades\Hash;

/**
 * PHASE 2 — survey categories, configurable rating scale, and templates.
 */
class SurveyCategoryRatingTemplateTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $email, array $roles): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        foreach ($roles as $r) {
            $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        }
        return $u->fresh('roles');
    }

    private function event(User $owner): Event
    {
        return Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Survey Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(3), 'end_datetime' => now()->addDays(3)->addHours(3),
            'visibility_type' => 'Public', 'event_status' => 'Published',
            'published_at' => now(), 'enable_registration' => false,
            // enable_attendance defaults to TRUE in the schema, and
            // SurveyService::isEligible then requires a Present/Late/Excused
            // record before a participant may answer. These tests exercise
            // rating scales and categories, not attendance eligibility, so the
            // event does not track attendance. The eligibility rule itself is
            // deliberately left intact.
            'enable_attendance' => false,
        ]);
    }

    private function survey(Event $e, string $status = 'Draft'): Survey
    {
        return Survey::create([
            'event_id' => $e->event_id, 'title' => 'Evaluation',
            'opening_datetime' => now()->subHour(), 'closing_datetime' => now()->addDay(),
            'anonymous_mode' => true, 'survey_status' => $status,
        ]);
    }

    // ================= CATEGORIES =================

    public function test_a_question_can_be_assigned_a_preset_category(): void
    {
        $o = $this->user('own1.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Rate the venue', 'question_type' => 'Rating',
                'category' => 'Venue',
            ])->assertCreated()
            ->assertJsonPath('data.category', 'Venue');
    }

    public function test_a_category_outside_the_preset_list_is_refused(): void
    {
        $o = $this->user('own2.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Q', 'question_type' => 'ShortText',
                'category' => 'Made Up Category',
            ])->assertStatus(422);
    }

    /** category_order follows the configured preset order, not insertion order. */
    public function test_questions_are_returned_grouped_by_category_order(): void
    {
        $o = $this->user('own3.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        // Added out of order on purpose.
        foreach ([['Overall Event','Overall Q'], ['Venue','Venue Q'], [null,'Legacy Q']] as [$cat,$text]) {
            $this->actingAs($o, 'sanctum')
                ->postJson("/api/v1/surveys/{$s->survey_id}/questions",
                    array_filter(['question_text'=>$text,'question_type'=>'ShortText','category'=>$cat]))
                ->assertCreated();
        }

        $texts = array_column($this->actingAs($o, 'sanctum')
            ->getJson("/api/v1/surveys/{$s->survey_id}")
            ->assertOk()->json('data.questions'), 'question_text');

        // Uncategorised first (order 0), then Venue (1), then Overall Event (6).
        $this->assertSame(['Legacy Q', 'Venue Q', 'Overall Q'], $texts);
    }

    public function test_a_legacy_question_without_a_category_still_works(): void
    {
        $o = $this->user('own4.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $q = SurveyQuestion::create([
            'survey_id' => $s->survey_id, 'question_text' => 'Legacy',
            'question_type' => 'ShortText', 'is_required' => true, 'display_order' => 1,
        ]);

        $this->assertNull($q->category);
        $this->assertSame(0, (int) $q->fresh()->category_order);

        $this->actingAs($o, 'sanctum')->getJson("/api/v1/surveys/{$s->survey_id}")
            ->assertOk()->assertJsonPath('data.questions.0.category', null);
    }

    // ================= RATING SCALE =================

    public function test_a_rating_question_defaults_to_the_one_to_five_scale(): void
    {
        $o = $this->user('own5.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Rate it', 'question_type' => 'Rating',
            ])->assertCreated()
            ->assertJsonPath('data.rating_scale', 5);
    }

    public function test_a_rating_question_can_use_the_one_to_ten_scale(): void
    {
        $o = $this->user('own6.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Rate it', 'question_type' => 'Rating', 'rating_scale' => 10,
            ])->assertCreated()
            ->assertJsonPath('data.rating_scale', 10);
    }

    public function test_an_arbitrary_scale_is_refused(): void
    {
        $o = $this->user('own7.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Rate it', 'question_type' => 'Rating', 'rating_scale' => 73,
            ])->assertStatus(422);
    }

    public function test_a_non_rating_question_carries_no_scale(): void
    {
        $o = $this->user('own8.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Comments', 'question_type' => 'ShortText', 'rating_scale' => 10,
            ])->assertCreated()
            ->assertJsonPath('data.rating_scale', null);
    }

    /** THE CORE RULE: the ceiling is the question's scale, not the outer bound. */
    public function test_a_six_is_refused_on_a_one_to_five_question(): void
    {
        $o = $this->user('own9.sc@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par9.sc@mseuf.edu.ph', ['Participant']);
        $e = $this->event($o);
        $s = $this->survey($e, 'Open');

        $q = SurveyQuestion::create([
            'survey_id' => $s->survey_id, 'question_text' => 'Rate', 'question_type' => 'Rating',
            'rating_scale' => 5, 'is_required' => true, 'display_order' => 1,
        ]);

        $this->actingAs($p, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/submit", [
                'answers' => [['question_id' => $q->question_id, 'rating_value' => 6]],
            ])->assertStatus(422);
    }

    public function test_a_ten_is_accepted_on_a_one_to_ten_question(): void
    {
        $o = $this->user('own10.sc@mseuf.edu.ph', ['Organizer']);
        $p = $this->user('par10.sc@mseuf.edu.ph', ['Participant']);
        $s = $this->survey($this->event($o), 'Open');

        $q = SurveyQuestion::create([
            'survey_id' => $s->survey_id, 'question_text' => 'Rate', 'question_type' => 'Rating',
            'rating_scale' => 10, 'is_required' => true, 'display_order' => 1,
        ]);

        $this->actingAs($p, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/submit", [
                'answers' => [['question_id' => $q->question_id, 'rating_value' => 10]],
            ])->assertCreated();
    }

    public function test_results_report_the_average_against_its_own_scale(): void
    {
        $o = $this->user('own11.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o), 'Open');

        $five = SurveyQuestion::create([
            'survey_id' => $s->survey_id, 'question_text' => 'Venue', 'question_type' => 'Rating',
            'rating_scale' => 5, 'is_required' => false, 'display_order' => 1,
        ]);
        $ten = SurveyQuestion::create([
            'survey_id' => $s->survey_id, 'question_text' => 'Speaker', 'question_type' => 'Rating',
            'rating_scale' => 10, 'is_required' => false, 'display_order' => 2,
        ]);

        foreach ([4, 5] as $v) {
            $this->actingAs($this->user("r{$v}.sc@mseuf.edu.ph", ['Participant']), 'sanctum')
                ->postJson("/api/v1/surveys/{$s->survey_id}/submit", [
                    'answers' => [
                        ['question_id' => $five->question_id, 'rating_value' => $v],
                        ['question_id' => $ten->question_id,  'rating_value' => $v + 4],
                    ],
                ])->assertCreated();
        }

        $questions = $this->actingAs($o, 'sanctum')
            ->getJson("/api/v1/surveys/{$s->survey_id}/results")
            ->assertOk()->json('data.questions');

        $byId = collect($questions)->keyBy('question_id');

        $this->assertSame(5,  $byId[$five->question_id]['rating_scale']);
        $this->assertSame(10, $byId[$ten->question_id]['rating_scale']);
        // Submitted ratings: (4, 8) and (5, 9).
        //   five-point  -> (4 + 5) / 2 = 4.5
        //   ten-point   -> (8 + 9) / 2 = 8.5
        // The denominator travels with each average, and neither is converted
        // to the other's scale.
        $this->assertSame('4.5 / 5',  $byId[$five->question_id]['average_label']);
        $this->assertSame('8.5 / 10', $byId[$ten->question_id]['average_label']);
    }

    /** A Rating question predating scales is treated as 1-5, keeping its data valid. */
    public function test_a_legacy_rating_question_without_a_scale_reads_as_five(): void
    {
        $o = $this->user('own12.sc@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $q = SurveyQuestion::create([
            'survey_id' => $s->survey_id, 'question_text' => 'Legacy rating',
            'question_type' => 'Rating', 'is_required' => true, 'display_order' => 1,
        ]);

        $this->assertNull($q->fresh()->rating_scale);
        $this->assertSame(5, $q->fresh()->effectiveScale());

        $this->actingAs($o, 'sanctum')->getJson("/api/v1/surveys/{$s->survey_id}")
            ->assertOk()->assertJsonPath('data.questions.0.rating_scale', 5);
    }

    // ================= TEMPLATES =================

    private function template(User $owner, string $name, bool $system = false): SurveyTemplate
    {
        $t = SurveyTemplate::create([
            'template_name' => $name, 'description' => 'd',
            'created_by' => $owner->user_id, 'is_system' => $system,
        ]);
        SurveyTemplateQuestion::create([
            'template_id' => $t->template_id, 'question_text' => 'Rate the venue',
            'question_type' => 'Rating', 'category' => 'Venue', 'category_order' => 1,
            'rating_scale' => 10, 'is_required' => true, 'display_order' => 1,
        ]);
        SurveyTemplateQuestion::create([
            'template_id' => $t->template_id, 'question_text' => 'Pick one',
            'question_type' => 'MultipleChoice', 'options_json' => ['A','B'],
            'category' => 'Speaker', 'category_order' => 2,
            'is_required' => false, 'display_order' => 2,
        ]);
        return $t->fresh('questions');
    }

    public function test_the_same_template_name_may_exist_for_two_different_owners(): void
    {
        $a = $this->user('a.tpl@mseuf.edu.ph', ['Organizer']);
        $b = $this->user('b.tpl@mseuf.edu.ph', ['Organizer']);

        $this->template($a, 'Event Evaluation');
        $this->template($b, 'Event Evaluation');

        $this->assertSame(2, SurveyTemplate::where('template_name', 'Event Evaluation')->count());
    }

    public function test_one_owner_cannot_keep_two_templates_with_the_same_name(): void
    {
        $a = $this->user('c.tpl@mseuf.edu.ph', ['Organizer']);
        $this->template($a, 'Event Evaluation');

        $this->actingAs($a, 'sanctum')
            ->postJson('/api/v1/survey-templates', ['template_name' => 'Event Evaluation'])
            ->assertStatus(422);
    }

    public function test_an_organizer_cannot_edit_a_system_template(): void
    {
        $admin = $this->user('adm.tpl@mseuf.edu.ph', ['Administrator']);
        $org   = $this->user('org.tpl@mseuf.edu.ph', ['Organizer']);
        $sys   = $this->template($admin, 'System Evaluation', true);

        $this->actingAs($org, 'sanctum')
            ->patchJson("/api/v1/survey-templates/{$sys->template_id}", ['template_name' => 'Hijacked'])
            ->assertForbidden();

        $this->actingAs($org, 'sanctum')
            ->deleteJson("/api/v1/survey-templates/{$sys->template_id}")
            ->assertForbidden();

        $this->assertSame('System Evaluation', $sys->fresh()->template_name);
    }

    public function test_an_administrator_can_manage_a_system_template(): void
    {
        $admin = $this->user('adm2.tpl@mseuf.edu.ph', ['Administrator']);
        $sys   = $this->template($admin, 'System Evaluation 2', true);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/survey-templates/{$sys->template_id}", ['template_name' => 'Renamed'])
            ->assertOk();

        $this->assertSame('Renamed', $sys->fresh()->template_name);
    }

    public function test_an_organizer_cannot_read_another_organizers_template(): void
    {
        $a = $this->user('d.tpl@mseuf.edu.ph', ['Organizer']);
        $b = $this->user('e.tpl@mseuf.edu.ph', ['Organizer']);
        $t = $this->template($a, 'Private Template');

        $this->actingAs($b, 'sanctum')
            ->getJson("/api/v1/survey-templates/{$t->template_id}")
            ->assertForbidden();
    }

    public function test_an_organizer_can_duplicate_a_system_template_without_changing_it(): void
    {
        $admin = $this->user('adm3.tpl@mseuf.edu.ph', ['Administrator']);
        $org   = $this->user('org3.tpl@mseuf.edu.ph', ['Organizer']);
        $sys   = $this->template($admin, 'Official Evaluation', true);

        $copyId = $this->actingAs($org, 'sanctum')
            ->postJson("/api/v1/survey-templates/{$sys->template_id}/duplicate",
                ['template_name' => 'My Customised Evaluation'])
            ->assertCreated()->json('data.template_id');

        $copy = SurveyTemplate::with('questions')->find($copyId);

        $this->assertFalse($copy->isSystem());
        $this->assertSame($org->user_id, (int) $copy->created_by);
        $this->assertCount(2, $copy->questions);

        // Editing the copy leaves the system template untouched.
        $this->actingAs($org, 'sanctum')
            ->deleteJson("/api/v1/survey-templates/{$copyId}/questions/{$copy->questions->first()->template_question_id}")
            ->assertNoContent();

        $this->assertCount(2, $sys->fresh('questions')->questions);
        $this->assertSame('Official Evaluation', $sys->fresh()->template_name);
    }

    public function test_applying_a_template_copies_full_configuration_into_the_survey(): void
    {
        $o = $this->user('own13.tpl@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));
        $t = $this->template($o, 'Reusable');

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/survey-templates/{$t->template_id}/apply/{$s->survey_id}")
            ->assertOk();

        $questions = $s->fresh('questions.options')->questions;
        $this->assertCount(2, $questions);

        $rating = $questions->firstWhere('question_type', 'Rating');
        $this->assertSame('Venue', $rating->category);
        $this->assertSame(10, $rating->rating_scale);
        $this->assertTrue($rating->is_required);

        // Template options (JSON) became real option rows.
        $choice = $questions->firstWhere('question_type', 'MultipleChoice');
        $this->assertCount(2, $choice->options);
        $this->assertFalse($choice->is_required);
    }

    /** THE INDEPENDENCE RULE: editing the survey must not reach the template. */
    public function test_editing_the_event_survey_does_not_modify_the_source_template(): void
    {
        $o = $this->user('own14.tpl@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));
        $t = $this->template($o, 'Source Template');

        app(SurveyTemplateService::class)->applyToSurvey($t, $s);

        $q = $s->fresh('questions')->questions->first();
        $this->actingAs($o, 'sanctum')
            ->patchJson("/api/v1/surveys/{$s->survey_id}/questions/{$q->question_id}",
                ['question_text' => 'Completely rewritten'])
            ->assertOk();

        $this->assertSame('Rate the venue', $t->fresh('questions')->questions->first()->question_text);
    }

    public function test_a_survey_can_be_saved_as_an_organizer_template(): void
    {
        $o = $this->user('own15.tpl@mseuf.edu.ph', ['Organizer']);
        $s = $this->survey($this->event($o));

        $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/questions", [
                'question_text' => 'Rate the food', 'question_type' => 'Rating',
                'category' => 'Facilities', 'rating_scale' => 10,
            ])->assertCreated();

        $id = $this->actingAs($o, 'sanctum')
            ->postJson("/api/v1/surveys/{$s->survey_id}/save-as-template",
                ['template_name' => 'My Saved Survey'])
            ->assertCreated()->json('data.template_id');

        $t = SurveyTemplate::with('questions')->find($id);

        $this->assertFalse($t->isSystem());
        $this->assertSame($o->user_id, (int) $t->created_by);
        $this->assertSame('Facilities', $t->questions->first()->category);
        $this->assertSame(10, $t->questions->first()->rating_scale);
    }

    public function test_template_listing_separates_system_from_mine(): void
    {
        $admin = $this->user('adm4.tpl@mseuf.edu.ph', ['Administrator']);
        $a     = $this->user('f.tpl@mseuf.edu.ph', ['Organizer']);
        $b     = $this->user('g.tpl@mseuf.edu.ph', ['Organizer']);

        $this->template($admin, 'Official One', true);
        $this->template($a, 'A Personal');
        $this->template($b, 'B Personal');

        $data = $this->actingAs($a, 'sanctum')
            ->getJson('/api/v1/survey-templates')->assertOk()->json('data');

        $mine = array_column($data['mine'], 'template_name');
        $this->assertContains('A Personal', $mine);
        $this->assertNotContains('B Personal', $mine,
            "An organizer must not see another organizer's templates.");
        $this->assertContains('Official One', array_column($data['system'], 'template_name'));
    }
}
