<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\{Event, EventCollaborator, EventProgramItem, EventInvitation, Venue, EventCategory, CollaboratorType, Classification, Department};
use App\Services\{EventService, ConflictDetectionService, ActivityLogger, NotificationService, CertificateService};
use Illuminate\Http\Request;
use Carbon\Carbon;

class EventController extends Controller
{
    public function __construct(
        private EventService $events,
        private ConflictDetectionService $conflicts,
        private NotificationService $notifications,
        // The SAME service the certificate endpoint and the guest routes use.
        // Eligibility is never decided anywhere else.
        private CertificateService $certificates,
    ) {}

    /**
     * Attach each event's certificate state for THIS viewer.
     *
     * WHY THE LISTING NEEDS IT. A participant's event card could show
     * "SURVEY DONE" while saying nothing at all about the certificate, even
     * where every configured requirement was already satisfied - not because
     * the rules disagreed, but because the listing payload carried no
     * certificate state for the card to render. The guest listing has always
     * carried it; the university one did not.
     *
     * CertificateService REMAINS AUTHORITATIVE. This copies its answer onto the
     * model for the resource to expose. Nothing here decides eligibility, and
     * in particular completing the survey does not imply it: `eligible` is true
     * only when every ENABLED requirement is satisfied, which is the service's
     * own rule and depends on which of registration / attendance / survey the
     * organizer switched on.
     *
     * An event with certificates switched off is short-circuited rather than
     * evaluated, because configFor() creates a config row on read and a listing
     * must not write.
     */
    protected function attachCertificateState($events, ?int $userId): void
    {
        foreach ($events as $event) {
            $event->setAttribute('certificate_state', $event->enable_certificates
                ? $this->certificates->evaluate($event, $userId)
                : ['enabled' => false, 'eligible' => false,
                   'requirements' => [], 'satisfied' => [], 'missing' => []]);
        }
    }

    /**
     * Attach whether THIS viewer's attendance was recorded for each event.
     *
     * WHY THE LISTING NEEDS IT. The participant's past-events card labelled
     * every past event "ATTENDED" — a hard-coded label on the tab, not a fact
     * about the person. Someone who registered and never turned up was told
     * they had attended. The card had nothing else to go on, because the
     * listing payload carried no attendance state at all.
     *
     * THE RULE IS NOT REINVENTED HERE. Present and Late qualify and Absent does
     * not, which is CertificateService::ELIGIBLE_STATUSES — the same constant
     * that decides certificate eligibility, so the card and the certificate can
     * never disagree about whether someone took part.
     *
     * `attended` is null, not false, where there is nothing to report: an event
     * that takes no attendance, or one still to come. A client must be able to
     * tell "did not attend" from "attendance does not apply", and false cannot
     * say both.
     */
    protected function attachAttendanceState($events, ?int $userId): void
    {
        $eventIds = collect($events)->pluck('event_id')->all();
        if ($eventIds === []) return;

        // One query for the page rather than one per event.
        $qualifying = \App\Models\AttendanceRecord::query()
            ->whereIn('attendance_status', \App\Services\CertificateService::ELIGIBLE_STATUSES)
            ->where('user_id', $userId)
            ->whereHas('session', fn ($q) => $q->whereIn('event_id', $eventIds))
            ->with('session:session_id,event_id')
            ->get()
            ->pluck('session.event_id')
            ->unique()
            ->flip();

        foreach ($events as $event) {
            $event->setAttribute('my_attended', $event->enable_attendance
                ? $qualifying->has($event->event_id)
                : null);
        }
    }

