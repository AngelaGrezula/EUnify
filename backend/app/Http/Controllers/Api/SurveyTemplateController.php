<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Survey, SurveyTemplate, SurveyTemplateQuestion};
use App\Services\SurveyTemplateService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Survey template management.
 *
 * AUTHORIZATION RULE, applied on every mutating action:
 *
 *   SYSTEM template    -> administrator only.
 *   ORGANIZER template -> its owner, or an administrator.
 *
 * An organizer who wants to change a system template does not edit it; they
 * duplicate it and edit their copy. That is enforced here rather than in the
 * UI, so hiding a button is never the only thing standing between an organizer
 * and the institution's template.
 */
class SurveyTemplateController extends Controller
{
    public function __construct(private SurveyTemplateService $templates) {}

    /** One template with its questions, if the caller may read it. */
    public function show(Request $request, SurveyTemplate $template)
    {
        $this->assertReadable($request, $template);
        return $this->ok($template->load('questions'));
    }

    /**
     * Create a template from scratch.
     * is_system is NOT accepted from the request - an administrator creating a
     * template gets a system one, an organizer gets a personal one. Letting the
     * client choose would be a privilege-escalation hole.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'template_name' => ['required','string','max:200'],
            'description'   => ['nullable','string'],
        ]);

        $this->templates->assertNameFreeForOwner($user->user_id, $data['template_name']);

        $template = SurveyTemplate::create([
            'template_name' => $data['template_name'],
            'description'   => $data['description'] ?? null,
            'created_by'    => $user->user_id,
            'is_system'     => $user->isAdministrator(),
        ]);

        return $this->ok($template->load('questions'), [], 201);
    }

    public function update(Request $request, SurveyTemplate $template)
    {
        $this->assertMutable($request, $template);

        $data = $request->validate([
            'template_name'   => ['sometimes','string','max:200'],
            'description'     => ['nullable','string'],
            'template_status' => ['sometimes', Rule::in(['Active','Archived'])],
        ]);

        if (isset($data['template_name'])) {
            $this->templates->assertNameFreeForOwner(
                $template->created_by, $data['template_name'], $template->template_id);
        }

        $template->update($data);
        return $this->ok($template->fresh('questions'));
    }

    public function destroy(Request $request, SurveyTemplate $template)
    {
        $this->assertMutable($request, $template);
        $template->delete();          // questions cascade
        return response()->noContent();
    }

    // ---- questions -------------------------------------------------------

    public function addQuestion(Request $request, SurveyTemplate $template)
    {
        $this->assertMutable($request, $template);

        $data = $request->validate([
            'question_text' => ['required','string'],
            'question_type' => ['required','in:Rating,ShortText,MultipleChoice'],
            'category'      => ['nullable', Rule::in(config('eunify.survey_categories'))],
            'rating_scale'  => ['nullable','integer', Rule::in(config('eunify.rating_scales'))],
            'is_required'   => ['boolean'],
            'options'       => ['required_if:question_type,MultipleChoice','array','min:2'],
            'options.*'     => ['string','max:255'],
        ]);

        $question = SurveyTemplateQuestion::create([
            'template_id'    => $template->template_id,
            'question_text'  => $data['question_text'],
            'question_type'  => $data['question_type'],
            'options_json'   => $data['options'] ?? null,
            'category'       => $data['category'] ?? null,
            'category_order' => $this->categoryOrder($data['category'] ?? null),
            'rating_scale'   => $data['question_type'] === 'Rating'
                                ? ($data['rating_scale'] ?? config('eunify.default_rating_scale'))
                                : null,
            'is_required'    => $data['is_required'] ?? true,
            'display_order'  => ($template->questions()->max('display_order') ?? 0) + 1,
        ]);

        return $this->ok($question, [], 201);
    }

    /** Edit an existing template question in place. */
    public function updateQuestion(Request $request, SurveyTemplate $template, SurveyTemplateQuestion $question)
    {
        $this->assertMutable($request, $template);

        if ((int) $question->template_id !== (int) $template->template_id) {
            return $this->fail('NOT_FOUND','That question does not belong to this template.',404);
        }

        $data = $request->validate([
            'question_text' => ['sometimes','string'],
            'question_type' => ['sometimes','in:Rating,ShortText,MultipleChoice'],
            'category'      => ['nullable', Rule::in(config('eunify.survey_categories'))],
            'rating_scale'  => ['nullable','integer', Rule::in(config('eunify.rating_scales'))],
            'is_required'   => ['sometimes','boolean'],
            'display_order' => ['sometimes','integer','min:0'],
            'options'       => ['sometimes','array','min:2'],
            'options.*'     => ['string','max:255'],
        ]);

        if (array_key_exists('category', $data)) {
            $data['category_order'] = $this->categoryOrder($data['category']);
        }

        // Keep type and scale consistent: a question moved away from Rating
        // must not keep a dangling scale.
        $type = $data['question_type'] ?? $question->question_type;
        if ($type !== 'Rating') {
            $data['rating_scale'] = null;
        } elseif (array_key_exists('rating_scale', $data) && $data['rating_scale'] === null) {
            $data['rating_scale'] = config('eunify.default_rating_scale');
        }

        if (array_key_exists('options', $data)) {
            $data['options_json'] = $type === 'MultipleChoice' ? array_values($data['options']) : null;
        }
        unset($data['options']);

        $question->update($data);

        return $this->ok($question->fresh());
    }

