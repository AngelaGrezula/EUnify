<?php
namespace App\Services;

use App\Models\{Survey, SurveyQuestion, SurveyQuestionOption, SurveySubmission, SurveyAnswer, SurveyTemplate, SurveyAccessRequest};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Survey rules, including the anonymity mechanism.
 *
 * THE CENTRAL RULE (see submitResponse):
 *   survey.anonymous_mode === false -> answers carry submission_id (attributable)
 *   survey.anonymous_mode === true  -> answers carry submission_id = NULL
 *
 * We deliberately do NOT store the link and then hide it in the API, because
 * hiding happens at read time while the link would still be stored - one SQL
 * join would undo it. Not writing it is the only real safeguard.
 */
class SurveyService
{
    /** Copy a template's questions into a live survey. The survey is then independent. */
    public function applyTemplate(Survey $survey, SurveyTemplate $template): void
    {
        DB::transaction(function () use ($survey, $template) {
            foreach ($template->questions as $tq) {
                $question = SurveyQuestion::create([
                    'survey_id'     => $survey->survey_id,
                    'question_text' => $tq->question_text,
                    'question_type' => $tq->question_type,
                    'is_required'   => true,
                    'display_order' => $tq->display_order,
                ]);
                foreach ((array) ($tq->options_json ?? []) as $i => $optionText) {
                    SurveyQuestionOption::create([
                        'question_id'   => $question->question_id,
                        'option_text'   => $optionText,
                        'display_order' => $i + 1,
                    ]);
                }
            }
        });
    }

    /**
     * Record a response.
     *
     * Everything happens in one transaction so a failure part-way cannot leave
     * a submission row without its answers (or vice versa).
     */
    public function submitResponse(Survey $survey, ?int $userId, ?int $externalParticipantId, array $answers): SurveySubmission
    {
        // Exactly one participant. Mirrors the database trigger
        // trg_submission_participant_bi/bu.
        AttendanceService::assertExactlyOneParticipant($userId, $externalParticipantId);

        if (! $survey->isAcceptingResponses()) {
            $this->fail(422, 'SURVEY_CLOSED', 'This survey is not currently accepting responses.');
        }

        // #5 - eligibility. A survey evaluates an event the respondent actually
        // took part in. Without this check any authenticated participant could
        // answer any open survey, which would corrupt the evaluation data.
        if ($userId) {
            $this->assertEligible($survey, $userId);
        }

        // The same rule for a guest respondent. Without it the guest survey
        // route would be the one way into this service that skips eligibility,
        // and an external participant could answer an evaluation for an event
        // they never registered for or attended.
        if ($externalParticipantId) {
            $this->assertEligibleExternal($survey, $externalParticipantId);
        }

        return DB::transaction(function () use ($survey, $userId, $externalParticipantId, $answers) {

            // Duplicate prevention is enforced by the DB unique constraint.
            $already = SurveySubmission::where('survey_id', $survey->survey_id)
                ->when($userId, fn ($q) => $q->where('user_id', $userId))
                ->when($externalParticipantId, fn ($q) => $q->where('external_participant_id', $externalParticipantId))
                ->exists();
            if ($already) {
                $this->fail(409, 'ALREADY_SUBMITTED', 'You have already responded to this survey.');
            }

            $submission = SurveySubmission::create([
                'survey_id'               => $survey->survey_id,
                'user_id'                 => $userId,
                'external_participant_id' => $externalParticipantId,
                'submitted_at'            => now(),
            ]);

            // A fresh random group id per submission. It lets us analyse one
            // respondent's answers together WITHOUT identifying them. It is
            // stored on the answers only, never on the submission.
            $answerGroup = (string) Str::uuid();

            $isAnonymous = $survey->isAnonymous();

            // For anonymous surveys we truncate the timestamp to the hour and
            // shuffle insertion order, to reduce timing correlation between
            // the submission row and the answer rows.
            $timestamp = $isAnonymous ? now()->startOfHour() : now();
            if ($isAnonymous) {
                shuffle($answers);
            }

            foreach ($answers as $answer) {
                // A blank entry (an optional question left unanswered) is not
                // stored: it is not a response, and counting it would inflate
                // that question's response count.
                if (! self::hasValue($answer)) continue;
                SurveyAnswer::create([
                    'survey_id'          => $survey->survey_id,
                    'question_id'        => $answer['question_id'],

                    // ***** THE ANONYMITY RULE *****
                    'submission_id'      => $isAnonymous ? null : $submission->submission_id,

                    'answer_text'        => $answer['answer_text']        ?? null,
                    'rating_value'       => $answer['rating_value']       ?? null,
                    'selected_option_id' => $answer['selected_option_id'] ?? null,
                    'answer_group'       => $answerGroup,
                    'created_at'         => $timestamp,
                ]);
            }

            // The log records THAT the user submitted, never what they said.
            ActivityLogger::log('survey.submitted', 'Survey',
                "Response submitted to survey #{$survey->survey_id}" . ($isAnonymous ? ' (anonymous)' : ''),
                $userId, 'Survey', $survey->survey_id);

            return $submission;
        });
    }