    /**
     * Role-filtered listing. This is the authorization core of the module.
     *   Administrator -> everything
     *   Organizer     -> own events + events they collaborate on (Accepted)
     *   Participant   -> visible published events only, never drafts
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $tab  = $request->input('tab', 'upcoming');

        $query = Event::with('category','venue','organizer')->withCount([
            'registrations as registrations_count' => fn ($q) => $q->where('registration_status','Registered'),
            'registrations as my_registration_count' => fn ($q) => $q
                ->where('registration_status','Registered')
                ->where('user_id', $user->user_id),
        ]);

        // ROLE-BASED VISIBILITY.
        //
        // Roles are ADDITIVE, never exclusive. A user who explicitly holds both
        // Organizer and Participant must see BOTH their own events and the
        // events they are eligible for as a participant. The previous
        // if/elseif chain stopped at the first matching role, so an
        // Organizer+Participant never saw participant-eligible events at all.
        //
        // Nothing here grants a role implicitly: each scope is added only when
        // the user actually holds that role.
        // CLIENT SCOPE (Notes 5).
        //
        // A user may explicitly hold Organizer AND Participant. Which experience
        // they get depends on WHERE they are, not on collapsing their roles:
        //
        //   scope=participant (mobile) -> only the participant scope
        //   scope=staff       (web)    -> only the events they run
        //   scope absent               -> both, as before
        //
        // So a Faculty Organizer+Participant sees a Faculty-targeted event in
        // the mobile Participant list without it polluting their Web Organizer
        // listing. Roles are unchanged; only this request's view is narrowed.
        $scope = $request->input('scope');
        $wantsOrganizer   = $scope !== 'participant';
        $wantsParticipant = $scope !== 'staff';

        if (! $user->isAdministrator() || $scope === 'participant') {
            // The scope flags MUST be captured. Without them PHP treats both as
            // null inside the closure, so neither role branch runs, $matched
            // stays false and the query falls through to `1 = 0` - returning no
            // events at all for any non-administrator.
            //
            // $tab is captured for the same reason: the collaboration clause
            // consults it for the COLLABORATIONS exception below.
            $query->where(function ($outer) use (
                $user,
                $wantsOrganizer,
                $wantsParticipant,
                $tab
            ) {
                // ---- Collaboration scope: part of the STAFF view only ----
                //
                // Being invited is an explicit, per-event grant from the owner.
                // It is not tied to holding the Organizer role, so it is still
                // evaluated on its own rather than nested under the organizer
                // branch - without it, an invited person whose roles or
                // classification did not otherwise match never saw their own
                // invitation.
                //
                // But it is EVENT-MANAGEMENT access, not participant
                // eligibility, so it belongs to the staff side of the listing.
                // This clause used to run unconditionally, including for
                // scope=participant, which is what made an accepted
                // collaborator's event appear in their mobile participant list
                // even when the event did not target them at all. Collaboration
                // and participation are separate concepts and the query now
                // keeps them separate.
                //
                // The one exception is an explicit request for the
                // COLLABORATIONS tab, which is a direct question about
                // collaborations and is answered as such whatever the scope.
                // That keeps the accept/decline path reachable for an invited
                // user who holds no Organizer role, without putting the event
                // into any participant-facing list - the participant tabs are
                // upcoming / ongoing / past and never ask for this one.
                $matched = false;

                if ($wantsOrganizer || $tab === 'collaborations') {
                    $outer->whereHas('collaborators', fn ($c) => $c
                        ->where('user_id', $user->user_id)
                        ->whereIn('invitation_status', ['Pending', 'Accepted']));
                    $matched = true;
                }

                // ---- Organizer scope: events they own ----
                if ($user->hasRole('Organizer') && $wantsOrganizer) {
                    $outer->orWhere(fn ($q) => $q
                        ->where('organizer_id', $user->user_id)
                        );
                    $matched = true;
                }

                // ---- Participant scope: events they are eligible to attend ----
                if ($user->hasRole('Participant') && $wantsParticipant) {
                    $participantScope = function ($q) use ($user) {
                        $q->whereIn('event_status', ['Published','Ongoing','On-Hold','Completed'])
                          ->where(function ($v) use ($user) {
                              $v->where('visibility_type', 'Public')

                                // Internal: the event must actually target this
                                // user. An untargeted event is institution-wide;
                                // a targeted one matches only on department or
                                // classification. The old query treated "no
                                // departments" as a match even when the event
                                // targeted a classification the user lacks,
                                // which let a Student see a Faculty-only event.
                                // TARGETING IS AND, NOT OR.
                                //
                                // If the organizer targets Faculty AND CCMS, the
                                // event is for Faculty who are in CCMS - not for
                                // every Faculty member plus everyone in CCMS.
                                // So each targeting dimension that is USED must
                                // match; a dimension left empty is not a filter.
                                //
                                //   Faculty + CCMS  -> Faculty in CCMS only
                                //   Faculty only    -> any Faculty
                                //   CCMS only       -> anyone in CCMS
                                //   neither         -> whole institution
                                ->orWhere(fn ($w) => $w
                                    ->where('visibility_type', 'Internal')
                                    // Shared with EventPolicy and the calendar;
                                    // the account type counts as a classification.
                                    ->targetingMatches($user))

                                // Invited. An Invitation-Only event also needs
                                // the selected targeting (EventPolicy::
                                // isInvitedAndTargeted); other visibilities keep
                                // their existing invitation clause unchanged.
                                ->orWhere(fn ($i) => $i
                                    ->whereHas('invitations', fn ($x) => $x->where('user_id', $user->user_id))
                                    ->where(fn ($t) => $t
                                        ->where('visibility_type', '!=', 'Invitation-Only')
                                        ->orWhere(fn ($m) => $m->targetingMatches($user))));
                          });
                    };

                    // First clause in the group must be where(), not orWhere(),
                    // or it would OR against an empty group and match every row.
                    $matched ? $outer->orWhere($participantScope)
                             : $outer->where($participantScope);
                    $matched = true;
                }

                // Dead end. The collaboration clause is no longer unconditional,
                // so scope=participant for someone who does not hold Participant
                // would otherwise leave this group empty - and an empty group
                // matches EVERYTHING. Close it explicitly.
                if (! $matched) {
                    $outer->whereRaw('1 = 0');
                }
            });
        }

        $now = now();
        match ($tab) {
            // ON-GOING = actually happening now. An event is "live" either
            // because it was explicitly moved to Ongoing, or because it is
            // Published and the clock is inside its start/end window. The old
            // filter only matched event_status='Ongoing', so a Published event
            // in progress never appeared here - nothing sets that status
            // automatically until the scheduler marks it Completed.
            'ongoing'       => $query->where(fn ($q) => $q
                                     ->where('event_status','Ongoing')
                                     ->orWhere(fn ($w) => $w->where('event_status','Published')
                                         ->where('start_datetime','<=',$now)
                                         ->where('end_datetime','>=',$now))),

            // UPCOMING = published and not started yet.
            'upcoming'      => $query->where('event_status','Published')
                                     ->where('start_datetime','>',$now),

            // PAST = finished or closed out. Grouped so the OR cannot escape
            // the role-visibility constraints applied above.
            'past'          => $query->where(fn ($q) => $q
                                     ->whereIn('event_status',['Completed','Cancelled','Archived'])
                                     ->orWhere(fn ($w) => $w->whereNotIn('event_status',['Draft','On-Hold'])
                                         ->where('end_datetime','<',$now))),
            // Drafts are unpublished work-in-progress and belong with On-Hold in
            // the organizer's "not currently live" view. This matches the approved
            // screen, where a DRAFT-badged card sits in the ON-HOLD tab.
            'on-hold'       => $query->whereIn('event_status',['Draft','On-Hold']),
            'draft'         => $query->where('event_status','Draft'),
            // COLLABORATIONS covers both sides of the relationship:
            //   - events I was invited to (Pending shows Accept/Decline here)
            //   - my OWN events that have collaborators, so the main organizer
            //     can tell a solo event from a shared one.
            // ACTIVE collaborations only. A Declined or Revoked invitation is
            // finished business: it leaves this list and grants nothing. The row
            // itself is kept for history and the audit log - it is filtered out,
            // not deleted.
            'collaborations'=> $query->where(fn ($q) => $q
                                     ->whereHas('collaborators', fn ($c) => $c
                                         ->where('user_id',$user->user_id)
                                         ->whereIn('invitation_status',['Pending','Accepted']))
                                     ->orWhere(fn ($o) => $o->where('organizer_id',$user->user_id)
                                         ->whereHas('collaborators', fn ($c) => $c
                                             ->whereIn('invitation_status',['Pending','Accepted'])))),
            default         => null,
        };

        // SEARCH AND FILTERS NARROW THE LIST ABOVE; THEY NEVER WIDEN IT.
        //
        // Every clause below is ANDed onto a query that already carries the
        // role/visibility rules and the tab, so a search or a filter can only
        // remove events from what this viewer may already list.
        $filters = $request->validate([
            'search'          => ['nullable', 'string', 'max:100'],
            'event_status'    => ['nullable', 'in:Draft,Published,Ongoing,On-Hold,Completed,Cancelled,Archived'],
            'event_mode'      => ['nullable', 'in:On-Ground,Online,Hybrid'],
            'visibility_type' => ['nullable', 'in:Public,Internal,Invitation-Only'],
            'category_id'     => ['nullable', 'integer'],
            'department_id'   => ['nullable', 'integer'],
            'date_from'       => ['nullable', 'date'],
            'date_to'         => ['nullable', 'date'],
            'relationship'    => ['nullable', 'in:owned,collaborating,registered'],
            'per_page'        => ['nullable', 'integer', 'min:1', 'max:100'],
            'page'            => ['nullable', 'integer', 'min:1'],
        ]);

        if (filled($filters['search'] ?? null)) {
            self::applySearch($query, trim($filters['search']));
        }
        foreach (['event_status', 'event_mode', 'visibility_type', 'category_id'] as $col) {
            if (filled($filters[$col] ?? null)) $query->where($col, $filters[$col]);
        }
        if (filled($filters['department_id'] ?? null)) {
            $query->whereHas('departments', fn ($d) => $d->where('departments.department_id', $filters['department_id']));
        }
        // Date range: events that OVERLAP the range, so a multi-day event
        // running through it is included.
        if (filled($filters['date_from'] ?? null)) {
            $query->where('end_datetime', '>=', \Illuminate\Support\Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where('start_datetime', '<=', \Illuminate\Support\Carbon::parse($filters['date_to'])->endOfDay());
        }
        match ($filters['relationship'] ?? null) {
            'owned'         => $query->where('organizer_id', $user->user_id),
            'collaborating' => $query->whereHas('collaborators', fn ($c) => $c
                                   ->where('user_id', $user->user_id)
                                   ->whereIn('invitation_status', ['Pending', 'Accepted'])),
            'registered'    => $query->whereHas('registrations', fn ($r) => $r
                                   ->where('user_id', $user->user_id)
                                   ->where('registration_status', 'Registered')),
            default         => null,
        };

        $page = $query->orderBy('start_datetime')->orderBy('event_id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        // Only the PARTICIPANT view asks "do I have a certificate for this?".
        // A staff listing is about running events, not collecting certificates,
        // so it does not pay for the evaluation.
        if ($scope !== 'staff') {
            $this->attachCertificateState($page->items(), $user->user_id);
            $this->attachAttendanceState($page->items(), $user->user_id);
        }

        return $this->ok(EventResource::collection($page->items()), [
            'current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total(),
            // Additive: lets a client show "21-40 of 57".
            'per_page'=>$page->perPage(),'from'=>$page->firstItem(),'to'=>$page->lastItem(),
        ]);
    }

    /**
     * TITLE, SPEAKER OR DATE.
     *
     * Title and speakers match a partial, case-insensitive substring (the
     * columns use a case-insensitive collation). LIKE wildcards typed by the
     * user are escaped, so "50%" searches for "50%" rather than matching
     * everything.
     *
     * DATES: when the text reads as a date the search also matches events
     * RUNNING ON that day (multi-day events included). Accepted forms are
     * the ones the interface shows and people type: 2026-10-12, 10/12/2026,
     * 12-10-2026 is NOT guessed (ambiguous), "October 12, 2026", "Oct 12 2026",
     * "Oct 12" (this year), and a month on its own, "October 2026" / "2026-10",
     * which matches events overlapping that month.
     */
    public static function applySearch($query, string $term): void
    {
        $like = '%'.addcslashes($term, '\\%_').'%';
        [$from, $to] = self::searchDateRange($term) ?? [null, null];

        $query->where(function ($q) use ($like, $from, $to) {
            $q->where('title', 'like', $like)
              ->orWhere('speakers', 'like', $like);
            if ($from) {
                $q->orWhere(fn ($d) => $d->where('start_datetime', '<=', $to)
                                         ->where('end_datetime', '>=', $from));
            }
        });
    }

