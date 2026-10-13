<?php
namespace App\Services;

use App\Models\{Survey, SurveyQuestion, SurveyQuestionOption, SurveyTemplate, SurveyTemplateQuestion, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Survey templates.
 *
 * TWO OWNERSHIP KINDS, one table:
 *
 *   SYSTEM    is_system = true.  Institution-wide. Only an administrator may
 *             change one. An organizer may copy it, never edit it in place.
 *   ORGANIZER is_system = false. Owned by created_by. Private to that owner.
 *
 * Names are unique PER OWNER (uq_template_owner_name), so two organizers may
 * each keep an "Event Evaluation" and neither collides with the other or with
 * the system one.
 *
 * COPY SEMANTICS ARE THE POINT OF THIS CLASS. A template is a stencil, never a
 * live link: applying one writes independent rows into the event survey, and
 * saving a survey back writes independent rows into a new template. Editing
 * either side afterwards cannot reach across. Anything less would let one
 * organizer's edit rewrite the institution's template.
 */
class SurveyTemplateService
{
    /**
     * Copy a template's questions into an event survey.
     *
     * Replaces whatever the survey currently holds, so applying a template to a
     * half-built survey is predictable rather than additive. Refused once
     * responses exist, for the same reason question editing is refused: the
     * answers already reference the questions.
     */
    public function applyToSurvey(SurveyTemplate $template, Survey $survey): Survey
    {
        if ($survey->submissions()->exists()) {
            $this->fail(409, 'SURVEY_HAS_RESPONSES',
                'This survey already has responses, so its questions can no longer be replaced.');
        }

        DB::transaction(function () use ($template, $survey) {
            // Options cascade with their questions.
            $survey->questions()->delete();

            foreach ($template->questions as $tq) {
                $question = SurveyQuestion::create([
                    'survey_id'      => $survey->survey_id,
                    'question_text'  => $tq->question_text,
                    'question_type'  => $tq->question_type,
                    'category'       => $tq->category,
                    'category_order' => $tq->category_order,
                    'rating_scale'   => $tq->question_type === 'Rating'
                                        ? ($tq->rating_scale ?? config('eunify.default_rating_scale'))
                                        : null,
                    'is_required'    => $tq->is_required,
                    'display_order'  => $tq->display_order,
                ]);

                // Template options live as JSON; a real question needs rows,
                // because answers reference an option_id.
                foreach ((array) ($tq->options_json ?? []) as $i => $text) {
                    SurveyQuestionOption::create([
                        'question_id'   => $question->question_id,
                        'option_text'   => $text,
                        'display_order' => $i + 1,
                    ]);
                }
            }
        });

        return $survey->fresh(['questions.options']);
    }

    /**
     * Save an existing survey as a NEW template owned by the actor.
     *
     * Always creates; never updates an existing template. Overwriting on a name
     * match would let "save as template" silently destroy a template the
     * organizer still relies on.
     */
    public function saveSurveyAsTemplate(Survey $survey, User $actor, string $name, ?string $description = null): SurveyTemplate
    {
        $this->assertNameFree($actor->user_id, $name);

        return DB::transaction(function () use ($survey, $actor, $name, $description) {
            $template = SurveyTemplate::create([
                'template_name' => $name,
                'description'   => $description ?? $survey->description,
                'created_by'    => $actor->user_id,
                // Saving from a survey always produces an ORGANIZER template.
                // A system template is created deliberately by an administrator.
                'is_system'     => false,
            ]);

            // reorder() first - Survey::questions() bakes in orderBy('display_order'),
            // which would otherwise win and save the template's questions in
            // creation order instead of category order.
            foreach ($survey->questions()->reorder()
                        ->orderBy('category_order')->orderBy('display_order')->get() as $q) {
                SurveyTemplateQuestion::create([
                    'template_id'    => $template->template_id,
                    'question_text'  => $q->question_text,
                    'question_type'  => $q->question_type,
                    'options_json'   => $q->options->pluck('option_text')->values()->all() ?: null,
                    'category'       => $q->category,
                    'category_order' => $q->category_order,
                    'rating_scale'   => $q->rating_scale,
                    'is_required'    => $q->is_required,
                    'display_order'  => $q->display_order,
                ]);
            }

            return $template->fresh('questions');
        });
    }

    /**
     * Duplicate any template the actor may read into a template they own.
     *
     * This is how an organizer "customises" a system template: they get their
     * own copy to edit, and the original is untouched.
     */
    public function duplicateForUser(SurveyTemplate $source, User $actor, string $name): SurveyTemplate
    {
        $this->assertNameFree($actor->user_id, $name);

        return DB::transaction(function () use ($source, $actor, $name) {
            $copy = SurveyTemplate::create([
                'template_name' => $name,
                'description'   => $source->description,
                'created_by'    => $actor->user_id,
                'is_system'     => false,
            ]);

            foreach ($source->questions as $tq) {
                SurveyTemplateQuestion::create([
                    'template_id'    => $copy->template_id,
                    'question_text'  => $tq->question_text,
                    'question_type'  => $tq->question_type,
                    'options_json'   => $tq->options_json,
                    'category'       => $tq->category,
                    'category_order' => $tq->category_order,
                    'rating_scale'   => $tq->rating_scale,
                    'is_required'    => $tq->is_required,
                    'display_order'  => $tq->display_order,
                ]);
            }

            return $copy->fresh('questions');
        });
    }

    /** A clearer error than a raw unique-constraint violation. */
    protected function assertNameFree(int $ownerId, string $name, ?int $ignoreId = null): void
    {
        $exists = SurveyTemplate::where('created_by', $ownerId)
            ->where('template_name', $name)
            ->when($ignoreId, fn ($q) => $q->where('template_id', '!=', $ignoreId))
            ->exists();

        if ($exists) {
            $this->fail(422, 'TEMPLATE_NAME_TAKEN',
                'You already have a template with that name. Names must be unique within your own templates.');
        }
    }

    public function assertNameFreeForOwner(int $ownerId, string $name, ?int $ignoreId = null): void
    {
        $this->assertNameFree($ownerId, $name, $ignoreId);
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
