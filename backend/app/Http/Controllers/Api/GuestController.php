<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Event, EventExternalParticipant, GuestParticipant, Survey};
use App\Mail\VerificationCodeMail;
use App\Services\{GuestAccessService, CertificateService, SurveyService, AttendanceService};
use App\Services\Mail\CodeDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Guest participant access.
 *
 * AUTHENTICATION IS A SANCTUM TOKEN ISSUED AGAINST GuestParticipant.
 * personal_access_tokens is polymorphic, so a guest session is the same proven
 * mechanism university users get - random, stored hashed, revocable - rather
 * than a second auth system.
 *
 * THE GUEST IS ALWAYS READ FROM THE TOKEN, never from the request. There is no
 * guest_participant_id parameter on any endpoint here, so no amount of tampering
 * with a body or query string can reach another guest's data.
 */
class GuestController extends Controller
{
    public function __construct(
        private GuestAccessService $guests,
        private CertificateService $certificates,
        private SurveyService $surveys,
        // The SAME attendance service the university participant uses; it
        // already accepts an external participant, so guests need no second one.
        private AttendanceService $attendance,
        // The one exit for a one-time code. Nothing here returns a code to a
        // client; the challenge() helper below hands it to this instead.
        private CodeDeliveryService $mail,
    ) {}

    /**
     * STEP ONE of guest access: which identity is this?
     *
     * The email LOCATES an identity, it does not prove one - so this step NEVER
     * returns a session. Knowing an address used to be enough to become that
     * guest; now it only earns a one-time code sent to that address, and the
     * session is issued by verify() once the code comes back. Nothing here
     * accepts an id, and an address with no guest profile is simply told to
     * register.
     *
     * Institutional addresses are turned away here as well as at registration:
     * finding out at step one that you already have a university account is the
     * point of asking for the email first.
     */
    public function access(Request $request)
    {
        $data  = $request->validate(['email' => ['required','email','max:255']]);
        $email = GuestParticipant::normaliseEmail($data['email']);

        if (\App\Models\User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return $this->fail('USE_UNIVERSITY_LOGIN',
                'That email belongs to a university account. Please sign in with it instead.', 409);
        }

        $guest = GuestParticipant::whereRaw('LOWER(email) = ?', [$email])->first();

        // No identity yet. The client collects the registration details next;
        // the email is echoed back normalised so the form cannot re-submit a
        // differently-cased address and create a second identity.
        if (! $guest) {
            return $this->ok(['registered' => false, 'email' => $email]);
        }

        if (! $guest->isActive()) {
            return $this->fail('GUEST_SUSPENDED', 'This guest profile is no longer active.', 403);
        }

        return $this->ok(['registered' => true] + $this->challenge($guest));
    }

    /**
     * STEP TWO: redeem the one-time code and open the session.
     *
     * This is the ONLY place a guest token is minted. The code is checked
     * server-side against a stored hash, is single-use, expires, and is burned
     * after too many wrong guesses - see GuestAccessService::verifyCode().
     *
     * The route is throttled as well, so the per-code attempt ceiling cannot be
     * sidestepped by simply requesting a fresh code over and over.
     */
    public function verify(Request $request)
    {
        $data = $request->validate([
            'email' => ['required','email','max:255'],
            'code'  => ['required','string','max:16'],
        ]);

        $email = GuestParticipant::normaliseEmail($data['email']);
        $guest = GuestParticipant::whereRaw('LOWER(email) = ?', [$email])->first();

        // Deliberately the same refusal an incorrect code gets: confirming that
        // an address has no guest profile would turn this endpoint into a way
        // to enumerate who has one.
        if (! $guest) {
            return $this->fail('INVALID_CODE', 'That code is not correct.', 422);
        }

        if (! $guest->isActive()) {
            return $this->fail('GUEST_SUSPENDED', 'This guest profile is no longer active.', 403);
        }

        $guest = $this->guests->verifyCode($guest, $data['code']);

        return $this->ok($this->session($guest));
    }

    /**
     * Register a guest identity.
     *
     * No password: there is no credential to store, leak or reset. Returning
     * guests with the same email reuse their existing identity rather than
     * accumulating duplicates.
     *
     * Registering does NOT open a session either. It issues the same one-time
     * code the returning-guest path issues, so control of the address is proven
     * once, on the same code path, no matter which way the guest arrived.
     */
    public function register(Request $request)
    {
        $data = $request->validate([
            'full_name'        => ['required','string','max:200'],
            'email'            => ['required','email','max:255'],
            'contact_number'   => ['nullable','string','max:30'],
            'organization'     => ['nullable','string','max:200'],
            'participant_type' => ['required', Rule::in(
                ['External Participant','Guest Speaker','Industry Partner','Other'])],
        ]);

        $email = GuestParticipant::normaliseEmail($data['email']);

        // CHECKED BEFORE ANYTHING IS CREATED.
        //
        // This ran after identityFor() previously, so an institutional address
        // produced a guest row and *then* a 409 - leaving a stray guest identity
        // behind for an email that may never legitimately have one. Rejecting
        // first means the refusal writes nothing.
        if (\App\Models\User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return $this->fail('USE_UNIVERSITY_LOGIN',
                'That email belongs to a university account. Please sign in with it instead.', 409);
        }

        $guest = $this->guests->identityFor($email, $data);

        // A suspended guest may not open a new session. Checked after lookup
        // because suspension is a property of an existing identity.
        if (! $guest->isActive()) {
            return $this->fail('GUEST_SUSPENDED', 'This guest profile is no longer active.', 403);
        }

        return $this->ok(['registered' => true] + $this->challenge($guest), [], 201);
    }