    /** @return array{0: \Illuminate\Support\Carbon, 1: \Illuminate\Support\Carbon}|null */
    public static function searchDateRange(string $term): ?array
    {
        $t = trim(preg_replace('/\s+/', ' ', str_replace(',', ' ', $term)));
        if ($t === '' || ! preg_match('/\d/', $t)) return null;

        $day = [
            'Y-m-d', 'Y/m/d', 'm/d/Y', 'n/j/Y', 'F j Y', 'M j Y', 'j F Y', 'j M Y', 'F j', 'M j',
        ];
        foreach ($day as $fmt) {
            $d = \DateTime::createFromFormat('!'.$fmt, $t);
            $errors = \DateTime::getLastErrors();
            if ($d && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $c = \Illuminate\Support\Carbon::instance($d);
                if (! str_contains($fmt, 'Y')) $c->setYear(now()->year);   // "Oct 12" = this year
                return [$c->copy()->startOfDay(), $c->copy()->endOfDay()];
            }
        }
        foreach (['Y-m', 'F Y', 'M Y'] as $fmt) {
            $d = \DateTime::createFromFormat('!'.$fmt, $t);
            $errors = \DateTime::getLastErrors();
            if ($d && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $c = \Illuminate\Support\Carbon::instance($d);
                return [$c->copy()->startOfMonth(), $c->copy()->endOfMonth()];
            }
        }
        return null;
    }

