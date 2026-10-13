<?php
namespace App\Services\Reporting;

use App\Models\{Event, AttendanceRecord, SurveyAnswer, EventCertificate};
use App\Services\{CertificateService, SurveyService};

/**
 * CONSOLIDATED EVENT ANALYTICS — read from the records, never estimated.
 *
 * Every figure here is counted from the same tables the rest of EUnify writes:
 *
 *   registered        event_registrations with registration_status = Registered
 *   attendance        attendance_records, by the status the attendance module
 *                     recorded (QR, geofence, manual, or the organizer's online
 *                     meeting report) - this service only counts them
 *   attended          a qualifying record per CertificateService::ELIGIBLE_STATUSES
 *                     (Present, Late) - the same rule as certificates and cards
 *   survey            SurveyService::results(), the results screen's own figures
 *
 * NOTHING IS FILLED IN. A metric that does not apply to an event is reported
 * as { applicable: false, reason } rather than as 0, because "nobody attended"
 * and "this event took no attendance" are different facts and a report, a
 * chart or the Gemini narrative must never confuse them.
 *
 * The work is split so the arithmetic can be checked on its own: snapshot()
 * gathers raw facts from the database, and build() - a pure function of those
 * facts - does every count, intersection and percentage.
 */
class EventAnalyticsService
{
    /**
     * Bumped if the snapshot shape ever changes, so stored versions stay readable.
     * 2: sessions carry session_id, survey questions carry survey/question ids,
     *    and a per-survey list - the identities reportProjection() keys on.
     */
    public const SCHEMA = 2;

    public function __construct(private SurveyService $surveys) {}

    /** The full analytics snapshot for one event, as of now. */
    public function snapshot(Event $event): array
    {
        $event->loadMissing('category', 'venue', 'organizer');

        // Who holds an ACTIVE registration. Keys are 'u<id>' / 'x<id>' so a
        // university participant and a guest can never collide.
        $registered = $event->registrations()
            ->where('registration_status', 'Registered')
            ->get(['user_id', 'external_participant_id'])
            ->map(fn ($r) => self::participantKey($r->user_id, $r->external_participant_id))
            ->filter()->unique()->values()->all();

        $sessions = $event->attendanceSessions()->orderBy('session_start')
            ->get(['session_id', 'session_name', 'session_start', 'session_end'])
            ->map(fn ($s) => [
                'session_id'    => $s->session_id,
                'session_name'  => $s->session_name,
                'session_start' => $s->session_start?->toIso8601String(),
                'session_end'   => $s->session_end?->toIso8601String(),
                // The LOCAL calendar date and clock times, in the application
                // timezone, decided here once so no consumer (the report page,
                // the Gemini facts, the narrative check, the PDF) has to
                // re-derive a day from a timestamp.
                'date'          => $s->session_start?->copy()->setTimezone(config('app.timezone'))->toDateString(),
                'start_time'    => $s->session_start?->copy()->setTimezone(config('app.timezone'))->format('H:i'),
                'end_time'      => $s->session_end?->copy()->setTimezone(config('app.timezone'))->format('H:i'),
            ])->all();

        $records = AttendanceRecord::query()
            ->whereIn('session_id', array_column($sessions, 'session_id'))
            ->get(['session_id', 'user_id', 'external_participant_id', 'attendance_status'])
            ->map(fn ($r) => [
                'session_id' => $r->session_id,
                'key'        => self::participantKey($r->user_id, $r->external_participant_id),
                'status'     => $r->attendance_status,
            ])->all();

        // Surveys that were actually run. A Draft was never shown to anybody.
        $surveys = $event->surveys()->where('survey_status', '!=', 'Draft')
            ->with('questions.options')->orderBy('survey_id')->get()
            ->map(fn ($s) => [
                'survey_id' => $s->survey_id,
                'title'   => $s->title,
                'status'  => $s->survey_status,
                'results' => $this->surveys->results($s),
            ])->all();

        $certificate = null;
        if ($event->enable_certificates) {
            // READ ONLY. CertificateService::configFor() would create a row;
            // a report must never write configuration as a side effect. A
            // missing row means the schema defaults, which are these.
            $config = EventCertificate::where('event_id', $event->event_id)->first();
            $certificate = [
                'registration' => (bool) ($config->require_registration ?? false),
                'attendance'   => (bool) ($config->require_attendance ?? true),
                'survey'       => (bool) ($config->require_survey ?? false),
            ];
        }

        return self::build([
            'event' => [
                'event_id'       => $event->event_id,
                'title'          => $event->title,
                'category'       => $event->category?->category_name,
                'event_mode'     => $event->event_mode,
                'event_status'   => $event->event_status,
                'start_datetime' => $event->start_datetime?->toIso8601String(),
                'end_datetime'   => $event->end_datetime?->toIso8601String(),
                'date_label'     => self::dateLabel($event->start_datetime, $event->end_datetime),
                'is_multi_day'   => $event->start_datetime?->toDateString() !== $event->end_datetime?->toDateString(),
                'venue'          => $event->event_mode === 'Online'
                                        ? null
                                        : ($event->venue?->venue_name ?? $event->venue_text),
                // Whether a meeting link exists - never the link itself, which
                // is an access credential and has no place in a report.
                'has_meeting_link' => ! empty($event->meeting_link),
                'organizer'      => $event->organizer?->full_name,
                // THE DAYS ATTENDANCE WAS ACTUALLY TAKEN, from the sessions,
                // next to the event's own dates. A report (and the AI facts)
                // describing a "single-day program" whose sessions ran on two
                // days came from reading the event dates alone.
                'schedule'       => self::schedule($event, $event->attendanceSessions()->get(['session_start', 'session_end'])),
            ],
            'registration_enabled' => (bool) $event->enable_registration,
            'registered'           => $registered,
            'attendance_enabled'   => (bool) $event->enable_attendance,
            'sessions'             => $sessions,
            'records'              => $records,
            'surveys_enabled'      => (bool) $event->enable_surveys,
            'surveys'              => $surveys,
            'rating'               => $this->ratingSummary($event),
            'certificate'          => $certificate,
            'eligible_statuses'    => CertificateService::ELIGIBLE_STATUSES,
        ]);
    }