    /**
     * Aggregate results.
     * There is no mode that reveals identity for an anonymous survey - because
     * the data model does not contain it.
     */
    /** Does this submitted answer carry a rating, an option or non-empty text? */
    public static function hasValue(array $answer): bool
    {
        return ($answer['rating_value'] ?? null) !== null
            || ! empty($answer['selected_option_id'])
            || trim((string) ($answer['answer_text'] ?? '')) !== '';
    }

    public function results(Survey $survey): array
    {
        $out = [];
        // Ordered by category so the grouped results read the same way the
        // participant answered. reorder() drops the relation's display_order.
        $orderedQuestions = $survey->questions()->reorder()
            ->orderBy('category_order')->orderBy('display_order')->get();

        foreach ($orderedQuestions as $question) {
            // Scoped to THIS survey as well as the question, and only answers
            // that carry a value count as responses to it.
            $answers = SurveyAnswer::where('survey_id', $survey->survey_id)
                ->where('question_id', $question->question_id)
                ->where(fn ($q) => $q->whereNotNull('rating_value')
                    ->orWhereNotNull('selected_option_id')
                    ->orWhere(fn ($t) => $t->whereNotNull('answer_text')->where('answer_text', '!=', '')))
                ->get();
            $entry = [
                'question_id'   => $question->question_id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'category'      => $question->category,
                'response_count'=> $answers->count(),
            ];

            if ($question->question_type === 'Rating') {
                // THE DENOMINATOR TRAVELS WITH THE AVERAGE.
                //
                // 4.4 and 8.7 are not comparable without knowing they came from
                // a 1-5 and a 1-10 question. The scale is returned alongside the
                // average so a reader - and any later aggregation - can never
                // mistake one for the other.
                $scale  = $question->effectiveScale();
                $values = $answers->pluck('rating_value')->filter();

                $entry['rating_scale']   = $scale;
                $entry['average']        = $values->count() ? round($values->avg(), 2) : null;
                $entry['average_label']  = $values->count()
                    ? round($values->avg(), 2) . ' / ' . $scale
                    : null;
                $entry['distribution']   = collect(range(1, $scale))
                    ->mapWithKeys(fn ($n) => [$n => $values->filter(fn ($v) => (int) $v === $n)->count()]);
            } elseif ($question->question_type === 'MultipleChoice') {
                $entry['options'] = $question->options->map(fn ($o) => [
                    'option_text' => $o->option_text,
                    'count'       => $answers->where('selected_option_id', $o->option_id)->count(),
                ]);
            } else {
                // Free text is listed WITHOUT attribution when anonymous.
                $entry['responses'] = $answers->pluck('answer_text')->filter()->values();
            }
            $out[] = $entry;
        }

        return [
            'survey_id'        => $survey->survey_id,
            'anonymous_mode'   => $survey->isAnonymous(),
            'submission_count' => $survey->submissions()->count(),
            'questions'        => $out,
            // Grouped view for the results screen. Uncategorised questions keep
            // working and appear under a null category rather than disappearing.
            'categories'       => collect($out)->groupBy(fn ($q) => $q['category'] ?? '')
                ->map(fn ($qs, $name) => [
                    'category'  => $name === '' ? null : $name,
                    'questions' => $qs->pluck('question_id')->values(),
                ])->values(),
        ];
    }