    public function store(Request $request)
    {
        $data = $this->validateEvent($request);

        $event = $this->events->create($data, $request->user());

        // Conflicts are a WARNING on save (a draft holds no venue) and a hard
        // block on publish. See publish().
        $conflict = $this->conflicts->check($event->venue_id, $event->start_datetime, $event->end_datetime, $event->event_id);

        return $this->ok(new EventResource($event->load('category','venue','departments','targetClassifications','attachments','collaborators')),
            ['conflicts' => $conflict], 201);
    }

    public function show(Request $request, Event $event)
    {
        $this->authorize('view', $event);

        // B3 - the details response previously carried no registration count and
        // no indication of whether the VIEWER is registered, so the mobile screen
        // could not update after a successful registration.
        $event->loadCount([
            'registrations as registrations_count' => fn ($q) => $q->where('registration_status','Registered'),
            'registrations as my_registration_count' => fn ($q) => $q
                ->where('registration_status','Registered')
                ->where('user_id', $request->user()->user_id),
        ]);

        return $this->ok(new EventResource($event->load(
            'category','venue','organizer','departments','targetClassifications','programItems','attachments'
        )));
    }

    public function update(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        if (! $event->isEditable()) {
            return $this->fail('EVENT_IS_LIVE',
                'This event is live and is read-only. Put it on hold first if you need to edit it.', 409);
        }

        $data = $this->validateEvent($request, partial: true);

        // NEW DATES MUST STILL COVER THE EVENT'S ATTENDANCE SESSIONS. Sessions
        // are created inside the event window; shrinking the event afterwards
        // left sessions on days the event no longer claims, so the Details tab,
        // the attendance sessions and the report disagreed about the schedule.
        if (isset($data['start_datetime']) || isset($data['end_datetime'])) {
            $newStart = isset($data['start_datetime']) ? \Illuminate\Support\Carbon::parse($data['start_datetime']) : $event->start_datetime;
            $newEnd   = isset($data['end_datetime'])   ? \Illuminate\Support\Carbon::parse($data['end_datetime'])   : $event->end_datetime;
            $outside = $event->attendanceSessions()
                ->where(fn ($q) => $q->where('session_start', '<', $newStart)->orWhere('session_end', '>', $newEnd))
                ->pluck('session_name');
            if ($outside->isNotEmpty()) {
                return $this->fail('SESSIONS_OUTSIDE_EVENT',
                    'These attendance sessions would fall outside the new event dates: '.$outside->implode(', ')
                    .'. Move or remove them first.', 422, ['sessions' => $outside->values()]);
            }
        }

        $before = $event->only(array_keys($data));
        $event->update(collect($data)->except(['department_ids','target_classification_ids'])->all());

        if (isset($data['department_ids']))             $event->departments()->sync($data['department_ids']);
        if (isset($data['target_classification_ids']))  $event->targetClassifications()->sync($data['target_classification_ids']);

        ActivityLogger::log('event.updated','Events',"Updated event: {$event->title}",
            $request->user()->user_id,'Event',$event->event_id,['before'=>$before,'after'=>$data]);

        $conflict = $this->conflicts->check($event->venue_id, $event->start_datetime, $event->end_datetime, $event->event_id);

        return $this->ok(new EventResource($event->fresh(['category','venue','departments','targetClassifications','attachments','collaborators'])),
            ['conflicts' => $conflict]);
    }