    /** The authenticated guest's own profile. */
    public function me(Request $request)
    {
        return $this->ok($this->profile($this->guest($request)));
    }

    /** Revoke the current guest session. */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        return response()->noContent();
    }

    /**
     * The guest dashboard: events split by their ACTUAL start/end datetimes.
     *
     * Multi-day events are one record; ongoing means now falls inside the span.
     */
    public function dashboard(Request $request)
    {
        $guest  = $this->guest($request);
        $now    = now();
        $events = $this->guests->discoverableEvents($guest);

        $shape = fn (Event $e) => $this->shapeEvent($e, $guest);

        return $this->ok([
            'ongoing'  => $events->filter(fn ($e) => $e->start_datetime <= $now && $e->end_datetime >= $now)
                                 ->map($shape)->values(),
            'upcoming' => $events->filter(fn ($e) => $e->start_datetime > $now)->map($shape)->values(),
            'past'     => $events->filter(fn ($e) => $e->end_datetime < $now)->map($shape)->values(),
        ]);
    }

    /**
     * DISCOVERY feed for the month calendar.
     *
     * Everything the guest may SEE in the window, which deliberately includes a
     * Public event whose organizer disabled external participation: the guest
     * can find it and read it, and can_participate says they may not join it.
     * Hiding it would make a public university event invisible to the public.
     *
     * Matched by INTERVAL OVERLAP so a multi-day event appears on every day it
     * runs, the same rule the participant calendar uses.
     */
    public function calendar(Request $request)
    {
        $guest = $this->guest($request);
        $from  = $this->parseWindowBound($request->input('from', now()->startOfMonth()));
        $to    = $this->parseWindowBound($request->input('to', now()->endOfMonth()));

        $events = $this->guests->discoverableEvents($guest)
            ->filter(fn (Event $e) => $e->start_datetime <= $to && $e->end_datetime >= $from)
            ->values();

        return $this->ok([
            'events' => $events->map(fn (Event $e) => [
                'event_id'        => $e->event_id,
                'title'           => $e->title,
                'category'        => $e->category?->category_name,
                'event_status'    => $e->event_status,
                'event_mode'      => $e->event_mode,
                'start_datetime'  => $e->start_datetime,
                'end_datetime'    => $e->end_datetime,
                // The calendar entry stays openable either way; this only says
                // whether a join action belongs on it.
                'can_participate' => $this->guests->participationBlocker($e, $guest) === null,
            ])->values(),
            // The legend is driven by the same admin-managed preset list the
            // participant calendar uses, so colours agree across the two.
            'categories' => \App\Models\EventCategory::orderBy('category_id')
                ->get(['category_id','category_name']),
        ]);
    }

    /**
     * Parse one end of the calendar window, tolerating an unencoded '+' offset.
     *
     * THE PROBLEM IS URL ENCODING, NOT THE TIMESTAMP. In a query string '+' is
     * the encoded form of a space, so a caller that drops a raw ISO-8601 value
     * into a URL without urlencode()-ing it sends
     *
     *     ?from=2026-09-18T10:16:37+08:00
     *
     * and the server decodes it to
     *
     *     2026-09-18T10:16:37 08:00
     *
     * which Carbon rejects with "Double time specification" - it reads the
     * offset as a second time. Nothing here ever appended a timezone; the plus
     * sign was eaten in transit.
     *
     * The repair is deliberately narrow: only a full T-separated ISO-8601
     * timestamp followed by whitespace and exactly HH:MM is rewritten, because
     * in that shape a space can only have been a '+'. Formats where a space is
     * legitimate are untouched - 'Y-m-d H:i' keeps its space because it has no
     * 'T', and 'Y-m-d H:i:s' does not end in HH:MM. A '-08:00' offset needs no
     * repair at all, since '-' survives query decoding.
     *
     * NO TIMEZONE IS INTRODUCED OR ASSUMED. The offset the caller sent is
     * restored exactly, so the parsed instant is the one they meant and the
     * application's Asia/Manila handling is unaffected.
     */
    protected function parseWindowBound($value): \Illuminate\Support\Carbon
    {
        if (is_string($value)) {
            $value = preg_replace(
                '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?)\s(\d{2}:\d{2})$/',
                '$1+$2',
                $value
            );
        }

        return \Illuminate\Support\Carbon::parse($value);
    }

    /**
     * The JOINABLE events list - the guest equivalent of the participant
     * Events tab, split the same way.
     *
     * Filtered by participationBlocker(), so a Public event with external
     * participation off, an Internal event, and an Invitation-Only event the
     * guest was never admitted to are all absent. They remain discoverable on
     * the calendar; this list is specifically "events you can take part in".
     */
    public function events(Request $request)
    {
        $guest = $this->guest($request);
        $now   = now();

        $events = $this->guests->discoverableEvents($guest)
            ->filter(fn (Event $e) => $this->guests->participationBlocker($e, $guest) === null
                                      || $this->isRegistered($e, $guest));

        $shape = fn (Event $e) => $this->shapeEvent($e, $guest);

        return $this->ok([
            'ongoing'  => $events->filter(fn ($e) => $e->start_datetime <= $now && $e->end_datetime >= $now)
                                 ->map($shape)->values(),
            'upcoming' => $events->filter(fn ($e) => $e->start_datetime > $now)->map($shape)->values(),
            'past'     => $events->filter(fn ($e) => $e->end_datetime < $now)->map($shape)->values(),
        ]);
    }

    /**
     * The guest notification feed.
     *
     * DERIVED, NOT STORED, and deliberately so. `notifications.user_id` is NOT
     * NULL with a foreign key to `users`, so a guest cannot own a row in that
     * table - a guest is deliberately not a User. The alternatives were to widen
     * the table and duplicate every delivery path for a second audience, or to
     * read the state the guest already owns and describe it. This does the
     * latter: every item below is computed from that guest's own registrations,
     * attendance, survey and certificate state, which are the same facts their
     * dashboard already shows.
     *
     * It therefore reuses the existing notification VOCABULARY - the same
     * notification_type values, the same title/message/related_event_id shape -
     * so the mobile notification list renders these exactly as it renders a
     * university participant's, with no second presentation layer.
     *
     * The honest consequence: there is no read/unread state, because nothing is
     * persisted. The client does not offer "mark all read" for a guest rather
     * than pretending a tick was recorded.
     */
    public function notifications(Request $request)
    {
        $guest  = $this->guest($request);
        $now    = now();
        $items  = [];

        foreach ($this->guests->discoverableEvents($guest) as $event) {
            $link = $this->guests->linkFor($event, $guest, false);
            if (! $link) continue;             // nothing to say about an event they never joined

            $registration = $event->registrations()
                ->where('external_participant_id', $link->external_participant_id)
                ->where('registration_status', 'Registered')->first();

            if ($registration) {
                $items[] = [
                    'notification_type' => 'System',
                    'title'             => 'Registration confirmed',
                    'message'           => "You are registered for {$event->title}.",
                    'related_event_id'  => $event->event_id,
                    'created_at'        => $registration->registered_at ?? $event->start_datetime,
                ];
            }

            // A cancellation or hold matters most to someone who planned to attend.
            if ($registration && in_array($event->event_status, ['Cancelled','On-Hold'], true)) {
                $items[] = [
                    'notification_type' => 'Announcement',
                    'title'             => $event->event_status === 'Cancelled'
                        ? 'Event cancelled' : 'Event on hold',
                    'message'           => "{$event->title} is currently {$event->event_status}.",
                    'related_event_id'  => $event->event_id,
                    'created_at'        => $event->updated_at,
                ];
            }

            // Starting soon.
            if ($registration && $event->start_datetime > $now
                && $event->start_datetime <= $now->copy()->addDays(7)) {
                $items[] = [
                    'notification_type' => 'Reminder',
                    'title'             => 'Event starting soon',
                    'message'           => "{$event->title} starts on "
                        . $event->start_datetime->format('M j, Y g:i A') . '.',
                    'related_event_id'  => $event->event_id,
                    'created_at'        => $event->start_datetime->copy()->subDays(7),
                ];
            }

            if ($event->end_datetime >= $now) continue;   // the rest are post-event

            $survey = $this->surveyState($event, $link);
            if ($survey && $survey['eligible'] && ! $survey['already_submitted'] && $survey['accepting']) {
                $items[] = [
                    'notification_type' => 'Survey',
                    'title'             => 'Evaluation available',
                    'message'           => "Share your feedback on {$event->title}.",
                    'related_event_id'  => $event->event_id,
                    'created_at'        => $event->end_datetime,
                ];
            }

            $certificate = $this->certificateState($event, $link);
            if (($certificate['enabled'] ?? false) && ($certificate['eligible'] ?? false)) {
                $items[] = [
                    'notification_type' => 'Announcement',
                    'title'             => 'Certificate ready',
                    'message'           => "Your certificate for {$event->title} is available to download.",
                    'related_event_id'  => $event->event_id,
                    'created_at'        => $event->end_datetime,
                ];
            }
        }

        // Newest first, like the stored feed.
        usort($items, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        // A stable synthetic key so the list can be rendered without a row id.
        foreach ($items as $i => $item) {
            $items[$i]['notification_id'] =
                $item['related_event_id'] . ':' . $item['notification_type'] . ':' . $i;
            // Derived items carry no read state; saying so is more honest than
            // reporting them all unread forever.
            $items[$i]['read_at'] = null;
        }

        return $this->ok($items);
    }

    /**
     * Guest-facing event details.
     *
     * Everything a participant would read about the event, and nothing an
     * organizer would act on: no edit, publish, hold, cancel, collaborator or
     * targeting data is assembled here at all, so none of it can leak through a
     * client that forgets to hide a control.
     */
    public function eventDetails(Request $request, Event $event)
    {
        $guest = $this->guest($request);

        // Discovery is the gate. An Internal event, or an Invitation-Only event
        // this guest was never admitted to, is not theirs to open.
        if (! $this->guests->canDiscover($event, $guest)) {
            $this->deny('EVENT_NOT_AVAILABLE', 'This event is not available to guest participants.');
        }

        $link = $this->guests->linkFor($event, $guest, false);

        $shaped = $this->shapeEvent($event, $guest);

        return $this->ok($shaped + [
            'description'   => $event->description,
            'speakers'      => $event->speakers,
            'organizer'     => $event->organizer?->full_name,
            // The link is the way in, so it goes only to a guest who is
            // registered for this event - the same condition both guest
            // clients already displayed it on. Discovering a Public event
            // (external participation on or off) is not enough.
            'meeting_link'  => ($event->event_mode === 'On-Ground' || ! $shaped['registered'])
                ? null : $event->meeting_link,
            // The poster is an event attachment, not a column. Only its
            // existence is advertised here; the bytes come from the guest
            // poster route, which re-checks discovery for itself.
            'has_poster'    => $event->attachments()->where('purpose','poster')->exists(),
            'program_items' => $event->programItems()->get()
                ->map(fn ($i) => [
                    'event_day'  => $i->event_day,
                    'start_time' => $i->start_time,
                    'end_time'   => $i->end_time,
                    'activity'   => $i->activity_name,
                    'speaker'    => $i->speaker_name,
                ])->values(),
            // The guest's LATEST record, kept for backward compatibility only.
            // It is NOT the attendance answer: a guest present at one session
            // and absent at another has a latest record that may say either.
            // The clients now report every session from the guest sessions
            // route, and the overall answer is `my_attended`, which shapeEvent()
            // carries for every view.
            'attendance'    => $link ? $this->attendanceState($event, $link) : null,
        ]);
    }

    /**
     * ONE shaping of an event for a guest, used by the dashboard, the events
     * list and the details view.
     *
     * Kept in a single method because these three views must never disagree
     * about whether a guest may join an event or collect its certificate -
     * three copies of that judgement is three chances to drift.
     */
    protected function shapeEvent(Event $e, GuestParticipant $guest): array
    {
        // ONE participation lookup per event, reused by every flag below.
        $link  = $this->guests->linkFor($e, $guest, false);
        $blocker = $this->guests->participationBlocker($e, $guest);

        return [
            'event_id'      => $e->event_id,
            'title'         => $e->title,
            'category'      => $e->category?->category_name,
            'event_mode'    => $e->event_mode,
            'event_status'  => $e->event_status,
            'venue'         => $e->venue?->venue_name ?? $e->venue_text,
            'start_datetime'=> $e->start_datetime,
            'end_datetime'  => $e->end_datetime,
            'is_multi_day'  => $e->start_datetime->toDateString() !== $e->end_datetime->toDateString(),
            'registered'    => $link !== null && $e->registrations()
                ->where('external_participant_id', $link->external_participant_id)
                ->where('registration_status', 'Registered')->exists(),
            'requires_registration' => (bool) $e->enable_registration,
            // IS REGISTRATION OPEN RIGHT NOW? The SAME EventService predicate
            // the university listing reports, called the same way. The window
            // is identical for both audiences; `can_participate` alongside it
            // carries the guest-only permission gates.
            'registration_open'     => \App\Services\EventService::registrationWindowBlockReason($e) === null,
            // The participant Details tab reports whether attendance is taken,
            // and the Attendance tab needs it to decide what to render.
            'enable_attendance'     => (bool) $e->enable_attendance,
            // Why registration is unavailable, when it is.
            'participation_blocked_reason' => $blocker,
            'can_participate'              => $blocker === null,
            // Online events: check in by QR when the organizer opens a session
            // during the meeting; the organizer's platform report can also
            // establish attendance, matched by email.
            'attendance_note' => $e->event_mode === 'Online'
                ? 'When the organizer opens a session, check in by scanning the code shown in the meeting. '
                . 'Join using the same email address as your guest profile, so the meeting report can '
                . 'also record your attendance.'
                : null,

            // DID THIS GUEST ATTEND? Same field name, same meaning and the same
            // Present/Late rule as the university listing, so the shared status
            // resolver reads one concept rather than two shapes.
            //
            // IT LIVES HERE, IN THE ONE SHAPING EVERY VIEW USES. It used to be
            // added in eventDetails() alone, so the details view carried it and
            // the LISTING - which is what the event card renders - did not. The
            // key was simply absent from /guest/events, every card read it as
            // null, and a guest who had attended an ended event got neither
            // ATTENDED nor NOT ATTENDED. Putting it beside `registered`,
            // `survey` and `certificate` means the dashboard, the events list
            // and the details view cannot disagree about it.
            //
            // true/false where attendance applies - false when this guest has
            // no qualifying record, including no record at all - and null only
            // where the event takes no attendance. Scoped to $link, which is
            // derived from the authenticated guest's token.
            'my_attended'     => $this->guestAttended($e, $link),

            // DECIDED HERE, NOT IN THE CLIENT. Both are server judgements -
            // whether a survey is open to this guest, and which certificate
            // prerequisites are outstanding - so every client renders an answer
            // rather than computing one and risking disagreement with the
            // server that will refuse them anyway.
            //
            // Attached for EVERY event, not only ended ones. The event view now
            // has a Survey tab and a Certificate tab that exist before the
            // event finishes, and "what will this certificate require?" is
            // useful to a guest deciding whether to attend. Withholding the
            // state made those tabs claim certificates were disabled when they
            // were merely not yet earned.
            'survey'      => $this->surveyState($e, $link),
            'certificate' => $this->certificateState($e, $link),
        ];
    }

    /**
     * Stream the event poster to a guest who may discover the event.
     *
     * Discovery is re-checked here rather than trusted from the details call,
     * because this route can be requested on its own. Only the POSTER is
     * reachable: the budget document, the attendance report and the certificate
     * template are organizer material and are never selected by this query.
     */
    public function poster(Request $request, Event $event)
    {
        $guest = $this->guest($request);

        if (! $this->guests->canDiscover($event, $guest)) {
            $this->deny('EVENT_NOT_AVAILABLE', 'This event is not available to guest participants.');
        }

        $poster = $event->attachments()->where('purpose', 'poster')->latest('attachment_id')->first();

        if (! $poster) {
            return $this->fail('NO_POSTER', 'This event has no poster.', 404);
        }

        return \Illuminate\Support\Facades\Storage::disk('local')
            ->response($poster->stored_path, $poster->original_filename,
                       ['Content-Type' => $poster->mime_type ?: 'application/octet-stream']);
    }

    /**
     * Already registered?
     *
     * Used to keep an event a guest ALREADY joined in their Events list even if
     * the organizer later turns external participation off - withdrawing the
     * option to join should not erase a commitment they already made.
     */
    protected function isRegistered(Event $event, GuestParticipant $guest): bool
    {
        $link = $this->guests->linkFor($event, $guest, false);
        if (! $link) return false;

        return $event->registrations()
            ->where('external_participant_id', $link->external_participant_id)
            ->where('registration_status', 'Registered')->exists();
    }

    /** Whether this guest has an attendance record for the event. */
    /**
     * Whether THIS guest has a qualifying attendance record for the event.
     *
     * Present and Late qualify, Absent does not - CertificateService's own
     * constant, so the badge and the certificate can never disagree about
     * whether someone took part.
     *
     * SCOPED TO THE AUTHENTICATED GUEST'S PARTICIPATION ROW. The query is keyed
     * on external_participant_id, which comes from the token-derived link, so
     * another participant's record cannot be read no matter what is requested.
     * A guest with no participation row has nothing recorded.
     */
    protected function guestAttended(Event $event, ?EventExternalParticipant $link): ?bool
    {
        if (! $event->enable_attendance) return null;
        if (! $link) return false;

        return \App\Models\AttendanceRecord::query()
            ->whereIn('attendance_status', \App\Services\CertificateService::ELIGIBLE_STATUSES)
            ->where('external_participant_id', $link->external_participant_id)
            ->whereHas('session', fn ($q) => $q->where('event_id', $event->event_id))
            ->exists();
    }

    protected function attendanceState(Event $event, EventExternalParticipant $link): ?array
    {
        $record = \App\Models\AttendanceRecord::where('external_participant_id', $link->external_participant_id)
            ->whereHas('session', fn ($q) => $q->where('event_id', $event->event_id))
            ->orderByDesc('attendance_id')->first();

        if (! $record) return null;

        return [
            'status'     => $record->attendance_status,
            'method'     => $record->attendance_method,
            'recorded_at'=> $record->check_in_time,
        ];
    }

    /** Register the authenticated guest for an event. */
    public function registerForEvent(Request $request, Event $event)
    {
        return $this->ok($this->guests->register($event, $this->guest($request)), [], 201);
    }

    /**
     * The event's attendance sessions, as a guest participant sees them.
     *
     * The read side of the participant attendance screen. Discovery is the
     * gate, exactly as it is for the details view.
     */
    public function sessions(Request $request, Event $event)
    {
        $guest = $this->guest($request);

        if (! $this->guests->canDiscover($event, $guest)) {
            $this->deny('EVENT_NOT_AVAILABLE', 'This event is not available to guest participants.');
        }

        $link = $this->guests->linkFor($event, $guest, false);

        // Make the schedule authoritative before reporting status, exactly as
        // the university sessions endpoint does, so a session reads Open/Closed
        // correctly for a guest even if cron is not running. Same service, same
        // call - the guest was simply not getting it.
        $this->attendance->syncSchedule($event->event_id);

        return $this->ok($event->attendanceSessions()->orderBy('session_start')->get()
            ->map(function ($s) use ($link) {
                $record = $link
                    ? \App\Models\AttendanceRecord::where('session_id', $s->session_id)
                        ->where('external_participant_id', $link->external_participant_id)->first()
                    : null;

                return [
                    'session_id'     => $s->session_id,
                    'session_name'   => $s->session_name,
                    'session_start'  => $s->session_start,
                    'session_end'    => $s->session_end,
                    'session_status' => $s->session_status,
                    // What the session IS, once its configured end time is taken
                    // into account - the same value the university endpoint now
                    // appends, so a guest screen never has to work it out.
                    'effective_status' => $s->effectiveStatus(),
                    'is_open'        => $s->isOpen(),
                    'require_geofence' => (bool) $s->require_geofence,
                    // WHY A GUEST COULD NOT CHECK OUT.
                    //
                    // Check-out has always existed for guests: the route, the
                    // controller and AttendanceService::checkOut() all accept an
                    // external participant. What was missing was this one field.
                    // The shared attendance screen only offers the control when
                    // the SESSION asks for a check-out, and this hand-shaped
                    // payload omitted `require_checkout` while the university
                    // endpoint returns the whole model - so the button had no
                    // way to know it applied and never rendered. The capability
                    // was there; the fact was not being reported.
                    'require_checkout' => (bool) $s->require_checkout,
                    // The guest's OWN record for this session, never anyone else's.
                    'my_attendance'  => $record ? [
                        'status'         => $record->attendance_status,
                        'method'         => $record->attendance_method,
                        'check_in_time'  => $record->check_in_time,
                        'check_out_time' => $record->check_out_time,
                    ] : null,
                ];
            })->values());
    }

    /**
     * Guest check-in - the SAME AttendanceService the participant uses.
     *
     * This is a thin wrapper, deliberately. AttendanceService::checkIn() already
     * takes an $externalParticipantId and already enforces the QR token window,
     * the session state, external-participation eligibility, the geofence and
     * duplicate scans. Only the university CONTROLLER was user-only, so the
     * guest needed a way in, not a second attendance system.
     *
     * The guest is resolved from the token and their participation row is
     * resolved server-side, so nothing in the request names who is checking in.
     */
    public function checkIn(Request $request)
    {
        $guest = $this->guest($request);

        $data = $request->validate([
            'session_id'          => ['required','integer','exists:attendance_sessions,session_id'],
            'token_value'         => ['nullable','string'],
            'short_code'          => ['nullable','string','max:8'],
            'latitude'            => ['nullable','numeric','between:-90,90'],
            'longitude'           => ['nullable','numeric','between:-180,180'],
            'gps_accuracy_meters' => ['nullable','numeric','min:0'],
            'location_mocked'     => ['nullable','boolean'],
            'platform'            => ['nullable','string','in:ios,android,web'],
        ]);

        if (empty($data['token_value']) && empty($data['short_code'])) {
            return $this->fail('QR_REQUIRED',
                'Scan the code displayed by the organizer, or type the short code.', 422);
        }

        $session = \App\Models\AttendanceSession::with('event')->findOrFail($data['session_id']);
        $link    = $this->participationForAttendance($session->event, $guest);

        $result = $this->attendance->checkIn(
            $session,
            $data['token_value'] ?? null,
            $data['short_code'] ?? null,
            null,                                   // no university user
            $link->external_participant_id,
            $data['latitude'] ?? null,
            $data['longitude'] ?? null,
            $data['gps_accuracy_meters'] ?? null,
            $data['location_mocked'] ?? null,
            $data['platform'] ?? null,
        );

        return $this->ok($result);
    }

    /** Guest check-out, through the same service. */
    public function checkOut(Request $request)
    {
        $guest = $this->guest($request);

        $data = $request->validate([
            'session_id' => ['required','integer','exists:attendance_sessions,session_id'],
        ]);

        $session = \App\Models\AttendanceSession::with('event')->findOrFail($data['session_id']);
        $link    = $this->participationForAttendance($session->event, $guest);

        $record = $this->attendance->checkOut($session, null, $link->external_participant_id);

        return $this->ok([
            'attendance_status' => $record->attendance_status,
            'check_out_time'    => $record->check_out_time,
        ]);
    }

    /**
     * The participation row attendance will be recorded against.
     *
     * Created on demand when participation is permitted, because attending IS
     * participating: event_external_participants exists precisely to hold the
     * event-specific relationship, and GuestAccessService::register() creates it
     * the same way. A guest the organizer has not opened the event to is refused
     * here rather than at the attendance layer, so the message says WHY.
     */
    protected function participationForAttendance(Event $event, GuestParticipant $guest): EventExternalParticipant
    {
        if ($blocker = $this->guests->participationBlocker($event, $guest)) {
            $this->deny('PARTICIPATION_NOT_ALLOWED', $blocker);
        }

        return $this->guests->linkFor($event, $guest, true);
    }

    /**
     * The survey form for a guest respondent.
     *
     * Same SurveyService, same questions, same ordering and same rating scales
     * as the university route - only the identity differs. There is no separate
     * guest survey, guest question model or guest answer table.
     */
    public function survey(Request $request, Survey $survey)
    {
        $guest = $this->guest($request);
        $event = $survey->event;
        $link  = $this->requireParticipation($event, $guest);

        return $this->ok([
            'survey_id'        => $survey->survey_id,
            'title'            => $survey->title,
            'description'      => $survey->description,
            'event'            => ['event_id' => $event->event_id, 'title' => $event->title],
            'anonymous_mode'   => $survey->isAnonymous(),
            'survey_status'    => $survey->survey_status,
            'opening_datetime' => $survey->opening_datetime?->toIso8601String(),
            'closing_datetime' => $survey->closing_datetime?->toIso8601String(),
            'accepting'        => $survey->isAcceptingResponses(),
            'already_submitted'=> $this->surveys->hasSubmittedExternal($survey, $link->external_participant_id),
            'eligible'         => $this->surveys->isEligibleExternal($survey, $link->external_participant_id),
            'questions'        => $this->surveys->questionsPayload($survey),
        ]);
    }

    /**
     * Record a guest's response.
     *
     * The respondent is the participation row resolved from the TOKEN, so a
     * guest cannot answer as anybody else. Anonymity is unchanged and is not a
     * client concern: when the survey is anonymous, SurveyService writes the
     * answers with no submission link at all, so a guest response is exactly as
     * unattributable as a university one.
     */
    public function submitSurvey(Request $request, Survey $survey)
    {
        $guest = $this->guest($request);
        $link  = $this->requireParticipation($survey->event, $guest);

        $data = $request->validate([
            'answers'                      => ['required','array','min:1'],
            'answers.*.question_id'        => ['required','integer','exists:survey_questions,question_id'],
            'answers.*.answer_text'        => ['nullable','string','max:5000'],
            // Outer bound only. The REAL ceiling is the owning question's
            // configured scale, enforced by the service below.
            'answers.*.rating_value'       => ['nullable','integer','between:1,10'],
            'answers.*.selected_option_id' => ['nullable','integer','exists:survey_question_options,option_id'],
        ]);

        $this->surveys->assertAnswersAcceptable($survey, $data['answers']);

        $this->surveys->submitResponse($survey, null, $link->external_participant_id, $data['answers']);

        return $this->ok([
            'message'      => 'Response submitted. Thank you.',
            'submitted_at' => now()->toIso8601String(),
            'anonymous'    => $survey->isAnonymous(),
        ], [], 201);
    }

    /**
     * Certificate availability for the authenticated guest.
     *
     * Same CertificateService as university participants - the requirements the
     * organizer configured apply identically.
     */
    public function certificateEligibility(Request $request, Event $event)
    {
        $guest = $this->guest($request);
        $link  = $this->guests->linkFor($event, $guest, false);

        return $this->ok($this->certificateState($event, $link));
    }

    /**
     * Download the authenticated guest's own certificate.
     *
     * No identifier is accepted from the request. The name printed comes from
     * the guest's EUnify profile, never from an attendance report.
     */
    public function downloadCertificate(Request $request, Event $event)
    {
        $guest = $this->guest($request);
        $link  = $this->guests->linkFor($event, $guest, false);

        if (! $event->enable_certificates) {
            return $this->fail('CERTIFICATES_DISABLED', 'Certificates are not enabled for this event.', 404);
        }

        if (! $link || ! $this->certificates->isEligible($event, null, $link->external_participant_id)) {
            return $this->fail('NOT_ELIGIBLE',
                'You have not yet satisfied this event\'s certificate requirements.', 403);
        }

        $pdf = $this->certificates->renderForName($event, $guest->full_name);

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'
                                   . $this->certificates->filenameFor($event, $guest->full_name) . '"',
        ]);
    }

    // ---- helpers ---------------------------------------------------------

    /** The authenticated guest, from the token. Never from the request. */
    protected function guest(Request $request): GuestParticipant
    {
        $guest = $request->user();

        if (! $guest instanceof GuestParticipant) {
            abort(response()->json(['success' => false,
                'error' => ['code' => 'GUEST_ONLY', 'message' => 'This area is for guest participants.']], 403));
        }

        return $guest;
    }

    /**
     * The guest's participation row for an event, or 403.
     *
     * Two gates, in the order the visibility rules define them: an Internal
     * event is not a guest's to reach at all, and beyond that a guest needs an
     * actual participation row. The row is created only by registering or by an
     * organizer admitting them, so this is also what stops a guest opening the
     * survey for an event they merely browsed.
     */
    protected function requireParticipation(Event $event, GuestParticipant $guest): EventExternalParticipant
    {
        if ($event->visibility_type === 'Internal') {
            $this->deny('EVENT_NOT_AVAILABLE', 'This event is limited to university participants.');
        }

        $link = $this->guests->linkFor($event, $guest, false);

        if (! $link) {
            $this->deny('NOT_A_PARTICIPANT', 'You did not take part in this event.');
        }

        return $link;
    }

    /**
     * The event's survey as it stands for this guest, or null when there is
     * nothing to show.
     *
     * Draft surveys are excluded: an organizer still assembling one has not
     * published it to anybody. A survey the guest has already answered is still
     * returned, so the dashboard can say so rather than offering the action
     * again and failing at submit.
     */
    protected function surveyState(Event $event, ?EventExternalParticipant $link): ?array
    {
        if (! $link) return null;

        $survey = $event->surveys()->where('survey_status', '!=', 'Draft')
            ->orderBy('survey_id')->first();

        if (! $survey) return null;

        return [
            'survey_id'         => $survey->survey_id,
            'title'             => $survey->title,
            'accepting'         => $survey->isAcceptingResponses(),
            'eligible'          => $this->surveys->isEligibleExternal($survey, $link->external_participant_id),
            'already_submitted' => $this->surveys->hasSubmittedExternal($survey, $link->external_participant_id),
        ];
    }

    /**
     * Certificate requirements and what is outstanding, straight from
     * CertificateService.
     *
     * A guest with no participation row is evaluated with no participant at
     * all, which reports every configured requirement as unmet - the honest
     * answer, and the one the client needs in order to name what is missing.
     */
    protected function certificateState(Event $event, ?EventExternalParticipant $link): array
    {
        // SHORT-CIRCUIT WHEN CERTIFICATES ARE OFF, so a read never writes.
        // evaluate() goes through CertificateService::configFor(), which
        // firstOrCreate()s an event_certificates row. Now that this runs for
        // every listed event rather than only ended ones, calling it for events
        // whose organizer never enabled certificates would create a
        // configuration row for each of them purely because a guest looked at
        // the calendar. The answer for such an event is fixed anyway.
        if (! $event->enable_certificates) {
            return ['enabled' => false, 'eligible' => false,
                    'requirements' => [], 'satisfied' => [], 'missing' => []];
        }

        $state = $this->certificates->evaluate($event, null, $link?->external_participant_id);

        // THE STATE MUST MATCH WHAT THE DOWNLOAD ROUTE WILL GRANT.
        //
        // downloadCertificate() refuses a guest with no participation row
        // outright. evaluate() cannot know that rule: for an event whose
        // organizer enabled certificates but configured no requirements, it
        // finds nothing missing and reports eligible even for a guest who never
        // joined. Now that the event card shows this state as "Certificate
        // ready", that would promise a certificate the server then refuses.
        // A guest with no participation row is therefore never eligible here -
        // the same answer the download gives. The requirements and what is
        // missing are still CertificateService's, untouched.
        if (! $link) {
            $state['eligible'] = false;
        }

        return $state;
    }

    protected function deny(string $code, string $message): void
    {
        abort(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], 403));
    }

    /**
     * Issue a one-time code, EMAIL IT, and describe the challenge to the client.
     *
     * NO SESSION IS RETURNED HERE. The response says only that a code exists
     * and when it lapses, so the client can show a countdown and a "resend".
     *
     * THE CODE ITSELF IS NOT IN THE RESPONSE. It used to be: a
     * `dev_verification_code` field was added whenever APP_ENV was local, and
     * the guest screens read it straight out of the payload - which meant
     * anyone who could post an email address held that address's code. It is
     * now emailed to the address being verified and returned to nobody.
     *
     * A FAILED SEND IS REPORTED AS A FAILURE. `verification_sent` is false and
     * the caller surfaces a retry; it never claims an email went out. The
     * pending code is left in place deliberately - it expires on its own in
     * CODE_TTL_MINUTES and a resend overwrites it, so the challenge is never
     * left in a state the guest cannot get out of. Nothing is verified and no
     * session is issued either way: that still requires the code itself.
     */
    protected function challenge(GuestParticipant $guest): array
    {
        $code = $this->guests->issueVerificationCode($guest);

        $sent = $this->mail->send($guest->email, VerificationCodeMail::GUEST_ACCESS,
            $code, $guest->full_name ?? null,
            GuestAccessService::CODE_TTL_MINUTES.' minutes');

        return [
            'verification_required' => true,
            'verification_sent'     => $sent,
            'email'                 => $guest->email,
            'expires_at'            => $guest->fresh()->verification_expires_at?->toIso8601String(),
            'message'               => $sent
                ? 'Verification code sent to your email. Please check your inbox.'
                : 'We could not send the verification code right now. Please try again in a moment.',
        ];
    }

    protected function session(GuestParticipant $guest): array
    {
        $guest->update(['last_seen_at' => now()]);

        // AN EXPLICIT EXPIRY, BECAUSE A GUEST CANNOT REFRESH.
        //
        // Without a third argument Sanctum applies config('sanctum.expiration'),
        // which is 15 minutes here - the university ACCESS-token window, kept
        // short because the university client renews it against our rotating
        // refresh-token table. A guest has no refresh token and no refresh
        // route, so that default silently ended a guest session a quarter of an
        // hour after verification and left the app holding a dead token.
        //
        // The lifetime is still bounded, and nothing else about the token
        // changes: random, stored hashed, scoped by the 'guest' ability, and
        // revoked on sign-out.
        $expiresAt = now()->addHours(max(1, (int) config('eunify.guest_session_hours', 12)));

        return [
            'guest' => $this->profile($guest),
            // Opaque Sanctum token. Abilities scope it to guest endpoints, so
            // it cannot be replayed against organizer or admin routes.
            'token' => $guest->createToken('guest-session', ['guest'], $expiresAt)->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    protected function profile(GuestParticipant $guest): array
    {
        return [
            'guest_participant_id' => $guest->guest_participant_id,
            'full_name'            => $guest->full_name,
            'email'                => $guest->email,
            'contact_number'       => $guest->contact_number,
            'organization'         => $guest->organization,
            'participant_type'     => $guest->participant_type,
        ];
    }
}