    /**
     * May this user answer?
     *
     *   registration-required event -> must hold an active registration
     *   attendance-enabled event    -> must have an attendance record
     *
     * When neither is enabled the event is open, so anyone who can see it may
     * respond. The main organizer is always eligible (it is their event).
     *
     * COLLABORATION IS NOT ELIGIBILITY. An accepted collaborator used to be
     * returned eligible unconditionally here, which let someone who never
     * registered for and never attended the event answer its evaluation -
     * collaborator status granting a participant right. A collaborator who
     * genuinely took part still passes through the registration / attendance
     * checks below like anybody else, and one who did not can ask the
     * organizer through the existing survey access request.
     *
     * Running the survey is a separate concern and is unaffected: opening,
     * closing, editing and reading results are gated by
     * EventPolicy::manageSurvey, never by this method.
     */
    public function isEligible(Survey $survey, int $userId): bool
    {
        $event = $survey->event;

        if ((int) $event->organizer_id === $userId) return true;

        if ($event->enable_registration) {
            $registered = DB::table('event_registrations')
                ->where('event_id', $event->event_id)->where('user_id', $userId)
                ->where('registration_status', 'Registered')->exists();
            if (! $registered) return false;
        }

        // An organizer-approved access request unlocks the survey for THIS
        // participant only. Checked before the attendance rule so an approved
        // exception overrides a missing record - which is the whole point.
        $approved = SurveyAccessRequest::where('survey_id', $survey->survey_id)
            ->where('user_id', $userId)
            ->where('request_status', 'Approved')
            ->exists();
        if ($approved) return true;

        if ($event->enable_attendance) {
            $attended = DB::table('attendance_records')
                ->join('attendance_sessions', 'attendance_sessions.session_id', '=', 'attendance_records.session_id')
                ->where('attendance_sessions.event_id', $event->event_id)
                ->where('attendance_records.user_id', $userId)
                ->whereIn('attendance_records.attendance_status', ['Present', 'Late', 'Excused'])
                ->exists();
            if (! $attended) return false;
        }

        /**
         * THE OPEN-EVENT FALL-THROUGH STILL RESPECTS TARGETING.
         *
         * With neither registration nor attendance enabled the two checks
         * above are skipped and the event is "open" - but open to its
         * AUDIENCE, not to everyone who can see it. Without this, a
         * department-targeted event with both switches off let an untargeted
         * person answer its evaluation, which would then be counted in the
         * organizer's analytics and narrative report.
         *
         * Every path that reaches here has already passed the registration or
         * attendance rule, and both of those are themselves gated on
         * eligibility, so this only decides the case where neither applies.
         * It asks the same single authority the rest of the system asks.
         */
        $user = \App\Models\User::find($userId);

        return $user !== null && $user->can('participate', $event);
    }

    protected function assertEligible(Survey $survey, int $userId): void
    {
        if ($this->isEligible($survey, $userId)) return;

        $this->fail(403, 'SURVEY_NOT_ELIGIBLE',
            'This survey is for people who took part in the event. If you attended but '
          . 'your attendance was not recorded, ask the organizer to record it or to grant '
          . 'you access.');
    }

    public function hasSubmitted(Survey $survey, int $userId): bool
    {
        return SurveySubmission::where('survey_id', $survey->survey_id)->where('user_id', $userId)->exists();
    }

    /**
     * May this GUEST answer?
     *
     * The same two rules isEligible() applies to a university participant,
     * read through external_participant_id instead of user_id, because
     * registrations, attendance records and submissions all carry either one
     * or the other. Deliberately a sibling method rather than a branch inside
     * isEligible(): the organizer short-circuit and the survey access request
     * are user-only concepts (a guest has no user_id to match on), so folding
     * the two together would mean carrying null checks through rules that can
     * never apply.
     */
    public function isEligibleExternal(Survey $survey, int $externalParticipantId): bool
    {
        $event = $survey->event;

        if ($event->enable_registration) {
            $registered = DB::table('event_registrations')
                ->where('event_id', $event->event_id)
                ->where('external_participant_id', $externalParticipantId)
                ->where('registration_status', 'Registered')->exists();
            if (! $registered) return false;
        }

        if ($event->enable_attendance) {
            $attended = DB::table('attendance_records')
                ->join('attendance_sessions', 'attendance_sessions.session_id', '=', 'attendance_records.session_id')
                ->where('attendance_sessions.event_id', $event->event_id)
                ->where('attendance_records.external_participant_id', $externalParticipantId)
                ->whereIn('attendance_records.attendance_status', ['Present', 'Late', 'Excused'])
                ->exists();
            if (! $attended) return false;
        }

        return true;
    }

    public function hasSubmittedExternal(Survey $survey, int $externalParticipantId): bool
    {
        return SurveySubmission::where('survey_id', $survey->survey_id)
            ->where('external_participant_id', $externalParticipantId)->exists();
    }