    /** The hard gate. A real conflict returns 409 and publication does not happen. */
    public function publish(Request $request, Event $event)
    {
        $this->authorize('publish', $event);
        return $this->ok(new EventResource($this->events->publish($event)));
    }

    public function changeStatus(Request $request, Event $event)
    {
        $this->authorize('publish', $event);
        $data = $request->validate([
            'event_status' => ['required','in:Draft,Published,Ongoing,On-Hold,Completed,Cancelled,Archived'],
        ]);
        return $this->ok(new EventResource($this->events->changeStatus($event, $data['event_status'])));
    }

    public function destroy(Request $request, Event $event)
    {
        $this->authorize('delete', $event);
        $event->delete(); // soft delete - events carry history
        ActivityLogger::log('event.deleted','Events',"Archived event: {$event->title}",
            $request->user()->user_id,'Event',$event->event_id);
        return response()->noContent();
    }

    /** Calendar feed for the dashboard month grid and the mobile calendar tab. */
    public function calendar(Request $request)
    {
        $from = Carbon::parse($request->input('from', now()->startOfMonth()));
        $to   = Carbon::parse($request->input('to', now()->endOfMonth()));
        $user = $request->user();

        // MULTI-DAY: match by INTERVAL OVERLAP, not by start date.
        //
        // whereBetween('start_datetime', ...) only found events that BEGAN
        // inside the window, so a 15-17 September event was invisible to anyone
        // viewing a window that began on the 16th, and an event spanning a month
        // boundary vanished from the later month entirely. An event belongs on
        // the calendar for every day it actually runs.
        //
        // Overlap test: start <= windowEnd AND end >= windowStart.
        $events = Event::with('category','venue')
            ->where('start_datetime', '<=', $to)
            ->where('end_datetime', '>=', $from)
            ->when(! $user->isAdministrator() && ! $user->hasRole('Organizer'),
                fn ($q) => $q->whereIn('event_status',['Published','Ongoing','On-Hold','Completed']))
            // A DRAFT BELONGS TO THE PEOPLE WORKING ON IT.
            //
            // The clause above exempts the Organizer ROLE from status filtering,
            // so the calendar used to hand every organizer every event in the
            // window - including other people's Drafts, which have never been
            // published to anyone. An Admin-created draft therefore appeared on
            // an unrelated organizer's calendar although they could not open it:
            // EventPolicy::view() already refuses them. This is that same rule,
            // applied in the query - a Draft is visible to an administrator, to
            // its owner, and to an invited (Pending or Accepted) collaborator,
            // and to nobody else.
            //
            // Only Drafts are affected. Every other status keeps exactly the
            // visibility it had, so published, ongoing, on-hold, completed,
            // cancelled and archived events are not hidden from anyone.
            ->when(! $user->isAdministrator(), fn ($q) => $q->where(fn ($v) => $v
                ->where('event_status', '!=', 'Draft')
                ->orWhere('organizer_id', $user->user_id)
                ->orWhereHas('collaborators', fn ($c) => $c
                    ->where('user_id', $user->user_id)
                    ->whereIn('invitation_status', ['Pending', 'Accepted']))))
            // ONLY EVENTS WHOSE AUDIENCE INCLUDES THE VIEWER.
            //
            // The rules above decide which STATUSES appear; nothing decided
            // WHO an event is for. Every Internal event targeted at another
            // department or classification, and every Invitation-Only event,
            // was handed to everyone - and tapping it on mobile ran
            // EventPolicy::view(), which refuses exactly those, so the app said
            // "This action is unauthorized." Seeded events are untargeted and
            // never hit it; manually created ones usually are targeted.
            //
            // Same clauses as the policy (see Event::scopeAudienceIncludes):
            // administrators, owners and invited collaborators are unaffected.
            ->audienceIncludes($user)
            ->get();

        return $this->ok($events->map(fn ($e) => [
            'event_id'       => $e->event_id,
            'title'          => $e->title,
            'start_datetime' => $e->start_datetime->toIso8601String(),
            'end_datetime'   => $e->end_datetime->toIso8601String(),
            'event_status'   => $e->event_status,
            'event_mode'     => $e->event_mode,
            'category'       => $e->category?->category_name,
            'venue'          => $e->venue?->venue_name ?? $e->venue_text,
            // Additive fields so a client can place a multi-day event on every
            // day it runs without re-deriving the span from the timestamps.
            'start_date'     => $e->start_datetime->toDateString(),
            'end_date'       => $e->end_datetime->toDateString(),
            'is_multi_day'   => $e->start_datetime->toDateString() !== $e->end_datetime->toDateString(),
        ]));
    }