    public function deleteQuestion(Request $request, SurveyTemplate $template, SurveyTemplateQuestion $question)
    {
        $this->assertMutable($request, $template);

        if ((int) $question->template_id !== (int) $template->template_id) {
            return $this->fail('NOT_FOUND','That question does not belong to this template.',404);
        }

        $question->delete();
        return response()->noContent();
    }

    // ---- copy operations -------------------------------------------------

    /** Duplicate any readable template into one the caller owns. */
    public function duplicate(Request $request, SurveyTemplate $template)
    {
        $this->assertReadable($request, $template);

        $data = $request->validate(['template_name' => ['required','string','max:200']]);

        return $this->ok(
            $this->templates->duplicateForUser($template, $request->user(), $data['template_name']),
            [], 201);
    }

    /** Copy a template's questions into an event survey. */
    public function applyToSurvey(Request $request, SurveyTemplate $template, Survey $survey)
    {
        $this->assertReadable($request, $template);
        $this->authorize('manageSurvey', $survey->event);

        return $this->ok($this->templates->applyToSurvey($template, $survey));
    }

    /** Save an event survey as a new template owned by the caller. */
    public function saveSurveyAsTemplate(Request $request, Survey $survey)
    {
        $this->authorize('manageSurvey', $survey->event);

        $data = $request->validate([
            'template_name' => ['required','string','max:200'],
            'description'   => ['nullable','string'],
        ]);

        return $this->ok(
            $this->templates->saveSurveyAsTemplate(
                $survey->load('questions.options'), $request->user(),
                $data['template_name'], $data['description'] ?? null),
            [], 201);
    }

    // ---- authorization helpers ------------------------------------------

    /** Readable: any system template, or one you own. Administrators see all. */
    protected function assertReadable(Request $request, SurveyTemplate $template): void
    {
        $user = $request->user();
        if ($user->isAdministrator()) return;
        if ($template->isSystem()) return;
        if ((int) $template->created_by === (int) $user->user_id) return;

        $this->deny('That template is not available to you.');
    }

    /** Mutable: administrators for system templates, owners for their own. */
    protected function assertMutable(Request $request, SurveyTemplate $template): void
    {
        $user = $request->user();

        if ($template->isSystem()) {
            if (! $user->isAdministrator()) {
                $this->deny('System templates are managed by an administrator. '
                          . 'Duplicate it to make your own editable copy.');
            }
            return;
        }

        if ($user->isAdministrator()) return;
        if ((int) $template->created_by === (int) $user->user_id) return;

        $this->deny('You may only change your own templates.');
    }

    protected function deny(string $message): void
    {
        abort(response()->json([
            'success' => false,
            'error'   => ['code' => 'FORBIDDEN', 'message' => $message],
        ], 403));
    }

    protected function categoryOrder(?string $category): int
    {
        if ($category === null) return 0;
        $i = array_search($category, config('eunify.survey_categories'), true);
        return $i === false ? 0 : $i + 1;
    }
}