    protected function assertEligibleExternal(Survey $survey, int $externalParticipantId): void
    {
        if ($this->isEligibleExternal($survey, $externalParticipantId)) return;

        $this->fail(403, 'SURVEY_NOT_ELIGIBLE',
            'This survey is for people who took part in the event. If you attended but '
          . 'your attendance was not recorded, ask the organizer to record it.');
    }

    /**
     * Rules that belong to the QUESTIONS rather than to the request body.
     *
     * RATING SCALE ENFORCEMENT is per question, because the scale is a property
     * of the question: validating only "between 1 and 10" in the request would
     * let a 1-5 question accept a 7 and silently corrupt its average.
     *
     * Shared by the university and guest submit routes so a guest response can
     * never be accepted under looser rules than a participant's.
     */
    public function assertAnswersAcceptable(Survey $survey, array $answers): void
    {
        $scales = $survey->questions()->pluck('rating_scale', 'question_id');

        // EVERY ANSWER MUST BELONG TO THIS SURVEY. The request rules only check
        // that a question_id exists somewhere, so an answer could name a
        // question of ANOTHER survey - even another event's - and results()
        // would then count it there. Refused outright.
        $foreign = collect($answers)->pluck('question_id')
            ->reject(fn ($id) => $scales->has($id));
        if ($foreign->isNotEmpty()) {
            $this->fail(422, 'QUESTION_NOT_IN_SURVEY', 'One of the answers does not belong to this survey.');
        }
        // A chosen option must be one of that question's own options.
        foreach ($answers as $answer) {
            if (! empty($answer['selected_option_id'])
                && ! \App\Models\SurveyQuestionOption::where('option_id', $answer['selected_option_id'])
                        ->where('question_id', $answer['question_id'])->exists()) {
                $this->fail(422, 'OPTION_NOT_IN_QUESTION', 'One of the selected options does not belong to its question.');
            }
        }

        foreach ($answers as $answer) {
            $value = $answer['rating_value'] ?? null;
            if ($value === null) continue;

            $max = $scales[$answer['question_id']] ?? config('eunify.default_rating_scale');
            if ($value < 1 || $value > $max) {
                $this->fail(422, 'RATING_OUT_OF_SCALE',
                    "One of your ratings is outside the 1-{$max} scale for that question.");
            }
        }

        // Every required question must be answered - with a value. An entry
        // carrying no rating, no option and no text is not an answer.
        $answered = collect($answers)->filter(fn ($a) => self::hasValue($a))->pluck('question_id')->all();
        $missing  = $survey->questions()->where('is_required', true)
            ->whereNotIn('question_id', $answered)->pluck('question_text');

        if ($missing->isNotEmpty()) {
            $this->fail(422, 'REQUIRED_QUESTIONS_MISSING',
                'Please answer all required questions.', $missing);
        }
    }

    /**
     * The questions as a respondent sees them, ordered by category then
     * position within the category.
     *
     * Lives here rather than in a controller because the university and guest
     * survey endpoints must present the SAME form - a second copy of this
     * shaping is how the two would drift apart on ordering, rating scales or
     * option ids.
     *
     * reorder() CLEARS the ordering the relation already carries.
     * Survey::questions() is declared with ->orderBy('display_order') and
     * Laravel APPENDS further clauses, so without it the SQL reads
     * "ORDER BY display_order, category_order, display_order" - display_order
     * wins and questions come back in creation order, never grouped by
     * category.
     */
    public function questionsPayload(Survey $survey): array
    {
        return $survey->questions()->reorder()
            ->orderBy('category_order')     // 0 = uncategorised, so legacy leads
            ->orderBy('display_order')
            ->with('options')
            ->get()
            ->map(fn ($q) => [
                'question_id'   => $q->question_id,
                'question_text' => $q->question_text,
                'question_type' => $q->question_type,
                'category'      => $q->category,
                // Non-Rating questions report null; a Rating question always
                // reports the scale its answers will be validated against.
                'rating_scale'  => $q->question_type === 'Rating' ? $q->effectiveScale() : null,
                'is_required'   => $q->is_required,
                'options'       => $q->options->map(fn ($o) => [
                    'option_id' => $o->option_id, 'option_text' => $o->option_text,
                ]),
            ])->all();
    }

    protected function fail(int $status, string $code, string $message, $details = null): void
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null) $error['details'] = $details;

        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => $error,
        ], $status));
    }
}