    /** Standalone conflict check, used by the form before saving. */
    public function checkConflicts(Request $request)
    {
        $data = $request->validate([
            'venue_id'         => ['nullable','integer','exists:venues,venue_id'],
            'start_datetime'   => ['required','date'],
            'end_datetime'     => ['required','date','after:start_datetime'],
            'exclude_event_id' => ['nullable','integer'],
        ]);

        return $this->ok($this->conflicts->check(
            $data['venue_id'] ?? null,
            Carbon::parse($data['start_datetime']),
            Carbon::parse($data['end_datetime']),
            $data['exclude_event_id'] ?? null
        ));
    }

    // ---------- Collaborators ----------

    public function collaborators(Request $request, Event $event)
    {
        // Who runs the event and with which permissions is management data;
        // a read-only preview of a Public or Internal event does not include it.
        $this->authorize('viewManagement', $event);
        return $this->ok($event->collaborators()->with('user:user_id,first_name,last_name','collaboratorType')->get()
            ->map(fn ($c) => [
                'event_collaborator_id' => $c->event_collaborator_id,
                'user'                  => ['user_id'=>$c->user_id,'full_name'=>$c->user?->full_name],
                'type'                  => $c->collaboratorType?->type_name,
                'can_edit_event'        => $c->can_edit_event,
                'can_manage_attendance' => $c->can_manage_attendance,
                'can_manage_survey'     => $c->can_manage_survey,
                'invitation_status'     => $c->invitation_status,
            ]));
    }

    public function addCollaborator(Request $request, Event $event)
    {
        $this->authorize('publish', $event); // main organizer only
        $data = $request->validate([
            'user_id'               => ['required','integer','exists:users,user_id'],
            'collaborator_type_id'  => ['required','integer','exists:collaborator_types,collaborator_type_id'],
            'can_edit_event'        => ['boolean'],
            'can_manage_attendance' => ['boolean'],
            'can_manage_survey'     => ['boolean'],
        ]);

        if ((int) $data['user_id'] === $event->organizer_id) {
            return $this->fail('ALREADY_ORGANIZER','The main organizer cannot also be a collaborator.',422);
        }

        $collaborator = EventCollaborator::updateOrCreate(
            ['event_id'=>$event->event_id,'user_id'=>$data['user_id']],
            [...$data,'invitation_status'=>'Pending','invited_by'=>$request->user()->user_id]
        );

        $this->notifications->send($data['user_id'],'Collaboration request',
            "You have been invited to collaborate on {$event->title}.",'Invitation',$event->event_id);

        // GRANTING ACCESS IS AUDITABLE, and only the removals were recorded -
        // so the trail showed a collaborator being revoked with no entry for
        // how they came to have access. The permissions granted are kept with
        // the entry, since that is what a later reviewer needs to see.
        ActivityLogger::log('event.collaborator_added','Events',
            "Invited user #{$data['user_id']} to collaborate on {$event->title}",
            $request->user()->user_id, 'Event', $event->event_id, [
                'user_id'               => (int) $data['user_id'],
                'can_edit_event'        => (bool) ($data['can_edit_event'] ?? false),
                'can_manage_attendance' => (bool) ($data['can_manage_attendance'] ?? false),
                'can_manage_survey'     => (bool) ($data['can_manage_survey'] ?? false),
            ]);

        return $this->ok(['event_collaborator_id'=>$collaborator->event_collaborator_id,
            'invitation_status'=>'Pending'], [], 201);
    }