    /**
     * PURE: every count and percentage, from raw facts only.
     *
     * No database, no clock except `generated_at`, no framework. Given the same
     * input it always returns the same figures, which is what makes it
     * checkable - and what lets a stored snapshot be trusted later.
     */
    public static function build(array $raw): array
    {
        $eligible = $raw['eligible_statuses'] ?? ['Present', 'Late'];
        $statuses = ['Present', 'Late', 'Absent', 'Excused'];

        // ---- Registration -------------------------------------------------
        $registeredKeys = array_values(array_unique($raw['registered'] ?? []));
        $registration = ($raw['registration_enabled'] ?? false)
            ? ['applicable' => true, 'registered' => count($registeredKeys)]
            : ['applicable' => false, 'registered' => null,
               'reason' => 'Registration was not required for this event.'];

        // ---- Attendance ---------------------------------------------------
        $sessions = $raw['sessions'] ?? [];
        $records  = $raw['records'] ?? [];

        if (! ($raw['attendance_enabled'] ?? false)) {
            $attendance = ['applicable' => false,
                'reason' => 'Attendance was not taken for this event.'];
        } elseif (count($sessions) === 0) {
            $attendance = ['applicable' => false,
                'reason' => 'No attendance session was held for this event.'];
        } else {
            $byStatus = array_fill_keys($statuses, 0);
            $perSession = [];
            foreach ($sessions as $s) {
                $perSession[$s['session_id']] = [
                    'session_id'    => $s['session_id'],
                    'session_name'  => $s['session_name'],
                    'session_start' => $s['session_start'] ?? null,
                    'date'          => $s['date'] ?? self::localDate($s['session_start'] ?? null),
                    'start_time'    => $s['start_time'] ?? null,
                    'end_time'      => $s['end_time'] ?? null,
                ] + array_fill_keys($statuses, 0) + ['total' => 0];
            }

            $attendedKeys = [];
            $sessionAttendees = [];   // session_id => [key => true], qualifying records only
            foreach ($records as $r) {
                $status = $r['status'];
                if (! in_array($status, $statuses, true)) continue;
                $byStatus[$status]++;
                if (isset($perSession[$r['session_id']])) {
                    $perSession[$r['session_id']][$status]++;
                    $perSession[$r['session_id']]['total']++;
                }
                if (in_array($status, $eligible, true) && $r['key']) {
                    $attendedKeys[$r['key']] = true;
                    $sessionAttendees[$r['session_id']][$r['key']] = true;
                }
            }

            // PER SESSION, PEOPLE: distinct participants with a qualifying
            // record in that session - the figure the Attendance tab shows as
            // "Checked In" for the selected session (one record per person per
            // session is enforced by uq_attendance_user / uq_attendance_external,
            // so it equals that session's Present + Late).
            foreach ($perSession as $sid => &$row) {
                $row['attended'] = count($sessionAttendees[$sid] ?? []);
            }
            unset($row);

            // In EVERY session, for the explanation of a multi-session event.
            $everySession = 0;
            foreach (array_keys($attendedKeys) as $key) {
                $inAll = true;
                foreach (array_keys($perSession) as $sid) {
                    if (! isset($sessionAttendees[$sid][$key])) { $inAll = false; break; }
                }
                if ($inAll) $everySession++;
            }

            // PER LOCAL CALENDAR DAY, from the same records. A day's "attended"
            // is distinct people with a qualifying record in any of THAT day's
            // sessions - never the sum of its sessions' figures - and a day's
            // records are only that day's records. Kept apart from the
            // event-wide figures so a narrative can never have to infer which
            // day a total belongs to.
            $dayRows = [];
            foreach ($perSession as $sid => $row) {
                $date = $row['date'] ?? null;
                if ($date === null) continue;
                $dayRows[$date] ??= ['date' => $date, 'date_label' => self::labelFor($date), 'sessions' => [],
                                     'records_by_status' => array_fill_keys($statuses, 0), 'record_count' => 0,
                                     'people' => []];
                $dayRows[$date]['sessions'][] = $row['session_name'];
                foreach ($statuses as $st) $dayRows[$date]['records_by_status'][$st] += $row[$st];
                $dayRows[$date]['record_count'] += $row['total'];
                $dayRows[$date]['people'] += $sessionAttendees[$sid] ?? [];
            }
            ksort($dayRows);
            // Only a date inside the event's RECORDED dates is a scheduled
            // "Day n". A session stored on another date (a data issue - e.g. a
            // stray "Day 4" after a three-day event) keeps its own figures but
            // is flagged and never numbered, so it cannot pass for a scheduled day.
            $first = self::localDate($raw['event']['start_datetime'] ?? null);
            $last  = self::localDate($raw['event']['end_datetime'] ?? null);
            $daily = [];
            $n = 0;
            foreach ($dayRows as $d) {
                $outside = $first && $last && ($d['date'] < $first || $d['date'] > $last);
                $d['day'] = $outside ? null : ++$n;
                $d['outside_event_dates'] = $outside;
                $d['session_count'] = count($d['sessions']);
                $d['attended'] = count($d['people']);
                unset($d['people']);
                $daily[] = $d;
            }
            foreach ($perSession as &$row) {
                foreach ($daily as $d) {
                    if ($d['date'] === ($row['date'] ?? null)) {
                        $row['day'] = $d['day'];
                        $row['outside_event_dates'] = $d['outside_event_dates'];
                    }
                }
            }
            unset($row);

            $attendedKeys       = array_keys($attendedKeys);
            $registeredAttended = array_values(array_intersect($registeredKeys, $attendedKeys));

            $attendance = [
                'applicable'        => true,
                'session_count'     => count($sessions),
                // Attendance RECORDS by recorded status, across all sessions. A
                // person at two sessions contributes two records.
                'records_by_status' => $byStatus,
                'record_count'      => array_sum($byStatus),
                // DISTINCT PEOPLE with a qualifying record IN AT LEAST ONE
                // SESSION: the "Attended" figure - the same rule as the
                // certificate (CertificateService::hasQualifyingAttendance).
                // On a multi-session event it can exceed any single session's
                // "Checked In" count: someone missing day 1 but present on
                // day 2 attended the event.
                'attended'          => count($attendedKeys),
                'attended_basis'    => 'distinct participants with a Present or Late record in at least one session',
                'attended_every_session' => $everySession,
                'sessions'          => array_values($perSession),
                // One entry per local date sessions were held on; see above.
                'daily'             => $daily,
            ];

            // THE RATE ONLY EXISTS WHERE THERE IS A DENOMINATOR.
            //
            // It is "registered participants who attended / registered
            // participants" - bounded 0-100 and meaningful. Without a
            // registration list there is nothing honest to divide by, so the
            // rate is reported as not applicable rather than invented.
            if ($registration['applicable'] && $registration['registered'] > 0) {
                $attendance['registered_attended']       = count($registeredAttended);
                $attendance['registered_without_record'] = $registration['registered'] - count($registeredAttended);
                // People who attended WITHOUT an active registration (walk-ins
                // recorded by the organizer, a cancelled registration). They
                // are in "Attended" but not in the rate's numerator, which is
                // why Attended can exceed Registered while the rate stays
                // at or below 100%.
                $attendance['attended_without_registration'] = count($attendedKeys) - count($registeredAttended);
                $attendance['attendance_rate']           = round(count($registeredAttended) / $registration['registered'] * 100, 1);
                $attendance['attendance_rate_basis']     = 'registered participants with a Present or Late record, out of all registered participants';
            } else {
                $attendance['attendance_rate'] = null;
                $attendance['attendance_rate_reason'] = $registration['applicable']
                    ? 'No one registered, so there is no attendance rate.'
                    : 'Registration was not required, so there is no registered total to compare against.';
            }
        }

        // ---- Survey -------------------------------------------------------
        $surveyRuns = $raw['surveys'] ?? [];
        if (! ($raw['surveys_enabled'] ?? false)) {
            $survey = ['applicable' => false, 'reason' => 'Surveys were not enabled for this event.'];
        } elseif (count($surveyRuns) === 0) {
            $survey = ['applicable' => false, 'reason' => 'No evaluation survey was opened for this event.'];
        } else {
            $responses = 0;
            $questions = [];
            $runs = [];
            foreach ($surveyRuns as $run) {
                $res = $run['results'] ?? [];
                $responses += (int) ($res['submission_count'] ?? 0);
                $runs[] = ['survey_id' => $run['survey_id'] ?? ($res['survey_id'] ?? null), 'title' => $run['title'] ?? null,
                           'status' => $run['status'] ?? null, 'response_count' => (int) ($res['submission_count'] ?? 0)];
                foreach ($res['questions'] ?? [] as $q) {
                    $entry = [
                        'survey_id'      => $run['survey_id'] ?? ($res['survey_id'] ?? null),
                        'survey'         => $run['title'] ?? null,
                        'question_id'    => $q['question_id'] ?? null,
                        'question'       => $q['question_text'],
                        'type'           => $q['question_type'],
                        'category'       => $q['category'] ?? null,
                        'response_count' => (int) ($q['response_count'] ?? 0),
                    ];
                    if ($q['question_type'] === 'Rating') {
                        $entry['average']      = $q['average'] ?? null;
                        $entry['scale']        = $q['rating_scale'] ?? null;
                        $entry['distribution'] = self::plainArray($q['distribution'] ?? []);
                    } elseif ($q['question_type'] === 'MultipleChoice') {
                        $entry['options'] = array_map(fn ($o) => [
                            'option' => $o['option_text'], 'count' => (int) $o['count'],
                        ], self::plainArray($q['options'] ?? []));
                    } else {
                        // FREE TEXT IS COUNTED, NOT COPIED. Written answers may
                        // name people or carry personal detail; the report and
                        // the text sent to Gemini carry only how many there were.
                        // Organizers read the answers on the survey results
                        // screen, under the survey's own anonymity rules.
                        $entry['text_response_count'] = count(self::plainArray($q['responses'] ?? []));
                    }
                    $questions[] = $entry;
                }
            }

            $survey = [
                'applicable'     => true,
                'survey_count'   => count($surveyRuns),
                'surveys'        => $runs,
                'response_count' => $responses,
                'overall_rating' => $raw['rating'] ?? null,
                'questions'      => $questions,
            ];
            if ($responses === 0) {
                $survey['note'] = 'The survey was opened but received no responses.';
            }
        }

        return [
            'schema'       => self::SCHEMA,
            'generated_at' => date('c'),
            'event'        => $raw['event'] ?? [],
            'registration' => $registration,
            'attendance'   => $attendance,
            'survey'       => $survey,
            'certificate'  => ($raw['certificate'] ?? null) === null
                ? ['applicable' => false, 'reason' => 'Certificates were not enabled for this event.']
                : ['applicable' => true, 'requirements' => $raw['certificate']],
        ];
    }

