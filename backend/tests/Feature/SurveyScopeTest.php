<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, Survey, SurveyQuestion, SurveyQuestionOption, SurveyAnswer};
use App\Services\SurveyService;
use App\Services\Reporting\{EventAnalyticsService, GeminiNarrativeService};
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;

/**
 * SURVEY FIGURES BELONG TO THEIR OWN SURVEY AND EVENT - including the
 * overall rating the report, the PDF and the Gemini facts carry.
 */
class SurveyScopeTest extends TestCase
{
    use UsesEunifySchema;

    private function user(string $prefix, array $roles = ['Participant']): User
    {
        $email = $prefix . '.' . uniqid() . '@mseuf.edu.ph';
        $u = User::create(['first_name' => ucfirst($prefix), 'last_name' => 'Scp', 'email' => $email,
            'employee_number' => 'Q' . substr(md5($email), 0, 8), 'password_hash' => Hash::make('Password123'),
            'account_type' => 'Student', 'account_status' => 'Active']);
        foreach ($roles as $r) $u->roles()->attach(Role::firstOrCreate(['role_name' => $r])->role_id, ['assigned_at' => now()]);
        return $u;
    }

    private function eventWithSurvey(User $owner, string $title): array
    {
        $e = Event::create(['organizer_id' => $owner->user_id,
            'category_id' => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => $title, 'description' => 'd', 'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->subDays(3), 'end_datetime' => now()->subDays(2), 'visibility_type' => 'Public',
            'event_status' => 'Completed', 'published_at' => now()->subWeek(),
            'enable_registration' => false, 'enable_attendance' => false, 'enable_surveys' => true]);
        $sv = Survey::create(['event_id' => $e->event_id, 'title' => "{$title} eval", 'opening_datetime' => now()->subDays(2),
            'closing_datetime' => now()->addDay(), 'anonymous_mode' => false, 'survey_status' => 'Open']);
        $rating = SurveyQuestion::create(['survey_id' => $sv->survey_id, 'question_text' => 'Overall',
            'question_type' => 'Rating', 'rating_scale' => 5, 'display_order' => 1, 'is_required' => true]);
        $choice = SurveyQuestion::create(['survey_id' => $sv->survey_id, 'question_text' => 'Format',
            'question_type' => 'MultipleChoice', 'display_order' => 2, 'is_required' => false]);
        $opt = SurveyQuestionOption::create(['question_id' => $choice->question_id, 'option_text' => 'Lecture', 'display_order' => 1]);
        return compact('e', 'sv', 'rating', 'choice', 'opt');
    }

    private function code(callable $fn): ?string
    {
        try { $fn(); return null; }
        catch (HttpResponseException $ex) { return json_decode($ex->getResponse()->getContent(), true)['error']['code']; }
    }

    public function test_an_option_from_another_question_is_refused(): void
    {
        $owner = $this->user('own', ['Organizer']);
        $A = $this->eventWithSurvey($owner, 'Alpha');
        $B = $this->eventWithSurvey($owner, 'Bravo');
        $svc = app(SurveyService::class);

        $this->assertSame('OPTION_NOT_IN_QUESTION', $this->code(fn () => $svc->assertAnswersAcceptable($A['sv'], [
            ['question_id' => $A['rating']->question_id, 'rating_value' => 4],
            ['question_id' => $A['choice']->question_id, 'selected_option_id' => $B['opt']->option_id]])));
        $this->assertSame('QUESTION_NOT_IN_SURVEY', $this->code(fn () => $svc->assertAnswersAcceptable($A['sv'], [
            ['question_id' => $B['rating']->question_id, 'rating_value' => 4]])));
        $this->assertNull($this->code(fn () => $svc->assertAnswersAcceptable($A['sv'], [
            ['question_id' => $A['rating']->question_id, 'rating_value' => 4],
            ['question_id' => $A['choice']->question_id, 'selected_option_id' => $A['opt']->option_id]])));
    }

    public function test_a_stray_answer_row_cannot_move_another_events_overall_rating(): void
    {
        $owner = $this->user('own2', ['Organizer']);
        $A = $this->eventWithSurvey($owner, 'Alpha');
        $B = $this->eventWithSurvey($owner, 'Bravo');
        $svc = app(SurveyService::class);
        $svc->submitResponse($A['sv'], $this->user('a1')->user_id, null, [['question_id' => $A['rating']->question_id, 'rating_value' => 2]]);
        $svc->submitResponse($B['sv'], $this->user('b1')->user_id, null, [['question_id' => $B['rating']->question_id, 'rating_value' => 5]]);
        // A row written outside the API, filed under B but naming A's question.
        SurveyAnswer::create(['survey_id' => $B['sv']->survey_id, 'question_id' => $A['rating']->question_id,
            'rating_value' => 1, 'answer_group' => 'stray', 'created_at' => now()]);

        $b = app(EventAnalyticsService::class)->snapshot($B['e']->fresh());
        $this->assertSame(5.0, (float) $b['survey']['overall_rating']['average']);
        $this->assertSame(1, $b['survey']['overall_rating']['response_count']);
        $a = app(EventAnalyticsService::class)->snapshot($A['e']->fresh());
        $this->assertSame(2.0, (float) $a['survey']['overall_rating']['average']);

        // The Gemini facts for B carry B's survey only.
        $facts = json_encode(GeminiNarrativeService::facts($b));
        $this->assertStringContainsString('Bravo', $facts);
        $this->assertStringNotContainsString('Alpha', $facts);
        $this->assertSame(5.0, (float) GeminiNarrativeService::facts($b)['survey_summary']['overall_rating']['average']);
    }
}