    /** Accept / Decline. Permissions become live only on Accept. */
    public function respondToCollaboration(Request $request, EventCollaborator $collaborator)
    {
        if ($collaborator->user_id !== $request->user()->user_id) {
            return $this->fail('FORBIDDEN','Only the invited user may respond to this request.',403);
        }
        $data = $request->validate(['action' => ['required','in:accept,decline']]);
        $result = $this->events->respondToCollaboration($collaborator, $data['action'] === 'accept');
        return $this->ok(['invitation_status' => $result->invitation_status]);
    }

    /**
     * Step 1 - REVOKE. Permissions stop immediately, but the row stays so the
     * event's history still shows that this person was once a collaborator.
     */
    public function removeCollaborator(Request $request, Event $event, EventCollaborator $collaborator)
    {
        $this->authorize('publish', $event);

        if ($collaborator->event_id !== $event->event_id) {
            return $this->fail('NOT_FOUND','That collaborator does not belong to this event.',404);
        }

        $collaborator->update(['invitation_status'=>'Revoked']);

        ActivityLogger::log('event.collaborator_revoked','Events',
            "Revoked collaborator #{$collaborator->user_id} on {$event->title}",
            $request->user()->user_id, 'Event', $event->event_id);

        return response()->noContent();
    }

    /**
     * Step 2 - DELETE the association entirely.
     *
     * Only for a collaboration that is already Revoked or Declined, so an active
     * collaborator can never be removed without first losing their permissions.
     * This deletes the LINK, never the event, and the activity log keeps the
     * historical record of what happened.
     */
    public function deleteCollaborator(Request $request, Event $event, EventCollaborator $collaborator)
    {
        $this->authorize('publish', $event);

        if ($collaborator->event_id !== $event->event_id) {
            return $this->fail('NOT_FOUND','That collaborator does not belong to this event.',404);
        }

        if (! in_array($collaborator->invitation_status, ['Revoked','Declined'], true)) {
            return $this->fail('COLLABORATOR_STILL_ACTIVE',
                'Revoke this collaborator first. Removing an active collaborator without '
              . 'revoking would drop their permissions silently.', 409);
        }

        $userId = $collaborator->user_id;
        $collaborator->delete();

        ActivityLogger::log('event.collaborator_deleted','Events',
            "Removed collaborator record #{$userId} from {$event->title}",
            $request->user()->user_id, 'Event', $event->event_id);

        return response()->noContent();
    }

    // ---------- Programme flow (the "Flow" tab) ----------

    /**
     * The programme flow, ordered by day and then by position within the day.
     *
     * MULTI-DAY: items carry an optional event_day. Items with no day (every
     * pre-existing single-day row) sort first and are returned unchanged, so a
     * one-day event behaves exactly as it did before.
     */
    public function programItems(Request $request, Event $event)
    {
        $this->authorize('view', $event);

        return $this->ok(
            $event->programItems()
                // reorder() CLEARS the ordering the relation already carries.
                // Event::programItems() is declared with ->orderBy('display_order'),
                // and Laravel APPENDS further clauses, so without this the SQL
                // read "ORDER BY display_order, event_day ..." - display_order
                // dominated and the items never grouped by day at all.
                ->reorder()
                ->orderByRaw('event_day IS NULL DESC')   // undated items first
                ->orderBy('event_day')
                ->orderBy('display_order')
                ->get()
        );
    }

    public function addProgramItem(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        $data = $request->validate([
            'event_day'     => ['nullable','date'],
            'start_time'    => ['required','date_format:H:i'],
            'end_time'      => ['nullable','date_format:H:i'],
            'activity_name' => ['required','string','max:255'],
            'speaker_name'  => ['nullable','string','max:255'],
        ]);
        $this->assertDayWithinEvent($event, $data['event_day'] ?? null);
        $data['event_id']      = $event->event_id;
        $data['display_order'] = ($event->programItems()->max('display_order') ?? 0) + 1;
        return $this->ok(EventProgramItem::create($data), [], 201);
    }

