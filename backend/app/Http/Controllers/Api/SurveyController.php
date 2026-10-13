<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Event, Survey, SurveyQuestion, SurveyQuestionOption, SurveyTemplate, SurveyAnswer, SurveySubmission, SurveyAccessRequest};
use App\Services\{SurveyService, ActivityLogger};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SurveyController extends Controller
{
    public function __construct(private SurveyService $surveys) {}

    /**
     * Templates this user may start a survey from.
     *
     * Returns two buckets. SYSTEM templates are institution-wide and read-only
     * to an organizer; MY templates belong to the caller. An organizer never
     * sees another organizer's templates, which is why the query is scoped by
     * created_by rather than returning everything Active.
     */
    public function templates(Request $request)
    {
        $userId = $request->user()->user_id;

        $active = SurveyTemplate::with('questions')->where('template_status','Active');

        return $this->ok([
            'system' => (clone $active)->where('is_system', true)->orderBy('template_name')->get(),
            'mine'   => (clone $active)->where('is_system', false)
                            ->where('created_by', $userId)->orderBy('template_name')->get(),
        ]);
    }

    public function index(Request $request, Event $event)
    {
        $this->authorize('view', $event);
        $user = $request->user();

        // The people running the event: the full rows, with submission counts.
        if ($this->readsAsManager($user, $event)) {
            return $this->ok($event->surveys()->withCount('submissions')->get());
        }

        // A participant: the survey list WITHOUT submission counts, and only
        // when the event is theirs to take part in (or they already answered
        // one of its surveys). Seeing the event - a read-only preview of a
        // Public or Internal event - is not enough.
        $surveys = $event->surveys()->get();
        $answered = $surveys->contains(fn ($sv) => $this->surveys->hasSubmitted($sv, $user->user_id));
        if (! $user->can('participate', $event) && ! $answered) {
            return $this->fail('SURVEY_NOT_ELIGIBLE', 'This event is not open to you.', 403);
        }

        return $this->ok($surveys->map(fn ($sv) => $sv->only([
            'survey_id', 'event_id', 'title', 'description', 'opening_datetime',
            'closing_datetime', 'anonymous_mode', 'survey_status',
        ]))->values());
    }

    /**
     * SURVEY MANAGEMENT DATA - submission counts, and the questionnaire
     * regardless of eligibility - needs manageSurvey: administrator, owner, or
     * a collaborator granted can_manage_survey. Being a collaborator
     * (viewManagement) is not enough; a pending invitation or an accepted one
     * without survey rights reads surveys like anyone else, as a participant
     * if they are eligible.
     */
    protected function readsAsManager($user, Event $event): bool
    {
        return $user->can('manageSurvey', $event);
    }

    /**
     * May this person read the QUESTIONNAIRE? The people running the event;
     * otherwise someone who can see the event AND may take part in it, may
     * answer this survey (an approved access request, a recorded attendance)
     * or already answered it. A read-only preview alone is not enough.
     */
    protected function mayReadQuestionnaire($user, Survey $survey): bool
    {
        $event = $survey->event;
        if ($this->readsAsManager($user, $event)) return true;
        if (! $user->can('view', $event)) return false;

        return $user->can('participate', $event)
            || $this->surveys->hasSubmitted($survey, $user->user_id)
            || $this->surveys->isEligible($survey, $user->user_id);
    }

    public function store(Request $request, Event $event)
    {
        $this->authorize('manageSurvey', $event);
        $data = $request->validate([
            'title'            => ['required','string','max:255'],
            'description'      => ['nullable','string'],
            'template_id'      => ['nullable','integer','exists:survey_templates,template_id'],
            'opening_datetime' => ['required','date'],
            'closing_datetime' => ['required','date','after:opening_datetime'],
            'anonymous_mode'   => ['required','boolean'],
        ]);

        $survey = Survey::create([...$data, 'event_id'=>$event->event_id, 'survey_status'=>'Draft']);

        if (! empty($data['template_id'])) {
            // Questions are COPIED. Editing the template later never mutates a
            // survey that people have already answered.
            $this->surveys->applyTemplate($survey, SurveyTemplate::with('questions')->find($data['template_id']));
        }

        ActivityLogger::log('survey.created','Survey',"Created survey: {$survey->title}",
            $request->user()->user_id,'Survey',$survey->survey_id);

        return $this->ok($survey->load('questions.options'), [], 201);
    }

    public function show(Request $request, Survey $survey)
    {
        // Ordered by CATEGORY then position within the category, so the
        // participant sees questions grouped the way the organizer arranged
        // them. The ordering and shaping now live in SurveyService, because the
        // guest survey route has to present the IDENTICAL form and a second
        // copy here is how the two would drift.
        // NOTHING GATED THIS ROUTE. Any signed-in account could read any
        // survey by its id - including the survey of an Internal or
        // Invitation-Only event that account cannot even see. A survey belongs
        // to its event, so it is readable exactly when the event is: the same
        // 'view' gate as surveys index, sessions and programme items. Staff and
        // collaborators pass it by their own clauses, so survey editing is
        // unaffected. Whether the viewer may ANSWER is still `eligible` below.
        $this->authorize('view', $survey->event);
        // ...and the QUESTIONS only to someone the survey can concern. A
        // read-only preview of the event (Public, or Internal outside the
        // targets) shows that the event exists, not its questionnaire.
        if (! $this->mayReadQuestionnaire($request->user(), $survey)) {
            return $this->fail('SURVEY_NOT_ELIGIBLE', 'This event is not open to you.', 403);
        }

        $survey->load('event:event_id,title');
        $userId = $request->user()->user_id;

        return $this->ok([
            'survey_id'        => $survey->survey_id,
            'title'            => $survey->title,
            'description'      => $survey->description,
            'event'            => ['event_id'=>$survey->event->event_id,'title'=>$survey->event->title],
            'anonymous_mode'   => $survey->isAnonymous(),
            'survey_status'    => $survey->survey_status,
            'opening_datetime' => $survey->opening_datetime?->toIso8601String(),
            'closing_datetime' => $survey->closing_datetime?->toIso8601String(),
            'accepting'        => $survey->isAcceptingResponses(),
            'already_submitted'=> $this->surveys->hasSubmitted($survey, $userId),
            // #5 - lets the client show a locked state with a real reason
            // instead of letting the user fill in a form that will be refused.
            'eligible'         => $this->surveys->isEligible($survey, $userId),
            'questions'        => $this->surveys->questionsPayload($survey),
        ]);
    }

    public function update(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);
        $data = $request->validate([
            'title'            => ['sometimes','string','max:255'],
            'description'      => ['nullable','string'],
            'opening_datetime' => ['sometimes','date'],
            'closing_datetime' => ['sometimes','date'],
            'anonymous_mode'   => ['sometimes','boolean'],
        ]);

        // Anonymity may never be flipped once anyone has responded under a promise.
        if (array_key_exists('anonymous_mode',$data)
            && (bool)$data['anonymous_mode'] !== (bool)$survey->anonymous_mode
            && $survey->anonymityIsLocked()) {
            return $this->fail('ANONYMITY_LOCKED',
                'This survey already has responses. Its anonymity setting can no longer be changed.', 409);
        }

        $survey->update($data);
        return $this->ok($survey->fresh());
    }

    /**
     * Position of a preset category in the configured list.
     *
     * Stored alongside the label so the database can order categories without
     * the application having to re-derive the preset order on every read, and
     * so an uncategorised question (order 0) sorts first rather than last.
     */
    protected function categoryOrder(?string $category): int
    {
        if ($category === null) return 0;
        $i = array_search($category, config('eunify.survey_categories'), true);
        return $i === false ? 0 : $i + 1;
    }

    public function addQuestion(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);

        // Editing questions after people have answered would invalidate responses.
        if ($survey->submissions()->exists()) {
            return $this->fail('SURVEY_HAS_RESPONSES',
                'This survey already has responses, so its questions can no longer be changed.', 409);
        }

        $data = $request->validate([
            'question_text' => ['required','string'],
            'question_type' => ['required','in:Rating,ShortText,MultipleChoice'],
            'is_required'   => ['boolean'],
            // Preset categories only. An arbitrary label would defeat grouping.
            'category'      => ['nullable', Rule::in(config('eunify.survey_categories'))],
            // A scale belongs to a Rating question and to nothing else.
            'rating_scale'  => ['nullable','integer', Rule::in(config('eunify.rating_scales'))],
            'options'       => ['required_if:question_type,MultipleChoice','array','min:2'],
            'options.*'     => ['string','max:255'],
        ]);

        $question = SurveyQuestion::create([
            'survey_id'      => $survey->survey_id,
            'question_text'  => $data['question_text'],
            'question_type'  => $data['question_type'],
            'category'       => $data['category'] ?? null,
            'category_order' => $this->categoryOrder($data['category'] ?? null),
            // Rating questions default to 1-5, the scale that existed before
            // scales were configurable. Other types never carry one.
            'rating_scale'   => $data['question_type'] === 'Rating'
                                ? ($data['rating_scale'] ?? config('eunify.default_rating_scale'))
                                : null,
            'is_required'    => $data['is_required'] ?? true,
            'display_order'  => ($survey->questions()->max('display_order') ?? 0) + 1,
        ]);

        foreach ($data['options'] ?? [] as $i => $text) {
            SurveyQuestionOption::create([
                'question_id'=>$question->question_id,'option_text'=>$text,'display_order'=>$i+1,
            ]);
        }

        return $this->ok($question->load('options'), [], 201);
    }

    /**
     * Edit a question while the survey has no responses.
     * Same guard as addQuestion: once anyone has answered, changing a question
     * would invalidate their response.
     */
    public function updateQuestion(Request $request, Survey $survey, SurveyQuestion $question)
    {
        $this->authorize('manageSurvey', $survey->event);

        if ($question->survey_id !== $survey->survey_id) {
            return $this->fail('NOT_FOUND','That question does not belong to this survey.',404);
        }
        if ($survey->submissions()->exists()) {
            return $this->fail('SURVEY_HAS_RESPONSES',
                'This survey already has responses, so its questions can no longer be changed.', 409);
        }

        $data = $request->validate([
            'question_text' => ['sometimes','string'],
            'question_type' => ['sometimes','in:Rating,ShortText,MultipleChoice'],
            'is_required'   => ['sometimes','boolean'],
            'category'      => ['nullable', Rule::in(config('eunify.survey_categories'))],
            'rating_scale'  => ['nullable','integer', Rule::in(config('eunify.rating_scales'))],
            'display_order' => ['sometimes','integer','min:0'],
            'options'       => ['sometimes','array','min:2'],
            'options.*'     => ['string','max:255'],
        ]);

        if (array_key_exists('category', $data)) {
            $data['category_order'] = $this->categoryOrder($data['category']);
        }
        // Keep the scale consistent with the type: a question switched away
        // from Rating must not keep a dangling scale.
        $type = $data['question_type'] ?? $question->question_type;
        if ($type !== 'Rating') {
            $data['rating_scale'] = null;
        } elseif (array_key_exists('rating_scale', $data) && $data['rating_scale'] === null) {
            $data['rating_scale'] = config('eunify.default_rating_scale');
        }

        $question->update(collect($data)->except('options')->all());

        // Replacing the option list is only meaningful for MultipleChoice.
        if (array_key_exists('options', $data)) {
            $question->options()->delete();
            foreach ($data['options'] as $i => $text) {
                SurveyQuestionOption::create([
                    'question_id'=>$question->question_id,'option_text'=>$text,'display_order'=>$i+1,
                ]);
            }
        }

        return $this->ok($question->fresh('options'));
    }

    public function deleteQuestion(Request $request, Survey $survey, SurveyQuestion $question)
    {
        $this->authorize('manageSurvey', $survey->event);
        if ($survey->submissions()->exists()) {
            return $this->fail('SURVEY_HAS_RESPONSES','Questions cannot be removed after responses exist.',409);
        }
        $question->delete();
        return response()->noContent();
    }

    public function open(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);
        if ($survey->questions()->count() === 0) {
            return $this->fail('NO_QUESTIONS','Add at least one question before opening the survey.',422);
        }
        $survey->update(['survey_status'=>'Open']);
        return $this->ok($survey->fresh());
    }

    public function close(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);
        $survey->update(['survey_status'=>'Closed']);
        return $this->ok($survey->fresh());
    }

    /**
     * Submit a response.
     *
     * The response deliberately returns NO answer id and NO submission id, so a
     * client cannot correlate its submission with stored rows.
     */
    public function submit(Request $request, Survey $survey)
    {
        $data = $request->validate([
            'answers'                      => ['required','array','min:1'],
            'answers.*.question_id'        => ['required','integer','exists:survey_questions,question_id'],
            'answers.*.answer_text'        => ['nullable','string','max:5000'],
            // Outer bound only. The REAL ceiling is the owning question's
            // configured scale, checked below - a 1-5 question rejects a 6.
            'answers.*.rating_value'       => ['nullable','integer','between:1,10'],
            'answers.*.selected_option_id' => ['nullable','integer','exists:survey_question_options,option_id'],
        ]);

        // Rating scales and required questions are properties of the QUESTIONS,
        // so the checks live in SurveyService and are shared with the guest
        // submit route. Same codes, same messages, same 422.
        // The event must still be visible to the respondent (an Invitation-Only
        // invitation withdrawn, for instance). Eligibility itself is
        // SurveyService::assertEligible inside submitResponse(), unchanged.
        $this->authorize('view', $survey->event);

        $this->surveys->assertAnswersAcceptable($survey, $data['answers']);

        $this->surveys->submitResponse($survey, $request->user()->user_id, null, $data['answers']);

        return $this->ok([
            'message'      => 'Response submitted. Thank you.',
            'submitted_at' => now()->toIso8601String(),
            'anonymous'    => $survey->isAnonymous(),
        ], [], 201);
    }

    /**
     * Aggregate results.
     * There is no parameter, header, or role that reveals identity for an
     * anonymous survey - the data model does not contain it.
     */
    public function results(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);
        return $this->ok($this->surveys->results($survey->load('questions.options')));
    }

    /**
     * #6 - individual responses, one page at a time.
     *
     * ANONYMITY IS PRESERVED. Answers are grouped by `answer_group`, a random
     * UUID stamped on one respondent's answers. For an anonymous survey the
     * answers carry submission_id = NULL, so there is no path back to a person
     * and none is created here: the response is labelled "Response 001" by its
     * position, never by who wrote it.
     *
     * For a non-anonymous survey the respondent's name IS shown, because those
     * answers were deliberately attributable.
     *
     * No filters, no aggregation, no summarisation - just the page.
     */
    public function responses(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);

        $perPage = min((int) $request->input('per_page', 10), 50);
        $page    = max((int) $request->input('page', 1), 1);

        // Ordering by the earliest answer id keeps numbering stable between
        // pages without revealing anything about the respondent.
        $groups = SurveyAnswer::where('survey_id', $survey->survey_id)
            ->selectRaw('answer_group, MIN(answer_id) as first_id, MAX(submission_id) as submission_id')
            ->groupBy('answer_group')
            ->orderBy('first_id')
            ->get();

        $total = $groups->count();
        $slice = $groups->slice(($page - 1) * $perPage, $perPage)->values();

        $questions = $survey->questions()->with('options')->get()->keyBy('question_id');

        $items = $slice->map(function ($g, $i) use ($survey, $questions, $page, $perPage) {
            $answers = SurveyAnswer::where('answer_group', $g->answer_group)
                ->orderBy('answer_id')->get();

            $respondent = null;
            if (! $survey->isAnonymous() && $g->submission_id) {
                $submission = SurveySubmission::with('user:user_id,first_name,last_name')
                    ->find($g->submission_id);
                $respondent = $submission?->user?->full_name;
            }

            return [
                // Sequence number within the whole result set: Response 001, 002 ...
                'number'      => str_pad((string) ((($page - 1) * $perPage) + $i + 1), 3, '0', STR_PAD_LEFT),
                'reference'   => substr($g->answer_group, 0, 8),
                'respondent'  => $respondent,          // null for anonymous surveys
                'submitted_at'=> $answers->first()?->created_at?->toIso8601String(),
                'answers'     => $answers->map(fn ($a) => [
                    'question_text' => $questions[$a->question_id]->question_text ?? 'Question',
                    'question_type' => $questions[$a->question_id]->question_type ?? null,
                    'answer'        => $a->answer_text
                        ?? ($a->rating_value !== null ? $a->rating_value.' / 5' : null)
                        ?? optional($questions[$a->question_id]?->options
                              ->firstWhere('option_id', $a->selected_option_id))->option_text,
                ]),
            ];
        });

        return $this->ok($items, [
            'current_page' => $page,
            'per_page'     => $perPage,
            'total'        => $total,
            'last_page'    => max(1, (int) ceil($total / $perPage)),
            'anonymous'    => $survey->isAnonymous(),
        ]);
    }

    /**
     * PARTICIPANT: ask the organizer to unlock a survey.
     * One pending request per participant per survey.
     */
    public function requestAccess(Request $request, Survey $survey)
    {
        /**
         * AN ACCESS REQUEST IS FOR PEOPLE THE EVENT IS FOR.
         *
         * It exists for a participant whose attendance went unrecorded, and an
         * approved request skips the attendance rule in isEligible(). Nothing
         * checked who was asking, so someone outside a targeted department -
         * or who could not even see the event - could file one, and an
         * approval would let them into an evaluation that is not theirs.
         * Eligibility is the same single policy every other participation
         * path asks. The organizer's decision on a legitimate request is
         * unchanged.
         */
        $this->authorize('view', $survey->event);
        if (! $request->user()->can('participate', $survey->event)) {
            return $this->fail('SURVEY_NOT_ELIGIBLE', 'This event is not open to you.', 403);
        }

        $data = $request->validate(['reason' => ['required','string','min:10','max:1000']]);
        $userId = $request->user()->user_id;

        if ($this->surveys->isEligible($survey, $userId)) {
            return $this->fail('ALREADY_ELIGIBLE', 'You can already answer this survey.', 409);
        }

        $existing = SurveyAccessRequest::where('survey_id', $survey->survey_id)
            ->where('user_id', $userId)->where('request_status', 'Pending')->first();
        if ($existing) {
            return $this->fail('REQUEST_ALREADY_PENDING',
                'You already have a request waiting for the organizer to review.', 409);
        }

        $req = SurveyAccessRequest::create([
            'survey_id'      => $survey->survey_id,
            'user_id'        => $userId,
            'reason'         => $data['reason'],
            'request_status' => 'Pending',
        ]);

        ActivityLogger::log('survey.access_requested', 'Survey',
            "Requested access to survey #{$survey->survey_id}", $userId,
            'Survey', $survey->survey_id);

        return $this->ok(['request_id' => $req->request_id, 'request_status' => 'Pending'], [], 201);
    }

    /** PARTICIPANT: the state of their own request, so the UI can show it. */
    public function myAccessRequest(Request $request, Survey $survey)
    {
        $req = SurveyAccessRequest::where('survey_id', $survey->survey_id)
            ->where('user_id', $request->user()->user_id)
            ->latest('request_id')->first();

        return $this->ok($req ? [
            'request_id'     => $req->request_id,
            'request_status' => $req->request_status,
            'reason'         => $req->reason,
            'resolved_at'    => $req->resolved_at?->toIso8601String(),
        ] : null);
    }

    /** ORGANIZER: the queue of requests for this survey. */
    public function accessRequests(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);

        return $this->ok(
            SurveyAccessRequest::where('survey_id', $survey->survey_id)
                ->with('user:user_id,first_name,last_name')
                ->orderByRaw("FIELD(request_status,'Pending','Approved','Rejected')")
                ->orderByDesc('request_id')
                ->get()
                ->map(fn ($r) => [
                    'request_id'     => $r->request_id,
                    'participant'    => $r->user?->full_name,
                    'reason'         => $r->reason,
                    'request_status' => $r->request_status,
                    'created_at'     => $r->created_at?->toIso8601String(),
                    'resolved_at'    => $r->resolved_at?->toIso8601String(),
                ])
        );
    }

    /** ORGANIZER: approve or reject. Approval unlocks that participant only. */
    public function resolveAccessRequest(Request $request, Survey $survey, SurveyAccessRequest $accessRequest)
    {
        $this->authorize('manageSurvey', $survey->event);

        if ($accessRequest->survey_id !== $survey->survey_id) {
            return $this->fail('NOT_FOUND', 'That request does not belong to this survey.', 404);
        }
        if ($accessRequest->request_status !== 'Pending') {
            return $this->fail('ALREADY_RESOLVED', 'This request has already been decided.', 409);
        }

        $data = $request->validate(['action' => ['required','in:approve,reject']]);
        $status = $data['action'] === 'approve' ? 'Approved' : 'Rejected';

        $accessRequest->update([
            'request_status' => $status,
            'resolved_by'    => $request->user()->user_id,
            'resolved_at'    => now(),
        ]);

        ActivityLogger::log('survey.access_'.strtolower($status), 'Survey',
            "Survey access {$status} for user #{$accessRequest->user_id} on survey #{$survey->survey_id}",
            $request->user()->user_id, 'Survey', $survey->survey_id);

        return $this->ok(['request_id' => $accessRequest->request_id, 'request_status' => $status]);
    }

    /** Drives the mobile Past Events badges: ANSWER SURVEY / SURVEY DONE / MISSED SURVEY. */
    public function mySurveys(Request $request)
    {
        $user   = $request->user();
        $userId = $user->user_id;

        /**
         * ONLY THE VIEWER'S OWN SURVEYS.
         *
         * This used to return every Open or Closed survey in the system to
         * every account, marked ANSWER_SURVEY, so anyone could list the
         * evaluations - and event titles - of Internal and Invitation-Only
         * events that were never theirs. It now lists a survey when the
         * viewer already answered it, or when they can see its event AND are
         * eligible to take part in it. The states are unchanged.
         */
        $surveys = Survey::with('event')
            ->whereIn('survey_status',['Open','Closed'])
            ->get()
            ->filter(function ($s) use ($user, $userId) {
                if (! $s->event) return false;
                if ($this->surveys->hasSubmitted($s, $userId)) return true;
                return $user->can('view', $s->event)
                    && ($user->can('participate', $s->event) || $this->surveys->isEligible($s, $userId));
            })
            ->map(function ($s) use ($userId) {
                $submitted = $this->surveys->hasSubmitted($s, $userId);
                return [
                    'survey_id'   => $s->survey_id,
                    'title'       => $s->title,
                    'event_id'    => $s->event_id,
                    'event_title' => $s->event?->title,
                    'anonymous'   => $s->isAnonymous(),
                    'state'       => $submitted ? 'SURVEY_DONE'
                                   : ($s->isAcceptingResponses() ? 'ANSWER_SURVEY' : 'MISSED_SURVEY'),
                    'closing_datetime' => $s->closing_datetime?->toIso8601String(),
                ];
            });

        return $this->ok($surveys->values());
    }
}