    /**
     * WHAT CHANGED BETWEEN A SAVED SNAPSHOT AND THE LIVE ONE, as the report
     * states it.
     *
     * Compares reportProjection() of both - every figure the report page, the
     * PDF and the Gemini narrative can state, event-wide AND per day, per
     * session, per survey and per question - so a narrative is stale when a
     * Day 1 / Day 2 split moves under unchanged totals, or when one question's
     * average moves under an unchanged response count and overall rating.
     *
     * Each finding names exactly what moved: {metric, scope, label, saved, live}.
     * A day, session, survey or question that appeared or disappeared is ONE
     * finding, not one per field. Volatile values (generated_at) are not part of
     * the projection, so an unchanged report never reads as stale.
     *
     * Versions saved before schema 2 carry no session/question ids and fewer
     * fields: they are compared by name/position, on the fields they recorded.
     */
    public static function changedFigures(?array $saved, array $live): array
    {
        if (! $saved) return [];
        $legacy = (int) ($saved['schema'] ?? 1) < 2;
        $old = self::reportProjection($saved, $legacy);
        $new = self::reportProjection($live, $legacy);

        $out = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $o = $old[$key] ?? null;
            $n = $new[$key] ?? null;
            if ($o === null && $n !== null) {
                // A kind of entity the old snapshot never recorded (no per-day
                // figures before they existed) is not a change in the data.
                if ($legacy && ! self::kindPresent($old, $n['kind'])) continue;
                $out[] = ['metric' => $key, 'scope' => $n['kind'], 'label' => $n['label'],
                          'saved' => 'not in the saved figures', 'live' => 'added'];
                continue;
            }
            if ($n === null) {
                $out[] = ['metric' => $key, 'scope' => $o['kind'], 'label' => $o['label'],
                          'saved' => 'present', 'live' => 'no longer in the figures'];
                continue;
            }
            $fields = $legacy ? array_keys($o['fields']) : array_unique(array_merge(array_keys($o['fields']), array_keys($n['fields'])));
            foreach ($fields as $f) {
                $a = $o['fields'][$f]['value'] ?? null;
                $b = $n['fields'][$f]['value'] ?? null;
                if ($a === $b) continue;
                $label = $n['fields'][$f]['label'] ?? $o['fields'][$f]['label'];
                $out[] = ['metric' => $key === 'event' ? $f : "{$key}.{$f}", 'scope' => $n['kind'],
                          'label' => $key === 'event' ? $label : "{$n['label']} — {$label}",
                          'saved' => self::shown($a), 'live' => self::shown($b)];
            }
        }
        return $out;
    }

    /**
     * THE REPORT'S FACTUAL CONTENT, normalised: entityKey => {kind, label, fields}.
     *
     *   event                 event identity, recorded dates, session schedule,
     *                         registration, rate and its basis, event-wide attendance
     *   day:<Y-m-d>           that date's sessions, records by status, records, attendees
     *   session:<id>          name, date, times, records by status, records, attendees
     *   survey                applicability, counts, overall rating
     *   survey:<id>           each survey run: title, submitted responses
     *   question:<id>         text, type, responses, average, scale,
     *                         distribution, option counts, written-answer count
     *
     * Values are normalised (numbers to two decimals, booleans to yes/no) and a
     * field the snapshot did not record is omitted rather than invented.
     */
    public static function reportProjection(array $a, bool $legacy = false): array
    {
        $e   = $a['event'] ?? [];
        $reg = $a['registration'] ?? [];
        $att = $a['attendance'] ?? [];
        $sv  = $a['survey'] ?? [];
        $out = [];
        $fields = function (array $source, array $map): array {
            $f = [];
            foreach ($map as $path => $label) {
                if (! \Illuminate\Support\Arr::has($source, $path)) continue;
                $f[$path] = ['label' => $label, 'value' => self::norm(data_get($source, $path))];
            }
            return $f;
        };

        $out['event'] = ['kind' => 'event', 'label' => 'Event', 'fields' => $fields([
            'event' => $e, 'registration' => $reg, 'attendance' => array_diff_key($att, ['sessions' => 1, 'daily' => 1]),
        ], [
            'event.title' => 'Event title', 'event.category' => 'Category', 'event.event_mode' => 'Mode', 'event.venue' => 'Venue',
            'event.date_label' => 'Recorded event dates', 'event.start_datetime' => 'Recorded start', 'event.end_datetime' => 'Recorded end',
            'event.schedule.session_date_label' => 'Session dates', 'event.schedule.session_days' => 'Days with sessions',
            'event.schedule.outside_event_dates' => 'Sessions outside the recorded dates',
            'registration.applicable' => 'Registration applies', 'registration.registered' => 'Registered participants',
            'attendance.applicable' => 'Attendance applies', 'attendance.reason' => 'Attendance not applicable because',
            'attendance.session_count' => 'Sessions', 'attendance.attended' => 'Attended',
            'attendance.registered_attended' => 'Registered and attended',
            'attendance.attended_without_registration' => 'Attended without registration',
            'attendance.registered_without_record' => 'Registered without attendance',
            'attendance.attended_every_session' => 'Attended every session',
            'attendance.attendance_rate' => 'Attendance rate (%)', 'attendance.attendance_rate_basis' => 'Attendance-rate basis',
            'attendance.attendance_rate_reason' => 'No attendance rate because',
            'attendance.record_count' => 'Attendance records',
            'attendance.records_by_status.Present' => 'Present records', 'attendance.records_by_status.Late' => 'Late records',
            'attendance.records_by_status.Absent' => 'Absent records', 'attendance.records_by_status.Excused' => 'Excused records',
        ])];

        if ($att['applicable'] ?? false) {
            $statuses = ['Present' => 'Present records', 'Late' => 'Late records', 'Absent' => 'Absent records', 'Excused' => 'Excused records'];
            foreach ($att['daily'] ?? [] as $d) {
                $dayName = ($d['day'] ?? null) !== null ? "Day {$d['day']} ({$d['date_label']})"
                                                         : "{$d['date_label']} (outside the recorded event dates)";
                $out['day:' . $d['date']] = ['kind' => 'day', 'label' => $dayName, 'fields' =>
                    $fields(['d' => $d + ['session_names' => implode(', ', $d['sessions'] ?? [])]], [
                        'd.session_names' => 'Sessions', 'd.session_count' => 'Number of sessions',
                        'd.records_by_status.Present' => 'Present records', 'd.records_by_status.Late' => 'Late records',
                        'd.records_by_status.Absent' => 'Absent records', 'd.records_by_status.Excused' => 'Excused records',
                        'd.record_count' => 'Attendance records', 'd.attended' => 'Distinct attendees'])];
            }
            foreach ($att['sessions'] ?? [] as $i => $row) {
                $key = (! $legacy && isset($row['session_id'])) ? 'session:' . $row['session_id'] : 'session:' . $row['session_name'];
                $when = ! empty($row['date']) ? ' (' . self::dayLabelFor($row['date']) . ')' : '';
                $out[$key] = ['kind' => 'session', 'label' => "Session \"{$row['session_name']}\"{$when}", 'fields' =>
                    $fields(['s' => $row], ['s.session_name' => 'Name', 's.date' => 'Date', 's.start_time' => 'Start time',
                        's.end_time' => 'End time'] + array_combine(array_map(fn ($k) => "s.{$k}", array_keys($statuses)), $statuses)
                        + ['s.total' => 'Attendance records', 's.attended' => 'Distinct attendees'])];
            }
        }

        $out['survey'] = ['kind' => 'survey', 'label' => 'Survey', 'fields' => $fields(['survey' => $sv], [
            'survey.applicable' => 'Survey applies', 'survey.reason' => 'Survey not applicable because',
            'survey.survey_count' => 'Surveys', 'survey.response_count' => 'Submitted responses',
            'survey.overall_rating.average' => 'Overall rating average', 'survey.overall_rating.scale' => 'Overall rating scale',
            'survey.overall_rating.label' => 'Overall rating', 'survey.overall_rating.response_count' => 'Rating answers',
            'survey.overall_rating.normalised' => 'Overall rating normalised to 5',
        ])];
        if ($sv['applicable'] ?? false) {
            foreach ($sv['surveys'] ?? [] as $run) {
                if (! isset($run['survey_id'])) continue;
                $out['survey:' . $run['survey_id']] = ['kind' => 'survey_run', 'label' => "Survey \"{$run['title']}\"",
                    'fields' => $fields(['r' => $run], ['r.title' => 'Title', 'r.response_count' => 'Submitted responses'])];
            }
            foreach ($sv['questions'] ?? [] as $i => $q) {
                $key = (! $legacy && isset($q['question_id'])) ? 'question:' . $q['question_id']
                     : 'question:' . $i . '|' . $q['question'];      // older versions: position and wording
                $map = ['q.question' => 'Question', 'q.type' => 'Type', 'q.category' => 'Category',
                        'q.response_count' => 'Responses', 'q.average' => 'Average', 'q.scale' => 'Scale',
                        'q.text_response_count' => 'Written answers'];
                $src = ['q' => $q];
                foreach (self::plainArray($q['distribution'] ?? []) as $value => $count) {
                    $src['q']["dist_{$value}"] = $count;
                    $map["q.dist_{$value}"] = "Answers of {$value}";
                }
                foreach ($q['options'] ?? [] as $opt) {
                    $src['q']['opt_' . md5($opt['option'])] = $opt['count'];
                    $map['q.opt_' . md5($opt['option'])] = "Option \"{$opt['option']}\"";
                }
                $out[$key] = ['kind' => 'question', 'label' => "Question \"" . mb_strimwidth($q['question'], 0, 80, '…') . '"'
                    . (! empty($q['survey']) ? " (survey \"{$q['survey']}\")" : ''), 'fields' => $fields($src, $map)];
            }
        }
        return $out;
    }

    private static function norm($v)
    {
        if (is_bool($v)) return $v ? 'yes' : 'no';
        if (is_int($v) || is_float($v)) return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        if (is_array($v)) return json_encode($v);
        return $v === null ? null : (string) $v;
    }

    /** Back to a number for display where the value is numeric. */
    private static function shown($v)
    {
        if ($v === null) return null;
        return is_numeric($v) ? $v + 0 : $v;
    }

    private static function kindPresent(array $projection, string $kind): bool
    {
        foreach ($projection as $p) if ($p['kind'] === $kind) return true;
        return false;
    }

    private static function dayLabelFor(string $date): string
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $date)->format('M j, Y');
    }

    /**
     * Average of every Rating answer across the event's surveys.
     *
     * Moved here unchanged from ReportController so the Event Activity listing
     * and the event report compute the rating the same way.
     *
     * SCALES ARE NEVER SILENTLY CONVERTED: one scale is reported natively; a
     * genuine mix of 1-5 and 1-10 is normalised to 5 and says so.
     */
    public function ratingSummary(Event $e): ?array
    {
        // Only answers to a question OF THE SAME SURVEY: an answer row naming
        // another survey's question can never move this event's rating.
        $surveyIds = $e->surveys()->pluck('survey_id');
        if ($surveyIds->isEmpty()) return null;

        $answers = SurveyAnswer::whereIn('survey_answers.survey_id', $surveyIds)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('survey_questions')
                ->whereColumn('survey_questions.question_id', 'survey_answers.question_id')
                ->whereColumn('survey_questions.survey_id', 'survey_answers.survey_id'))
            ->whereNotNull('rating_value')
            ->with('question:question_id,rating_scale,question_type')
            ->get();

        if ($answers->isEmpty()) return null;

        $scales = $answers->map(fn ($a) => $a->question?->rating_scale
                                        ?? config('eunify.default_rating_scale', 5))->unique();

        if ($scales->count() === 1) {
            $scale = (int) $scales->first();
            $avg   = round($answers->avg('rating_value'), 2);

            return [
                'average'        => $avg,
                'scale'          => $scale,
                'label'          => $avg . ' / ' . $scale,
                'response_count' => $answers->count(),
                'normalised'     => false,
                'mixed_scales'   => false,
            ];
        }

        $proportions = $answers->map(function ($a) {
            $scale = $a->question?->rating_scale ?? config('eunify.default_rating_scale', 5);
            return $scale > 0 ? $a->rating_value / $scale : null;
        })->filter();

        if ($proportions->isEmpty()) return null;

        $outOfFive = round($proportions->avg() * 5, 2);

        return [
            'average'        => $outOfFive,
            'scale'          => 5,
            'label'          => $outOfFive . ' / 5',
            'response_count' => $answers->count(),
            'normalised'     => true,
            'mixed_scales'   => true,
            'scales_present' => $scales->sort()->values()->all(),
        ];
    }

    /**
     * Session days versus the event's recorded dates, in the app timezone.
     *
     * session_dates     every local date a session runs on (inclusive)
     * session_date_label the same as a range label, e.g. "Aug 19-20, 2026"
     * outside_event_dates true when a session falls on a day the event's own
     *                    start/end do not cover - the event record and its
     *                    sessions disagree, and the organizer should correct
     *                    the event dates. Nothing is changed automatically.
     */
    public static function schedule($event, $sessions): ?array
    {
        if (count($sessions) === 0) return null;
        $tz = config('app.timezone');
        $days = [];
        foreach ($sessions as $s) {
            $d = $s->session_start->copy()->setTimezone($tz)->startOfDay();
            $last = $s->session_end->copy()->setTimezone($tz)->startOfDay();
            for (; $d->lte($last); $d->addDay()) $days[$d->toDateString()] = true;
        }
        ksort($days);
        $dates = array_keys($days);
        $first = \Illuminate\Support\Carbon::parse(reset($dates), $tz);
        $lastD = \Illuminate\Support\Carbon::parse(end($dates), $tz);
        $evFirst = $event->start_datetime?->copy()->setTimezone($tz)->toDateString();
        $evLast  = $event->end_datetime?->copy()->setTimezone($tz)->toDateString();

        return [
            'session_dates'       => $dates,
            'session_days'        => count($dates),
            'session_date_label'  => self::dateLabel($first, $lastD),
            'outside_event_dates' => $evFirst && $evLast && (reset($dates) < $evFirst || end($dates) > $evLast),
        ];
    }

    /** "Sept 15-17, 2026" for a span; a single date otherwise. */
    public static function dateLabel($s, $t): ?string
    {
        if (! $s || ! $t) return null;
        if ($s->toDateString() === $t->toDateString()) return $s->format('M j, Y');
        if ($s->format('Y-m') === $t->format('Y-m')) return $s->format('M j') . '-' . $t->format('j, Y');
        return $s->format('M j') . ' - ' . $t->format('M j, Y');
    }

    /** Y-m-d of an ISO-8601 timestamp as written (snapshot() writes local time). */
    private static function localDate(?string $iso): ?string
    {
        return ($iso && preg_match('/^\d{4}-\d{2}-\d{2}/', $iso, $m)) ? $m[0] : null;
    }

    /** "Aug 19, 2026" for a Y-m-d date, without a clock or a timezone. */
    private static function labelFor(string $date): string
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $date)->format('M j, Y');
    }

    public static function participantKey($userId, $externalId): ?string
    {
        if ($userId) return 'u' . $userId;
        if ($externalId) return 'x' . $externalId;
        return null;
    }

    /** Collections and arrays alike, as a plain PHP array. */
    private static function plainArray($value): array
    {
        if (is_object($value) && method_exists($value, 'toArray')) return $value->toArray();
        return is_array($value) ? $value : [];
    }
}