    /**
     * A programme item may only be pinned to a day the event actually runs.
     *
     * Server-side because the client's day picker is a convenience, not a
     * control: without this an item could be filed under a date outside the
     * event and would then be invisible in every day-grouped view.
     */
    protected function assertDayWithinEvent(Event $event, ?string $day): void
    {
        if ($day === null) return;

        $d     = \Carbon\Carbon::parse($day)->startOfDay();
        $first = $event->start_datetime->copy()->startOfDay();
        $last  = $event->end_datetime->copy()->startOfDay();

        if ($d->lt($first) || $d->gt($last)) {
            // THROW, do not return. Controller::fail() builds a response and
            // returns it; calling it from a void guard discarded that response
            // and execution carried on, so an out-of-range day was accepted
            // with a 201. An HttpResponseException aborts the request with the
            // same JSON body the caller expects.
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                $this->fail('DAY_OUTSIDE_EVENT',
                    'That day falls outside the event dates ('
                    . $first->toDateString() . ' to ' . $last->toDateString() . ').', 422)
            );
        }
    }

    /** Edit a programme item while the event is still editable. */
    public function updateProgramItem(Request $request, Event $event, EventProgramItem $item)
    {
        $this->authorize('update', $event);

        if ($item->event_id !== $event->event_id) {
            return $this->fail('NOT_FOUND','That programme item does not belong to this event.',404);
        }

        $data = $request->validate([
            'event_day'     => ['nullable','date'],
            'start_time'    => ['sometimes','date_format:H:i'],
            'end_time'      => ['nullable','date_format:H:i'],
            'activity_name' => ['sometimes','string','max:255'],
            'speaker_name'  => ['nullable','string','max:255'],
            'display_order' => ['sometimes','integer','min:0'],
        ]);
        if (array_key_exists('event_day', $data)) {
            $this->assertDayWithinEvent($event, $data['event_day']);
        }
        $item->update($data);

        return $this->ok($item->fresh());
    }

    public function deleteProgramItem(Request $request, Event $event, EventProgramItem $item)
    {
        $this->authorize('update', $event);

        if ($item->event_id !== $event->event_id) {
            return $this->fail('NOT_FOUND','That programme item does not belong to this event.',404);
        }
        $item->delete();
        return response()->noContent();
    }

    // ---------- Invitations ----------

    public function invite(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        $data = $request->validate([
            'user_ids'   => ['required','array','min:1'],
            'user_ids.*' => ['integer','exists:users,user_id'],
        ]);

        foreach ($data['user_ids'] as $userId) {
            EventInvitation::firstOrCreate(
                ['event_id'=>$event->event_id,'user_id'=>$userId],
                ['invitation_status'=>'Pending','invited_by'=>$request->user()->user_id]
            );
            $this->notifications->send($userId,"Invitation: {$event->title}",
                "You are invited to {$event->title}.",'Invitation',$event->event_id);
        }
        return $this->ok(['invited' => count($data['user_ids'])]);
    }

    protected function validateEvent(Request $request, bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'title'                       => [$r,'string','max:255'],
            'description'                 => [$r,'string'],
            'category_id'                 => [$r,'integer','exists:event_categories,category_id'],
            'event_mode'                  => [$r,'in:On-Ground,Online,Hybrid'],
            'venue_id'                    => ['nullable','integer','exists:venues,venue_id'],
            'venue_text'                  => ['nullable','string','max:255'],
            'meeting_link'                => ['nullable','url','max:500'],
            'speakers'                    => ['nullable','string'],
            'start_datetime'              => [$r,'date'],
            'end_datetime'                => [$r,'date','after:start_datetime'],
            'visibility_type'             => [$r,'in:Public,Internal,Invitation-Only'],
            'enable_registration'         => ['boolean'],
            'registration_start'          => ['nullable','date'],
            'registration_end'            => ['nullable','date','after_or_equal:registration_start'],
            'participant_limit'           => ['nullable','integer','min:1'],
            'allow_external_participants' => ['boolean'],
            'enable_attendance'           => ['boolean'],
            'enable_surveys'              => ['boolean'],
            'department_ids'              => ['nullable','array'],
            'target_classification_ids'   => ['nullable','array'],
        ]);

        // Conditional requirements by mode.
        $mode = $data['event_mode'] ?? $request->input('event_mode');
        if ($mode !== 'Online' && empty($data['venue_id']) && empty($data['venue_text']) && ! $partial) {
            abort(response()->json(['success'=>false,'error'=>['code'=>'VENUE_REQUIRED',
                'message'=>'On-ground and hybrid events require a venue.']],422));
        }
        if ($mode !== 'On-Ground' && empty($data['meeting_link']) && ! $partial) {
            abort(response()->json(['success'=>false,'error'=>['code'=>'MEETING_LINK_REQUIRED',
                'message'=>'Online and hybrid events require a meeting link.']],422));
        }
        return $data;
    }

    public function referenceData()
    {
        return $this->ok([
            'categories'         => EventCategory::where('is_active',true)->get(['category_id','category_name']),
            'venues'             => Venue::where('is_active',true)->get(['venue_id','venue_name','building','capacity','latitude','longitude','geofence_radius_meters']),
            'collaborator_types' => CollaboratorType::where('is_active',true)->get(['collaborator_type_id','type_name']),
            // Targeting lookups for the event form's Target Participants and
            // Departments pickers. Same tables the admin presets screen manages.
            'classifications'    => Classification::where('is_active',true)->orderBy('classification_name')->get(['classification_id','classification_name']),
            'departments'        => Department::where('is_active',true)->orderBy('department_name')->get(['department_id','department_name']),
        ]);
    }
}
