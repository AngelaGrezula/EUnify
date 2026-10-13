import { useState, useEffect, useRef, useCallback } from 'react'
import { useParams, useNavigate, useSearchParams } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { UploadCloud, AlertTriangle, Lock, ArrowLeft } from 'lucide-react'
import { events, config } from '../../api/endpoints'
import AttendanceModule from '../../components/AttendanceModule'
import CollaboratorsSection from '../../components/CollaboratorsSection'
import ParticipantAttendance from '../../components/ParticipantAttendance'
import EventLifecycleActions from '../../components/EventLifecycleActions'
import SurveyModule from '../../components/SurveyModule'
import CertificateModule from '../../components/CertificateModule'
import ParticipantCertificate from '../../components/ParticipantCertificate'
import EventReportWorkspace from '../../components/reports/EventReportWorkspace'
import ParticipantRegisterButton from '../../components/ParticipantRegisterButton'
import { EventStatusPill } from '../../components/EventCard'
import { eventStatusDisplay, isEventPast } from '../../lib/eventLifecycle'
import { errorMessage, errorDetails, errorCode } from '../../api/client'
import { useAuth } from '../../hooks/useAuth'
import { resolveEventPermissions } from '../../lib/eventPermissions'
import { useToast } from '../../components/Toast'
import { useConfirm } from '../../components/ConfirmDialog'

/**
 * Create / edit an event.
 *
 * TOP-LEVEL TABS (final, identical before and after creation):
 *
 *     Details | Flow | Attendance | Survey | Narrative Report
 *
 * DOCUMENTS ARE PART OF DETAILS - there is no separate Documents tab. The
 * Details tab carries event information, the poster, the document uploads,
 * collaborators, target participants, event options, registration settings
 * and event mode.
 *
 * NOTE ON BUDGET
 * --------------
 * An earlier mockup showed a "Budget Proposal" tab with a line-item builder
 * (Category / Item / Price / Grand Total). That was stale UI content and is
 * not a feature. Budget proposal creation, line items, calculation, totals,
 * locking, financial management, liquidation and financial auditing are all
 * OUT OF SCOPE. A budget-related file is simply one of the documents uploaded
 * in Details: EUnify stores it and never reads, parses or calculates from it.
 */
// THE FINAL TOP-LEVEL EVENT TABS. Exactly these five, before and after creation.
// There is no separate Documents tab - documents live inside Details.
// 'Narrative Report' is the event's own reporting workspace (Sprint 4):
// analytics, the Google Gemini draft, the organizer's editing and approval,
// and the PDF - all for THIS event. Staff only.
/**
 * Upload ceiling shown in the UI.
 *
 * Mirrors EUNIFY_MAX_UPLOAD_MB on the server (config/eunify.php). The server is
 * the authority; this only labels the control, so the two are kept together
 * deliberately rather than the number being written into copy in two places.
 */
const FALLBACK_MAX_UPLOAD_MB = Number(import.meta.env.VITE_MAX_UPLOAD_MB ?? 10)

const STAFF_TABS = ['Details', 'Flow', 'Attendance', 'Survey', 'Certificate', 'Narrative Report']
// H - participants never see Narrative Report, not even disabled.
const PARTICIPANT_TABS = ['Details', 'Flow', 'Attendance', 'Survey', 'Certificate']
const LOCKED_TABS = ['Details', 'Flow']

export default function EventForm() {
  const { id } = useParams()
  const isNew = !id
  const navigate = useNavigate()
  const [searchParams, setSearchParams] = useSearchParams()

  /**
   * The upload ceiling the SERVER will actually honour.
   *
   * Read from /config/upload-limits rather than assumed, because PHP's
   * upload_max_filesize can be lower than the application limit and advertising
   * the higher number is how an organizer ends up with an unexplained refusal.
   */
  const { data: uploadLimits } = useQuery({
    queryKey: ['upload-limits'],
    queryFn: async () => (await config.uploadLimits()).data.data,
    staleTime: 60 * 60 * 1000,
  })
  const maxUploadMb = uploadLimits?.max_mb ?? FALLBACK_MAX_UPLOAD_MB
  const { hasRole } = useAuth()
  const toast = useToast()
  const confirmDialog = useConfirm()
  // A participant opens the SAME screen in view mode. No duplicate event-view
  // architecture: every module simply renders its read-only / answer variant.
  const isStaff = hasRole('Organizer') || hasRole('Administrator')
  const qc = useQueryClient()

  // THE ACTIVE TAB LIVES IN THE URL, not in component state.
  //
  // ?tab= was already the deep-link mechanism (the events list links to
  // /events/12?tab=Attendance), but it was only READ once, on mount. Switching
  // tabs changed local state and left the URL at /events/12, so anything that
  // navigated away and came back - notably the QR screen's "Back to
  // attendance" - re-mounted this form with no tab param and fell back to
  // Details. Keeping the URL authoritative makes the tab part of the
  // navigation state it always claimed to be.
  const tabParam = searchParams.get('tab')
  const tab = STAFF_TABS.includes(tabParam) ? tabParam : 'Details'

  // replace: true - switching tabs is not a history entry of its own, so Back
  // still leaves the event rather than walking through every tab visited.
  const setTab = (next) => {
    const params = new URLSearchParams(searchParams)
    if (next === 'Details') params.delete('tab')
    else params.set('tab', next)
    setSearchParams(params, { replace: true })
  }
  const prefillDate = searchParams.get('date') || ''
  const [form, setForm]         = useState({
    title: '', description: '', category_id: '', event_mode: 'On-Ground',
    venue_id: '', venue_text: '', meeting_link: '', speakers: '',
    start_datetime: prefillDate, end_datetime: '', visibility_type: 'Internal',
    // #7 - a date clicked on the calendar arrives as ?date=YYYY-MM-DDTHH:mm
    enable_registration: false, registration_start: '', registration_end: '',
    participant_limit: '', allow_external_participants: false,
    enable_attendance: true, enable_surveys: true,
    department_ids: [], target_classification_ids: [],
  })
  const [conflicts, setConflicts] = useState(null)
  const [error, setError]         = useState(null)
  const [saved, setSaved]         = useState(null)
  const [savingNow, setSavingNow] = useState(false)
  /**
   * PUBLISH / CANCEL / PUT ON HOLD NO LONGER KEEP THEIR OWN CONFIRMATION STATE.
   *
   * They had three independent booleans, each rendering a full-width inline
   * panel beneath the action bar, so pressing two actions left two panels
   * stacked down the page with the form still live underneath. All three now go
   * through the shared confirm() modal, which holds ONE dialog at provider
   * level: two confirmations cannot coexist, and the newest replaces the
   * previous one (the superseded promise resolves false, so nothing is sent).
   */

  const { data: ref } = useQuery({
    queryKey: ['event-reference'],
    queryFn: async () => (await events.reference()).data.data,
  })

  const { data: existing } = useQuery({
    queryKey: ['event', id],
    queryFn: async () => (await events.get(id)).data.data,
    enabled: !isNew,
  })

  useEffect(() => {
    if (existing) {
      setForm((f) => ({ ...f, ...existing,
        // #5 - read the IDs directly; 'category' and 'venue' are display values.
        category_id: existing.category_id ?? f.category_id,
        venue_id: existing.venue_id ?? '',
        start_datetime: existing.start_datetime?.slice(0, 16) ?? '',
        end_datetime: existing.end_datetime?.slice(0, 16) ?? '',
        registration_start: existing.registration_start?.slice(0, 16) ?? '',
        registration_end: existing.registration_end?.slice(0, 16) ?? '',
        // The API returns names; map them back to ids for the pickers.
        target_classification_ids: existing.target_classification_id_list ?? f.target_classification_ids,
        department_ids: existing.department_id_list ?? f.department_ids,
      }))
      setSaved(existing)
    }
  }, [existing])

  // WHO MAY DO WHAT. One pure resolver, in ../../lib/eventPermissions, so the
  // rules can be tested on their own. Administrator behaviour is unchanged;
  // the main organizer now holds the same lifecycle authority on their own
  // event, INCLUDING while creating it - ownership used to be readable only
  // from a saved event, so an Organizer creating one got a lone SAVE CHANGES.
  // A collaborator still gets only what the owner granted them.
  const {
    pendingCollaborator, canEditDetails, isEventStaff,
    canManageAttend, canManageSurvey,
    canManageLifecycle, canManageCollaborators,
    readOnly, flowReadOnly, surveyReadOnly, attendReadOnly,
  } = resolveEventPermissions({
    saved,
    isNew,
    isAdmin: hasRole('Administrator'),
    isStaff,
  })

  // A4 - banner text/colour derived from the existing status only. No new status.
  const statusBanner = (() => {
    switch (saved?.event_status) {
      case 'Ongoing':
        // A PARTICIPANT IS NOT TOLD AN EVENT IS LIVE AFTER IT HAS ENDED. The
        // stored status lags the clock; the card they came from already treats
        // an event past its end time as over. Staff still see the stored
        // status, because completing the event is theirs to do.
        if (!isEventStaff && !eventStatusDisplay(saved).live) return null
        return { text: 'LIVE EVENT IN PROGRESS — this form is read-only.',
                 cls: 'bg-green-50 border-green-200 text-green-800', dot: 'bg-green-600' }
      case 'Cancelled':
        return { text: 'CANCELLED — this event was cancelled and is read-only.',
                 cls: 'bg-red-50 border-red-200 text-red-800', dot: 'bg-red-600' }
      case 'On-Hold':
        return { text: 'ON-HOLD — this event is paused. It is editable.',
                 cls: 'bg-amber-50 border-amber-300 text-amber-900', dot: 'bg-amber-500' }
      case 'Completed':
        return { text: 'COMPLETED — this event has finished and is read-only.',
                 cls: 'bg-gray-100 border-gray-300 text-gray-700', dot: 'bg-gray-500' }
      case 'Archived':
        return { text: 'ARCHIVED — read-only.',
                 cls: 'bg-gray-100 border-gray-300 text-gray-700', dot: 'bg-gray-500' }
      default:
        return null   // Draft / Published show no banner
    }
  })()

  // A5 - uploads only while the event is genuinely editable by staff.
  const canUpload = isEventStaff && !readOnly

  const set = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  /**
   * Changing the mode clears the location fields that mode hides.
   *
   * A hidden field must not keep a stale value: an Online event carrying a
   * left-over venue_id would still be conflict-checked against that room, and
   * an On-Ground event would keep a meeting link nobody can see or remove.
   * Clearing on switch is also what stops a hidden field from tripping the
   * backend's mode-conditional validation.
   */
  const setMode = (mode) => setForm((f) => ({
    ...f,
    event_mode:   mode,
    venue_id:     mode === 'Online'    ? '' : f.venue_id,
    venue_text:   mode === 'Online'    ? '' : f.venue_text,
    meeting_link: mode === 'On-Ground' ? '' : f.meeting_link,
  }))

  // Mirrors the database CHECK (registration_end >= registration_start) and keeps
  // the window inside the event, so the organizer sees the problem before the API
  // rejects it.
  const regWindowError = (() => {
    if (!form.enable_registration) return null
    const { registration_start: rs, registration_end: re, end_datetime: ed } = form
    if (rs && re && re < rs) return 'Registration must close on or after it opens.'
    if (re && ed && re > ed) return 'Registration must close on or before the event ends.'
    if (rs && ed && rs > ed) return 'Registration cannot open after the event ends.'
    return null
  })()

  /** Warn on save. The hard block happens at publish. */
  const runConflictCheck = async () => {
    if (!form.venue_id || !form.start_datetime || !form.end_datetime) return
    const { data } = await events.conflicts({
      venue_id: form.venue_id,
      start_datetime: form.start_datetime,
      end_datetime: form.end_datetime,
      exclude_event_id: id || undefined,
    })
    setConflicts(data.data)
  }

  /**
   * Save the event.
   *
   * Confirmed first through the shared centred dialog, then verified with the
   * shared banner. `savingNow` blocks a second request, so a double-click can
   * never create two events or fire two updates.
   */
  const save = async () => {
    setError(null)
    if (regWindowError) { setError(regWindowError); return false }
    if (savingNow) return false

    const published = saved?.event_status === 'Published'
    const ok = await confirmDialog(
      isNew
        ? { title: 'Create this event?',
            message: 'It will be saved as a draft. Nothing is visible to participants until you publish it.',
            confirmLabel: 'Create event' }
        : published
          ? { title: 'Save changes to this published event?',
              message: 'Participants already see this event, so your changes take effect for them immediately.',
              confirmLabel: 'Save changes' }
          : { title: 'Save this draft?',
              message: 'Your changes are stored. The event stays a draft until you publish it.',
              confirmLabel: 'Save draft' }
    )
    if (!ok) return false                            // Cancel: no request at all

    setSavingNow(true)
    try {
      const payload = {
        ...form,
        participant_limit:  form.participant_limit || null,
        registration_start: form.registration_start || null,
        registration_end:   form.registration_end || null,
      }
      const { data } = isNew
        ? await events.create(payload)
        : await events.update(id, payload)

      // Keep any attachments the response omits, so a save never blanks Documents.
      setSaved((prev) => ({ ...data.data,
        attachments: data.data.attachments ?? prev?.attachments ?? [] }))
      setConflicts(data.meta?.conflicts ?? null)
      qc.invalidateQueries({ queryKey: ['events'] })

      toast.success(isNew ? 'Event created successfully.'
                          : published ? 'Event saved successfully.'
                                      : 'Draft saved successfully.')

      if (isNew) navigate(`/events/${data.data.event_id}`, { replace: true })
      return true
    } catch (e) {
      setError(errorMessage(e))
      toast.error(errorMessage(e))                   // never a success banner on failure
      return false
    } finally { setSavingNow(false) }
  }

  /**
   * Publish, behind the shared modal. The request, the authorization and the
   * success / conflict handling below are exactly as they were - only the
   * confirmation moved from an inline panel into the centred dialog.
   */
  const publish = async () => {
    const ok = await confirmDialog({
      title: 'Publish this event?',
      message: 'It becomes visible to its target audience, the venue is booked for its '
             + 'time slot, and notifications are sent.',
      confirmLabel: 'Publish event',
    })
    if (!ok) return                       // dismissed: no request is sent

    setError(null)
    if (savingNow) return
    setSavingNow(true)
    try {
      await events.publish(saved?.event_id ?? id)
      qc.invalidateQueries({ queryKey: ['events'] })
      toast.success('Event published.')
      navigate('/events')
    } catch (e) {
      // A real conflict blocks publication and names the clashing events.
      if (errorCode(e) === 'SCHEDULE_CONFLICT') {
        setConflicts({ checked: true, has_conflict: true, conflicts: errorDetails(e) })
      }
      setError(errorMessage(e))
      // Release the in-flight flag. Without this a refused publish - a schedule
      // conflict is the usual one - left SAVE DRAFT disabled for the rest of
      // the page's life, so the organizer could not fix and re-save.
      setSavingNow(false)
    }
  }

  /**
   * Cancel a published event, and put one on hold.
   *
   * Both still use the EXISTING POST /events/{id}/status endpoint with the
   * EXISTING statuses, and report through the existing toast. Only the
   * confirmation changed: a centred modal instead of an inline panel. The
   * dismiss button reads "Keep event", so the two choices cannot be misread as
   * "Cancel / Cancel".
   */
  const setStatus = async (next, dialog, successMessage) => {
    const ok = await confirmDialog(dialog)
    if (!ok) return                       // dismissed: no request is sent
    try {
      const { data } = await events.status(saved.event_id, next)
      setSaved(data.data)
      toast.success(successMessage)
      qc.invalidateQueries({ queryKey: ['events'] })
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
  }

  const cancelEvent = () => setStatus('Cancelled', {
    title: 'Cancel this event?',
    message: 'Participants will see it as Cancelled. This cannot be reversed. '
           + 'Registrations and attendance already recorded are kept.',
    confirmLabel: 'Cancel event',
    cancelLabel: 'Keep event',
    destructive: true,
  }, 'Event cancelled.')

  const putOnHold = () => setStatus('On-Hold', {
    title: 'Put this event on hold?',
    message: 'It stops appearing as an active event until you resume it.',
    confirmLabel: 'Put on hold',
    cancelLabel: 'Keep it active',
  }, 'Event put on hold.')

  /**
   * #2 - documents and collaborators need an event_id. Rather than telling the
   * user to press Save Draft first, persist the draft automatically the first
   * time one of those actions needs an id.
   *
   * Guards against duplicates: if an id already exists it is returned as-is,
   * and `savingRef` collapses concurrent calls so a fast double-click cannot
   * create two events. All entered form values are carried into the draft.
   */
  /**
   * ONE SAVE FOR THE WHOLE EVENT.
   *
   * Modules register a committer for whatever edit is still open inside them,
   * so the footer's single SAVE CHANGES persists a collaborator's work no
   * matter which tab they are on. Each module registers only when the viewer
   * actually holds its permission, so this grants nothing: a survey-only
   * collaborator contributes a survey committer and nothing else.
   *
   * Module-specific actions (Add Question, Open/Close Survey, session
   * controls) are unaffected and still act immediately.
   */
  const moduleSavers = useRef(new Map())
  const registerSave = useCallback((key, fn) => {
    if (fn) moduleSavers.current.set(key, fn)
    else moduleSavers.current.delete(key)
  }, [])

  const saveChanges = async () => {
    // Event details go through the EXISTING save(), untouched - so the owner
    // and administrator keep their confirmation dialog and their wording.
    if (canEditDetails) {
      const ok = await save()
      if (!ok) return
    }

    let moduleChanged = false
    for (const commit of [...moduleSavers.current.values()]) {
      if (await commit() === true) moduleChanged = true
    }

    // save() already reported success in its own words, so only confirm here
    // when the footer was the sole thing that saved.
    if (!canEditDetails) toast.success('Changes saved successfully.')
    else if (moduleChanged) toast.success('Changes saved successfully.')
  }

  const savingRef = useRef(null)

  const ensureSaved = async () => {
    if (saved?.event_id) return saved.event_id
    if (savingRef.current) return savingRef.current      // a save is already in flight

    if (!form.title || !form.category_id || !form.start_datetime || !form.end_datetime) {
      setError('Add a title, category, and start/end time first — then documents and collaborators can be attached.')
      return null
    }

    savingRef.current = (async () => {
      const payload = {
        ...form,
        participant_limit:  form.participant_limit || null,
        registration_start: form.registration_start || null,
        registration_end:   form.registration_end || null,
      }
      const { data } = await events.create(payload)
      setSaved(data.data)
      qc.invalidateQueries({ queryKey: ['events'] })
      navigate(`/events/${data.data.event_id}`, { replace: true })
      return data.data.event_id
    })()

    try { return await savingRef.current }
    catch (e) { setError(errorMessage(e)); return null }
    finally { savingRef.current = null }
  }

  const removeAttachment = async (attachmentId) => {
    setError(null)
    const file = saved?.attachments?.find((a) => a.attachment_id === attachmentId)
    const ok = await confirmDialog({
      title: 'Delete this document?',
      message: `"${file?.original_filename ?? 'This file'}" will be removed from the event. This cannot be undone.`,
      confirmLabel: 'Delete document', destructive: true,
    })
    if (!ok) return
    try {
      await events.deleteAttachment(attachmentId)
      qc.invalidateQueries({ queryKey: ['event', id] })
      setSaved((s) => s && ({ ...s,
        attachments: s.attachments?.filter((a) => a.attachment_id !== attachmentId) }))
      toast.success('Document deleted.')
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
  }

  const upload = async (file, purpose) => {
    setError(null)
    const eventId = await ensureSaved()      // #2 - no manual Save Draft needed
    if (!eventId) return
    try {
      const { data } = await events.upload(eventId, file, purpose)
      // R/K - MULTIPLE files may share a purpose: several posters, several
      // documents. Uploading appends; it never silently discards what is
      // already there. De-duplicated by attachment_id so a repeated save
      // cannot create a phantom copy in local state.
      setSaved((s) => {
        if (!s) return s
        const next = [...(s.attachments ?? []), data.data]
        const seen = new Set()
        return { ...s, attachments: next.filter((a) =>
          !seen.has(a.attachment_id) && seen.add(a.attachment_id)) }
      })
      toast.success('File uploaded.')
      qc.invalidateQueries({ queryKey: ['event', eventId] })
    } catch (e) { setError(errorMessage(e)) }
  }

  return (
    <div>
      {/* THE PARTICIPANT HEADER IS THE GUEST HEADER.
          Same maroon back link with the same icon, the same title row carrying
          the status and mode pills on the right, and the same category
          subtitle. The staff header is untouched: an organizer is working on a
          form, not reading an event, and its wording says so. */}
      {/* WAIT BEFORE CHOOSING A LAYOUT.
          Which header belongs here depends on the viewer's relationship to
          THIS event - owner, collaborator, or neither - and that arrives with
          the event. Committing before it loads means picking a layout from the
          viewer's global role, which is the very thing that put the staff form
          in front of unrelated organizers. Rendering nothing for the moment it
          takes to load is honest, and avoids flashing either layout. */}
      {!isNew && !saved ? (
        <div className="h-24" aria-busy="true" />
      ) : !isEventStaff ? (
        <>
          <button onClick={() => navigate('/events')}
                  className="flex items-center gap-2 text-sm text-maroon hover:underline mb-4">
            <ArrowLeft size={15}/> Back to events
          </button>

          <div className="flex items-start justify-between gap-4 mb-1">
            <h1 className="text-3xl font-bold text-maroon">{saved?.title ?? 'Event'}</h1>
            <div className="flex flex-col items-end gap-1.5 shrink-0">
              {/* Participant header: the shared lifecycle, so it agrees with
                  the card that led here. The staff header below is unchanged. */}
              <EventStatusPill event={saved} effective />
              {saved?.event_mode && (
                <span className="eu-pill bg-gray-50 text-gray-600 border">
                  {saved.event_mode === 'On-Ground' ? '● ON-GROUND'
                    : saved.event_mode === 'Online' ? '● ONLINE' : '● HYBRID'}
                </span>
              )}
            </div>
          </div>
          <p className="text-gray-500 mb-6">{saved?.category ?? 'Uncategorised'}</p>
        </>
      ) : (
        <>
          <button onClick={() => navigate('/events')} className="text-sm text-gray-500 hover:text-maroon mb-2">
            ← Back to Events
          </button>
          <h1 className="text-3xl font-bold text-maroon mb-1">
            {isNew ? 'Create New Event' : `Event Form: ${saved?.title ?? ''}`}
          </h1>
        </>
      )}

      {/* F - visible on the calendar, but not theirs to take part in. */}
      {!isEventStaff && saved && saved.can_participate === false && (
        <div className="mb-4 p-4 rounded-lg bg-gray-100 border border-gray-300">
          <p className="text-sm font-semibold text-gray-800 mb-1">🔒 This event is not open to you</p>
          <p className="text-xs text-gray-600">
            It appears on the calendar for awareness, but it is intended for a
            different group. You cannot register, check in, or answer its survey.
          </p>
        </div>
      )}

      {pendingCollaborator && (
        <div className="mb-4 p-4 rounded-lg bg-amber-50 border border-amber-300">
          <p className="text-sm font-semibold text-amber-900 mb-1">
            You have been invited to collaborate on this event.
          </p>
          <p className="text-xs text-amber-800 mb-3">
            You can look through it, but it stays read-only until you accept.
            Accept or decline from <b>Events &rarr; Collaborations</b>.
          </p>
          <button className="eu-btn-ghost text-xs" onClick={() => navigate('/events?tab=collaborations')}>
            Go to Collaborations
          </button>
        </div>
      )}

      {/* A4 - the banner reflects the ACTUAL status. Only a genuinely Ongoing
          event shows the live banner; Draft/Published/Upcoming show none. */}
      {statusBanner && (
        <div className={`mb-4 p-3 rounded-lg border text-sm flex items-center gap-2 ${statusBanner.cls}`}>
          <span className={`w-2 h-2 rounded-full ${statusBanner.dot}`} />
          {statusBanner.text}
        </div>
      )}

      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {conflicts?.has_conflict && (
        <div className="mb-4 p-4 rounded-lg bg-amber-50 border border-amber-300">
          <div className="flex items-center gap-2 text-amber-900 font-semibold mb-2">
            <AlertTriangle size={16}/> Schedule conflict in this venue
          </div>
          {conflicts.conflicts?.map((c) => (
            <div key={c.event_id} className="text-sm text-amber-900">
              • <b>{c.title}</b> — {new Date(c.start_datetime).toLocaleString()} ({c.organizer_name})
            </div>
          ))}
          <p className="text-xs text-amber-800 mt-2">Change the time or venue before publishing.</p>
        </div>
      )}
      {conflicts && conflicts.checked === false && (
        <div className="mb-4 p-3 rounded-lg bg-gray-50 border text-xs text-gray-600">{conflicts.note}</div>
      )}

      <div className="eu-card">
        <div className="flex border-b">
          {(isEventStaff ? STAFF_TABS : (saved?.can_participate === false ? LOCKED_TABS : PARTICIPANT_TABS)).map((t) => {
            // The report belongs to a saved event; before that there is nothing
            // to report on. It is no longer a locked placeholder.
            const locked = t === 'Narrative Report' && !saved?.event_id
            return (
              <button key={t} disabled={locked} onClick={() => !locked && setTab(t)}
                className={`px-6 py-4 text-sm font-semibold flex items-center gap-2 ${
                  locked ? 'text-gray-300 cursor-not-allowed'
                  : tab === t ? 'text-maroon border-b-2 border-maroon' : 'text-gray-500 hover:text-gray-700'}`}>
                {locked && <Lock size={13}/>}{t}
              </button>
            )
          })}
        </div>

        <div className="p-8">
          {tab === 'Details' && !isEventStaff && <ParticipantDetails event={saved} />}

          {tab === 'Details' && isEventStaff && (
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-8">
              <div className="space-y-4">
                <div><label className="eu-label">Event Title</label>
                  <input className="eu-input" disabled={readOnly} value={form.title}
                         onChange={(e) => set('title', e.target.value)} placeholder="Enter event title"/></div>

                <div><label className="eu-label">Description</label>
                  <textarea className="eu-input" rows={3} disabled={readOnly} value={form.description}
                            onChange={(e) => set('description', e.target.value)}/></div>

                <div className="grid grid-cols-2 gap-4">
                  <div><label className="eu-label">Starts</label>
                    <input type="datetime-local" className="eu-input" disabled={readOnly}
                           value={form.start_datetime} onChange={(e) => set('start_datetime', e.target.value)}
                           onBlur={runConflictCheck}/></div>
                  <div><label className="eu-label">Ends</label>
                    <input type="datetime-local" className="eu-input" disabled={readOnly}
                           value={form.end_datetime} onChange={(e) => set('end_datetime', e.target.value)}
                           onBlur={runConflictCheck}/></div>
                </div>

                <div><label className="eu-label">Speaker Name</label>
                  <input className="eu-input" disabled={readOnly} value={form.speakers || ''}
                         onChange={(e) => set('speakers', e.target.value)} placeholder="Enter speaker name"/></div>

                <div><label className="eu-label">Category</label>
                  <select className="eu-input" disabled={readOnly} value={form.category_id}
                          onChange={(e) => set('category_id', e.target.value)}>
                    <option value="">Select a category…</option>
                    {ref?.categories?.map((c) => (
                      <option key={c.category_id} value={c.category_id}>{c.category_name}</option>
                    ))}
                  </select></div>

                {/* MODE-SPECIFIC LOCATION FIELDS.
                    On-Ground -> venue only. Online -> link only.
                    Hybrid -> both. The venue preset itself is unchanged; only
                    WHEN it is shown depends on the mode, and an Online event
                    never presents a venue the backend would not validate. */}
                {form.event_mode !== 'Online' && (<>
                  <div><label className="eu-label">Venue (preset)</label>
                    <select className="eu-input" disabled={readOnly} value={form.venue_id}
                            onChange={(e) => set('venue_id', e.target.value)} onBlur={runConflictCheck}>
                      <option value="">No preset venue</option>
                      {ref?.venues?.map((v) => (
                        <option key={v.venue_id} value={v.venue_id}>{v.venue_name}</option>
                      ))}
                    </select>
                    <p className="text-[11px] text-gray-500 mt-1">
                      Only preset venues are conflict-checked, and only they supply geofence coordinates.
                    </p></div>

                  <div><label className="eu-label">Or type a venue</label>
                    <input className="eu-input" disabled={readOnly} value={form.venue_text || ''}
                           onChange={(e) => set('venue_text', e.target.value)} placeholder="Enter physical venue"/></div>
                </>)}

                {form.event_mode !== 'On-Ground' && (
                  <div><label className="eu-label">Meeting link</label>
                    <input className="eu-input" disabled={readOnly} value={form.meeting_link || ''}
                           onChange={(e) => set('meeting_link', e.target.value)} placeholder="https://…"/></div>
                )}

                {/* A3 - Mode and Visibility live in the LEFT column with the
                    other plain form fields, so the right column carries only
                    the panels (Documents, What this event uses, Participation,
                    Collaborators). That balances the two sides. */}
                <div><label className="eu-label">Mode</label>
                  <div className="flex gap-2">
                    {['On-Ground','Online','Hybrid'].map((m) => (
                      <button key={m} type="button" disabled={readOnly}
                        onClick={() => setMode(m)}
                        className={`px-4 py-2 rounded-lg text-sm border ${
                          form.event_mode === m ? 'bg-maroon text-white border-maroon' : 'bg-white'}`}>{m}</button>
                    ))}
                  </div></div>

                <div><label className="eu-label">Visibility</label>
                  <select className="eu-input" disabled={readOnly} value={form.visibility_type}
                          onChange={(e) => set('visibility_type', e.target.value)}>
                    <option>Public</option><option>Internal</option><option>Invitation-Only</option>
                  </select></div>

                {/* ITEM 1 - TARGET PARTICIPANTS.
                    Backed by the existing event_target_classifications junction
                    (target_classification_ids[]). No new table, no new column. */}
                <div>
                  <label className="eu-label">Target Participants</label>
                  <div className="flex flex-wrap gap-2 mb-2">
                    {form.target_classification_ids.length === 0 && (
                      <span className="text-xs text-gray-400">Everyone (no targeting set)</span>
                    )}
                    {form.target_classification_ids.map((id) => {
                      const c = ref?.classifications?.find((x) => x.classification_id === id)
                      return (
                        <span key={id} className="eu-pill bg-maroon-50 text-maroon border border-maroon/20">
                          {c?.classification_name ?? id}
                          {!readOnly && (
                            <button type="button" className="ml-1.5 hover:text-red-600"
                              onClick={() => set('target_classification_ids',
                                form.target_classification_ids.filter((x) => x !== id))}>&times;</button>
                          )}
                        </span>
                      )
                    })}
                  </div>
                  <select className="eu-input" disabled={readOnly} value=""
                          onChange={(e) => {
                            const id = Number(e.target.value)
                            if (id && !form.target_classification_ids.includes(id)) {
                              set('target_classification_ids', [...form.target_classification_ids, id])
                            }
                          }}>
                    <option value="">Select a preset group&hellip;</option>
                    {ref?.classifications
                      ?.filter((c) => !form.target_classification_ids.includes(c.classification_id))
                      .map((c) => (
                        <option key={c.classification_id} value={c.classification_id}>
                          {c.classification_name}
                        </option>
                      ))}
                  </select>
                  <p className="text-[11px] text-gray-500 mt-1">
                    Who the event is aimed at. Drives Internal visibility and notifications.
                  </p>
                </div>

                <div>
                  <label className="eu-label">Departments</label>
                  <div className="flex flex-wrap gap-2 mb-2">
                    {form.department_ids.map((id) => {
                      const d = ref?.departments?.find((x) => x.department_id === id)
                      return (
                        <span key={id} className="eu-pill bg-gray-100 text-gray-700 border">
                          {d?.department_name ?? id}
                          {!readOnly && (
                            <button type="button" className="ml-1.5 hover:text-red-600"
                              onClick={() => set('department_ids',
                                form.department_ids.filter((x) => x !== id))}>&times;</button>
                          )}
                        </span>
                      )
                    })}
                  </div>
                  <select className="eu-input" disabled={readOnly} value=""
                          onChange={(e) => {
                            const id = Number(e.target.value)
                            if (id && !form.department_ids.includes(id)) {
                              set('department_ids', [...form.department_ids, id])
                            }
                          }}>
                    <option value="">Add a department&hellip;</option>
                    {ref?.departments?.filter((d) => !form.department_ids.includes(d.department_id))
                      .map((d) => (
                        <option key={d.department_id} value={d.department_id}>{d.department_name}</option>
                      ))}
                  </select>
                </div>

              </div>

              <div className="space-y-4">
                {/* DOCUMENTS - part of Details, not a separate tab.
                    A5 / A21 visibility rules:
                      - participants see the POSTER only, never budget or
                        internal documents, and never an upload control;
                      - staff only get upload controls while the event is
                        actually editable (not Completed / Cancelled / Ongoing). */}
                <div className="eu-card p-4 border">
                  <h4 className="font-semibold text-sm mb-1">Documents</h4>

                  {isEventStaff ? (
                    <>
                      <p className="text-[11px] text-gray-500 mb-4">
                        {canUpload
                          ? 'Upload existing files for this event. EUnify stores each file and never reads, parses or calculates from its contents.'
                          : 'This event is no longer editable, so uploads are closed. Existing files stay available.'}
                      </p>

                      <DocumentSlot label="Poster Attachment"
                        hint={`PNG or JPG, up to ${maxUploadMb}MB`} accept="image/png,image/jpeg"
                        purpose="poster" canUpload={canUpload} saved={saved} onUpload={upload} onRemove={removeAttachment}/>

                      <DocumentSlot label="Budget-Related Document"
                        hint="PDF, DOCX, XLSX or CSV — stored as-is, never parsed"
                        accept=".pdf,.docx,.xlsx,.csv"
                        purpose="budget_document" canUpload={canUpload} saved={saved} onUpload={upload} onRemove={removeAttachment}/>

                      <DocumentSlot label="Other Event Documents"
                        hint="Guidelines, programme, forms" accept=".pdf,.docx,image/png,image/jpeg"
                        purpose="general" canUpload={canUpload} saved={saved} onUpload={upload} onRemove={removeAttachment}/>

                      {/* The Online Attendance Report has MOVED to the Attendance
                          tab. It is no longer a stored document: the CSV is
                          parsed, matched by email and reconciled into real
                          attendance records, so it belongs with attendance
                          rather than alongside guidelines and forms. */}
                      {form.event_mode !== 'On-Ground' && (
                        <p className="text-[11px] text-gray-500">
                          Online attendance reports are uploaded under the{' '}
                          <button type="button" className="text-maroon hover:underline"
                                  onClick={() => setTab('Attendance')}>Attendance</button>{' '}
                          tab, where they are matched to participants.
                        </p>
                      )}
                    </>
                  ) : (
                    <ParticipantPoster saved={saved} />
                  )}
                </div>

                {/* ITEM 2 - WHAT THIS EVENT USES.
                    These map one-to-one onto the module tabs and reuse the
                    existing enable_* columns. No duplicate flags. */}
                <div className="eu-card p-4 bg-gray-50 border">
                  <h4 className="font-semibold text-sm mb-1">What this event uses</h4>
                  <p className="text-[11px] text-gray-500 mb-3">
                    Each option switches on the matching tab for this event.
                  </p>

                  <label className="flex items-start gap-2 text-sm mb-2">
                    <input type="checkbox" className="mt-0.5" checked={form.enable_attendance}
                           disabled={readOnly}
                           onChange={(e) => set('enable_attendance', e.target.checked)}/>
                    <span>Attendance
                      <span className="block text-[11px] text-gray-500">
                        Enables the <b>Attendance</b> tab: sessions, rotating QR, optional venue check.
                      </span>
                    </span>
                  </label>

                  <label className="flex items-start gap-2 text-sm mb-2">
                    <input type="checkbox" className="mt-0.5" checked={form.enable_surveys}
                           disabled={readOnly}
                           onChange={(e) => set('enable_surveys', e.target.checked)}/>
                    <span>Post-event Survey
                      <span className="block text-[11px] text-gray-500">
                        Enables the <b>Survey</b> tab for building the evaluation form.
                      </span>
                    </span>
                  </label>

                  {/* The Narrative Report sentence that used to sit here has
                      been removed as outdated copy. The tab, the workflow and
                      the reporting feature itself are unchanged - only the
                      explanatory line is gone. */}
                </div>

                {/* ITEMS 3 + 4 - PARTICIPATION: registration window and guests. */}
                <div className="eu-card p-4 bg-gray-50 border space-y-3">
                  <h4 className="font-semibold text-sm">Participation</h4>

                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.enable_registration} disabled={readOnly}
                           onChange={(e) => set('enable_registration', e.target.checked)}/>
                    Require registration
                  </label>

                  {form.enable_registration && (
                    <div className="pl-6 space-y-3">
                      <div className="grid grid-cols-2 gap-3">
                        <div><label className="eu-label">Registration opens</label>
                          <input type="datetime-local" className="eu-input" disabled={readOnly}
                                 value={form.registration_start || ''}
                                 max={form.end_datetime || undefined}
                                 onChange={(e) => set('registration_start', e.target.value)}/></div>
                        <div><label className="eu-label">Registration closes</label>
                          <input type="datetime-local" className="eu-input" disabled={readOnly}
                                 value={form.registration_end || ''}
                                 min={form.registration_start || undefined}
                                 max={form.end_datetime || undefined}
                                 onChange={(e) => set('registration_end', e.target.value)}/></div>
                      </div>
                      {regWindowError && <p className="text-[11px] text-red-600">{regWindowError}</p>}
                      <p className="text-[11px] text-gray-500">
                        Leave blank to accept registrations at any time until the event starts.
                        The window must close on or before the event ends.
                      </p>
                      <div><label className="eu-label">Participant limit (blank = unlimited)</label>
                        <input type="number" min="1" className="eu-input" disabled={readOnly}
                               value={form.participant_limit || ''}
                               onChange={(e) => set('participant_limit', e.target.value)}/></div>
                    </div>
                  )}

                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.allow_external_participants} disabled={readOnly}
                           onChange={(e) => set('allow_external_participants', e.target.checked)}/>
                    Allow external / one-time participants
                  </label>
                  {/* Replaces the old "Guests are added by name ..." sentence,
                      which was wrong twice over: an email address is required
                      now so the access code can be delivered, and the old line
                      said nothing about where they are managed.

                      The wording below is asserted in eventDetailsCopy.test.jsx,
                      which also scans this file for the retired sentence - so
                      it must not be quoted in full anywhere here. */}
                  <p className="text-[11px] text-gray-500 -mt-1">
                    External participants do not receive institutional accounts. Add and manage
                    them from the Attendance tab after saving the event.
                  </p>
                </div>

                {/* COLLABORATORS - a section of Details, not a tab.
                    The events list keeps its COLLABORATIONS tab for the invited
                    person to accept or decline; this is where the main organizer
                    invites them. Uses the existing event_collaborators
                    relationship and the collaborator_types preset. */}
                {/* ONE readOnly attribute. Managing collaborators needs BOTH the
                    collaborator-management permission (owner/admin) AND an event
                    that is still editable - a Completed or Cancelled event is
                    read-only for everyone. The duplicate attribute meant JSX kept
                    only the last value, so the event-status lock was ignored. */}
                {isEventStaff && !pendingCollaborator && <CollaboratorsSection
                  eventId={saved?.event_id}
                  ensureSaved={ensureSaved}
                  readOnly={readOnly || !canManageCollaborators}
                  collaboratorTypes={ref?.collaborator_types ?? []} />}
              </div>
            </div>
          )}

          {tab === 'Flow' && <ProgramFlow eventId={saved?.event_id} readOnly={flowReadOnly}
                                          eventStart={saved?.start_datetime}
                                          eventEnd={saved?.end_datetime}/>}

          {tab === 'Survey' && (
            saved?.event_id
              ? (saved.enable_surveys
                  ? <SurveyModule eventId={saved.event_id}
                                  onRegisterSave={registerSave}
                                  readOnly={surveyReadOnly}
                                  participantMode={!isEventStaff} />
                  : <p className="text-sm text-gray-500">
                      Post-event Survey is switched off for this event. Enable it under
                      "What this event uses" on the Details tab.
                    </p>)
              : <p className="text-sm text-gray-500">
                  Save the event first to build its evaluation survey.
                </p>
          )}

          {tab === 'Certificate' && (
            saved
              ? (isEventStaff
                  ? <CertificateModule eventId={saved.event_id} readOnly={readOnly} />
                  /* ParticipantCertificate renders NOTHING when the organizer
                     has not enabled certificates, which left this tab blank
                     with no explanation. The guest view answers that case
                     around the component; the participant view now does the
                     same, so the tab always says something. */
                  : !saved.enable_certificates
                    ? <div className="max-w-2xl">
                        <h3 className="font-semibold mb-1">Certificate of Participation</h3>
                        <p className="text-sm text-gray-500">
                          The organizer has not enabled certificates for this event.
                        </p>
                      </div>
                    : <div className="max-w-2xl">
                        <p className="text-[11px] text-gray-500 mb-3">
                          The certificate is issued in the name on your account.
                        </p>
                        <ParticipantCertificate eventId={saved.event_id} />
                      </div>)
              : <p className="text-sm text-gray-400">Save the event first.</p>
          )}

          {/* NARRATIVE REPORT — the event's own report workspace. */}
          {tab === 'Narrative Report' && isEventStaff && (
            saved?.event_id
              ? <EventReportWorkspace eventId={saved.event_id} />
              : <p className="text-sm text-gray-400">Save the event first.</p>
          )}

          {tab === 'Attendance' && (
            saved?.event_id ? (
              !isEventStaff
                /* EVERY MODE CHECKS IN THE SAME WAY. Online events used to be
                   forced read-only here, so a session the organizer opened -
                   with its QR on screen in the meeting - showed "Not recorded"
                   and nothing to press. A session now offers Check In when the
                   server says it is Open, for Online events too; the meeting
                   report import still records attendance in its own closed
                   session. */
                ? <ParticipantAttendance eventId={saved.event_id} enabled={!!saved.enable_attendance}
                                         note={saved.event_mode === 'Online'
                                           ? 'When the organizer opens a session, check in by scanning the code shown in the meeting. Attendance may also be recorded from the meeting report.'
                                           : undefined} />
                /* Attendance obeys ITS OWN permission. Without this prop the
                   module defaulted to readOnly=false, so a restricted
                   collaborator still saw the Create Session panel. */
                : <AttendanceModule eventId={saved.event_id}
                                    eventEnded={isEventPast(saved)}
                                    onRegisterSave={registerSave}
                                    eventMode={form.event_mode}
                                    enabled={!!saved.enable_attendance}
                                    readOnly={attendReadOnly} />
            ) : (
              <p className="text-sm text-gray-500">
                Save the event first, then create its attendance sessions here.
              </p>
            )
          )}
        </div>

        {/* P3 - the action bar appears for anyone who may edit SOMETHING:
            the owner, an administrator, or an accepted collaborator granted
            event-edit permission. A pending collaborator gets nothing.
            Lifecycle actions inside remain owner/admin-only, so a collaborator
            never gains Publish / Hold / Cancel / Delete. */}
        {isEventStaff && !pendingCollaborator
          && (canManageLifecycle || canEditDetails || canManageAttend || canManageSurvey) && (
        <div className="px-8 py-5 border-t flex items-center justify-end gap-3">
          {/* T - once published, the pair becomes Save / Cancel. The separate
              left-side lifecycle strip is dropped for a published event so
              Cancel is not offered twice. Hold/Resume stay available there for
              the states where they apply. */}
          {canManageLifecycle && saved?.event_status !== 'Published' && (
            <EventLifecycleActions saved={saved}
                                   onChanged={(e) => { setSaved(e); qc.invalidateQueries({ queryKey: ['events'] }) }}
                                   onError={setError} navigate={navigate} />
          )}

          {canManageLifecycle && saved?.event_status === 'Published' && (
            <button className="eu-btn-ghost mr-auto text-xs" disabled={readOnly}
                    onClick={putOnHold}>PUT ON HOLD</button>
          )}

          <button className={canManageLifecycle ? 'eu-btn-ghost' : 'eu-btn-primary'}
                  onClick={saveChanges}
                  disabled={savingNow || (canEditDetails && readOnly)}>
            {!canManageLifecycle ? 'SAVE CHANGES'
              : saved?.event_status === 'Published' ? 'SAVE' : 'SAVE DRAFT'}
          </button>

          {canManageLifecycle && (
            saved?.event_status === 'Published' ? (
              <button className="eu-btn bg-red-600 text-white hover:bg-red-700"
                      disabled={readOnly} onClick={cancelEvent}>
                CANCEL
              </button>
            ) : (
              <button className="eu-btn-primary" onClick={publish}
                      disabled={readOnly || !saved}>
                PUBLISH
              </button>
            )
          )}
        </div>
        )}

        {/* The three inline confirmation panels that used to live here - Cancel
            event, Put on hold and Publish - are gone. Each was a full-width
            strip rendered from its own boolean, so two or three could sit
            stacked under the action bar at once while the form stayed live
            underneath. They are now the shared centred modal, raised by
            publish(), cancelEvent() and putOnHold() above. The requests, the
            authorization and the toasts are unchanged. */}
      </div>
    </div>
  )
}

/** The "Program Flow" module: an ordered agenda. Distinct from attendance sessions. */
/**
 * MULTI-DAY PROGRAMME FLOW.
 *
 * The event stays ONE record; only the flow is separated by day. Each item
 * carries an optional event_day, and the API validates that the day falls
 * inside the event's dates - so an item cannot be filed under a date the event
 * does not run, where it would be invisible in every day-grouped view.
 *
 * A SINGLE-DAY EVENT SHOWS NO DAY CONTROLS AT ALL. There is exactly one day, so
 * asking the organizer to pick it would be noise. Existing single-day flows,
 * whose items have event_day NULL, keep working untouched.
 */
/** Local calendar-day key, so UTC never shifts an evening item to the next day. */
const dayKey = (d) =>
  `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

function ProgramFlow({ eventId, readOnly, eventStart, eventEnd }) {
  const qc = useQueryClient()
  // One draft per day section, so typing under Day 2 cannot bleed into Day 1.
  const [drafts, setDrafts] = useState({})
  const [openAdd, setOpenAdd] = useState(null)
  const [editingId, setEditingId] = useState(null)
  const [draftEdit, setDraftEdit] = useState({ start_time: '', activity_name: '', event_day: '' })
  const [confirmId, setConfirmId] = useState(null)
  const [error, setError] = useState(null)

  const { data: items = [] } = useQuery({
    queryKey: ['program-items', eventId],
    queryFn: async () => (await events.programItems(eventId)).data.data,
    enabled: !!eventId,
  })

  const refresh = () => qc.invalidateQueries({ queryKey: ['program-items', eventId] })

  /**
   * Every calendar day the event runs, as yyyy-mm-dd.
   *
   * Built from LOCAL calendar parts only. new Date(isoString) parses through
   * UTC, so a 00:00 Manila start becomes the previous day's 16:00Z and the
   * generated list silently begins a day early. Taking the date components in
   * local time keeps a date-only value date-only, which is why no +1/-1 offset
   * appears anywhere here.
   */
  const eventDays = (() => {
    if (!eventStart || !eventEnd) return []
    const a = new Date(eventStart), b = new Date(eventEnd)
    if (Number.isNaN(a.getTime()) || Number.isNaN(b.getTime())) return []

    const out = []
    const cur  = new Date(a.getFullYear(), a.getMonth(), a.getDate())
    const last = new Date(b.getFullYear(), b.getMonth(), b.getDate())
    while (cur <= last && out.length < 60) {
      out.push(dayKey(cur))
      cur.setDate(cur.getDate() + 1)
    }
    return out
  })()

  /** Items belonging to one day; undated items fall under the first day. */
  const itemsForDay = (iso, index) => items.filter((p) => {
    const d = (p.event_day || '').slice(0, 10)
    return d === iso || (d === '' && index === 0)
  })

  const isMultiDay = eventDays.length > 1

  /** "September 11, 2026" from a date-only string, parsed as LOCAL. */
  const prettyDate = (iso) => iso
    ? new Date(`${iso}T00:00:00`).toLocaleDateString(undefined,
        { month: 'long', day: 'numeric', year: 'numeric' })
    : ''

  const dayLabel = (iso) => {
    if (!iso) return 'Unscheduled'
    const idx = eventDays.indexOf(iso)
    const d = new Date(`${iso}T00:00:00`)
    const pretty = d.toLocaleDateString(undefined, { month: 'long', day: 'numeric' })
    return idx >= 0 ? `Day ${idx + 1} — ${pretty}` : pretty
  }

  /**
   * Add an activity to a specific day.
   *
   * The day comes from the SECTION the organizer clicked in, so it is never
   * chosen from a dropdown during the normal add flow. One less decision per
   * item, and the day cannot be forgotten or mis-set.
   */
  const add = async (iso) => {
    const draftItem = drafts[iso] || {}
    if (!draftItem.activity_name?.trim()) return

    setError(null)
    try {
      await events.addProgramItem(eventId, {
        start_time:    draftItem.start_time || '09:00',
        activity_name: draftItem.activity_name,
        ...(isMultiDay ? { event_day: iso } : {}),
      })
      setDrafts((d) => ({ ...d, [iso]: { start_time: '', activity_name: '' } }))
      setOpenAdd(null)
      refresh()
    } catch (e) { setError(errorMessage(e)) }
  }

  const startEdit = (p) => {
    setEditingId(p.program_item_id)
    setDraftEdit({
      start_time: (p.start_time || '').slice(0, 5),
      activity_name: p.activity_name,
      event_day: (p.event_day || '').slice(0, 10),
    })
  }

  const saveEdit = async (id) => {
    setError(null)
    try {
      await events.updateProgramItem(eventId, id, {
        ...draftEdit,
        event_day: isMultiDay ? (draftEdit.event_day || null) : null,
      })
      setEditingId(null); refresh()
    }
    catch (e) { setError(errorMessage(e)) }
  }

  const remove = async (id) => {
    setError(null)
    try { await events.deleteProgramItem(eventId, id); setConfirmId(null); refresh() }
    catch (e) { setError(errorMessage(e)); setConfirmId(null) }
  }

  // #16 - an item is "done" when the event has started and its slot has passed.
  const isPast = (p) => {
    if (!eventStart) return false
    const start = new Date(eventStart)
    if (Number.isNaN(start.getTime())) return false
    const [h, m] = String(p.start_time || '').split(':').map(Number)
    if (Number.isNaN(h)) return false
    const slot = new Date(start); slot.setHours(h, m || 0, 0, 0)
    return slot < new Date()
  }

  if (!eventId) return <p className="text-sm text-gray-500">Save the event first to build its programme.</p>

  return (
    <div className="max-w-2xl">
      <h3 className="font-semibold mb-1">Schedule &amp; Timeline</h3>
      {/* THE CAPTION MUST ADDRESS WHOEVER IS READING IT.
          This tab is shown to participants as well as organizers, and both were
          told "The published agenda participants see. Editable while the event
          is not live." — which speaks about the participant in the third person
          and describes an edit permission they do not have. The organizer keeps
          that sentence; a read-only viewer gets the guest view's wording, which
          is the same tab saying the same thing to the same audience. */}
      <p className="text-[11px] text-gray-500 mb-4">
        {readOnly
          ? 'The published agenda for this event.'
          : 'The published agenda participants see. Editable while the event is not live.'}
      </p>

      {error && <div className="mb-3 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      {/* ONE SECTION PER EVENT DAY.
          The organizer never picks a day from a dropdown while adding: each
          section owns its date and passes it for them. A single-day event shows
          exactly one section, so the day never becomes visible noise. */}
      {eventDays.map((iso, index) => {
        const dayItems = itemsForDay(iso, index)
        const draft    = drafts[iso] || { start_time: '', activity_name: '' }

        return (
          <div key={iso} className="mb-6">
            <div className="flex items-center justify-between mb-2">
              <h4 className="text-xs font-semibold uppercase tracking-wide text-maroon">
                {isMultiDay ? dayLabel(iso) : prettyDate(iso)}
              </h4>
              {!readOnly && (
                <button className="text-xs text-maroon hover:underline"
                        onClick={() => setOpenAdd(openAdd === iso ? null : iso)}>
                  + Add Activity
                </button>
              )}
            </div>

            <div className="border-l-2 border-maroon/30 pl-6 space-y-3">
              {dayItems.map((p) => (
                <div key={p.program_item_id} className="relative">
                  <span className="absolute -left-[31px] top-4 w-2.5 h-2.5 rounded-full bg-gold"/>

                  {editingId === p.program_item_id ? (
                    <div className="bg-white border rounded-lg p-3 flex gap-2 items-end flex-wrap">
                      {/* Day is changeable only in a deliberate edit, never
                          during the add flow. */}
                      {isMultiDay && (
                        <div><label className="eu-label">Day</label>
                          <select className="eu-input" value={draftEdit.event_day || iso}
                                  onChange={(e) => setDraftEdit({ ...draftEdit, event_day: e.target.value })}>
                            {eventDays.map((d) => <option key={d} value={d}>{dayLabel(d)}</option>)}
                          </select></div>
                      )}
                      <div><label className="eu-label">Time</label>
                        <input type="time" className="eu-input" value={draftEdit.start_time}
                               onChange={(e) => setDraftEdit({ ...draftEdit, start_time: e.target.value })}/></div>
                      <div className="flex-1 min-w-[160px]"><label className="eu-label">Activity</label>
                        <input className="eu-input" value={draftEdit.activity_name}
                               onChange={(e) => setDraftEdit({ ...draftEdit, activity_name: e.target.value })}/></div>
                      <button className="eu-btn-primary text-xs" onClick={() => saveEdit(p.program_item_id)}>Save</button>
                      <button className="eu-btn-ghost text-xs" onClick={() => setEditingId(null)}>Cancel</button>
                    </div>
                  ) : (
                    <div className={`rounded-lg p-3 flex items-center justify-between ${
                          isPast(p) ? 'bg-gray-100' : 'bg-gray-50'}`}>
                      <div>
                        <div className="text-xs font-semibold text-gray-500">
                          {fmtTime(p.start_time)}
                          {isPast(p) && <span className="ml-2 eu-pill bg-gray-200 text-gray-600">DONE</span>}
                        </div>
                        <div className={`font-medium ${isPast(p) ? 'line-through text-gray-400' : ''}`}>
                          {p.activity_name}
                        </div>
                        {p.speaker_name && <div className="text-[11px] text-gray-500">{p.speaker_name}</div>}
                      </div>
                      {!readOnly && (
                        <div className="flex gap-2 shrink-0">
                          <button className="text-xs text-maroon hover:underline" onClick={() => startEdit(p)}>Edit</button>
                          <button className="text-xs text-red-600 hover:underline"
                                  onClick={() => setConfirmId(p.program_item_id)}>Delete</button>
                        </div>
                      )}
                    </div>
                  )}

                  {confirmId === p.program_item_id && (
                    <div className="mt-2 rounded-lg bg-red-50 border border-red-200 p-3">
                      <p className="text-xs text-red-900 mb-2">
                        Delete &ldquo;{p.activity_name}&rdquo; from the programme?
                      </p>
                      <div className="flex gap-2">
                        <button className="eu-btn-ghost text-xs" onClick={() => setConfirmId(null)}>Cancel</button>
                        <button className="eu-btn text-xs bg-red-600 text-white hover:bg-red-700"
                                onClick={() => remove(p.program_item_id)}>Delete</button>
                      </div>
                    </div>
                  )}
                </div>
              ))}

              {dayItems.length === 0 && openAdd !== iso && (
                <p className="text-sm text-gray-400">No activities scheduled.</p>
              )}

              {!readOnly && openAdd === iso && (
                <div className="flex gap-3 items-end bg-gray-50 p-3 rounded-lg flex-wrap">
                  <div><label className="eu-label">Time</label>
                    <input type="time" className="eu-input" value={draft.start_time}
                           onChange={(e) => setDrafts((d) => ({
                             ...d, [iso]: { ...draft, start_time: e.target.value } }))}/></div>
                  <div className="flex-1 min-w-[180px]"><label className="eu-label">Activity Name</label>
                    <input className="eu-input" value={draft.activity_name} placeholder="E.g., Keynote Speech"
                           autoFocus
                           onChange={(e) => setDrafts((d) => ({
                             ...d, [iso]: { ...draft, activity_name: e.target.value } }))}/></div>
                  <button className="eu-btn-primary text-xs" onClick={() => add(iso)}
                          disabled={!draft.activity_name?.trim()}>Add</button>
                  <button className="eu-btn-ghost text-xs" onClick={() => setOpenAdd(null)}>Cancel</button>
                </div>
              )}
            </div>
          </div>
        )
      })}

      {eventDays.length === 0 && (
        <p className="text-sm text-gray-400">Set the event dates to build its programme.</p>
      )}
    </div>
  )
}

/**
 * One upload slot in the Details tab's Documents panel.
 *
 * A private helper for this file - the only place event documents are uploaded.
 * Purely file store: pick a file, it uploads and is listed. There is no form,
 * no fields and no calculation of any kind. A budget-related file is handled
 * exactly like a poster: EUnify stores it and reads nothing from it.
 */
function DocumentSlot({ label, hint, accept, purpose, canUpload, saved, onUpload, onRemove }) {
  const existing = saved?.attachments?.filter((a) => a.purpose === purpose) ?? []

  return (
    <div className="mb-5">
      <label className="eu-label">{label}</label>

      {/* A5 - no upload affordance once the event is no longer editable. */}
      {canUpload ? (
        <label className="border-2 border-dashed rounded-xl h-24 flex flex-col items-center justify-center text-gray-400 cursor-pointer hover:border-maroon/40">
          <UploadCloud size={22} className="mb-1 text-maroon/60" />
          <span className="text-sm font-medium text-gray-600">Click to upload</span>
          <span className="text-[11px]">{hint}</span>
          <input type="file" className="hidden" accept={accept}
                 onChange={(e) => {
                   if (e.target.files[0]) onUpload(e.target.files[0], purpose)
                   e.target.value = ''   // allow re-uploading the same filename
                 }} />
        </label>
      ) : existing.length === 0 ? (
        <div className="border rounded-xl h-14 flex items-center justify-center bg-gray-50 text-[11px] text-gray-400">
          None uploaded
        </div>
      ) : null}

      {/* #4 - an uploaded file is not permanent. Remove deletes it through the
          existing DELETE /attachments/{id}.

          UPLOADING DOES NOT REPLACE: FileStorageService appends, deliberately,
          so an event can carry a series of posters. That is why
          ParticipantPoster below sorts newest-first - it used to open at index
          0, the OLDEST, which is what made a new poster look like it had not
          uploaded. */}
      {existing.map((a) => (
        <div key={a.attachment_id}
             className="flex items-center justify-between border rounded-lg px-3 py-2 mt-2 text-sm">
          <span className="truncate">{a.original_filename}</span>
          <span className="flex items-center gap-3 shrink-0 ml-3">
            <span className="text-xs text-gray-500">
              {Math.round(a.file_size_bytes / 1024)} KB
            </span>
            {/* Confirmation is handled by the shared centred dialog in
                removeAttachment, so there is no second inline prompt here. */}
            {canUpload && (
              <button type="button" className="text-xs text-red-600 hover:underline"
                      onClick={() => onRemove(a.attachment_id)}>Remove</button>
            )}
          </span>
        </div>
      ))}
    </div>
  )
}


/**
 * A21 - what a PARTICIPANT sees under Documents.
 *
 * The poster only. Budget and internal documents are never listed, and there is
 * no upload control. When no poster exists the participant gets a neutral empty
 * state rather than an upload affordance they could not use anyway.
 */
export function ParticipantPoster({ saved }) {
  /**
   * K - an event may have SEVERAL posters; the participant pages through them.
   *
   * NEWEST FIRST, and that is the fix for "the poster does not update".
   * Uploading a poster APPENDS - deliberately, so a series of posters is
   * possible - and this panel opened at index 0, the OLDEST one. So a freshly
   * uploaded poster was already on the page, several positions along, and the
   * organizer saw the previous image and read it as a failed or delayed
   * upload. Sorting by attachment_id descending puts the most recent poster
   * first; the older ones are still reachable with the pager.
   */
  const posters = (saved?.attachments ?? [])
    .filter((a) => a.purpose === 'poster')
    .slice()
    .sort((a, b) => b.attachment_id - a.attachment_id)
  const [index, setIndex] = useState(0)
  const poster = posters[Math.min(index, Math.max(posters.length - 1, 0))]
  const [src, setSrc] = useState(null)

  /**
   * A NEW POSTER IS WHAT YOU GET SHOWN, WHEREVER YOU HAD PAGED TO.
   *
   * `index` is a position, and sorting newest-first was only half the fix:
   * someone who had pressed Previous to look at an earlier poster was sitting
   * at index 1, and after an upload index 1 is the poster they were ALREADY
   * looking at. The new one slid in at 0, off screen, and the panel looked
   * stuck on the old image - the reported symptom, from a different cause than
   * the ordering.
   *
   * Snapping to 0 when the newest id changes means an upload always brings its
   * own result into view. Paging still works; it is only a new arrival that
   * moves the pointer.
   */
  const newestId = posters[0]?.attachment_id
  useEffect(() => { setIndex(0) }, [newestId])

  // #4 - render the ACTUAL image. The file is fetched as a blob through the
  // existing policy-checked download route and turned into an object URL, so
  // access stays authorised and no public file URL is ever created.
  /**
   * Same release-after-replace rule as Avatar.jsx: the effect's cleanup runs
   * when a NEW fetch starts, so revoking there killed the URL still in `src`
   * while its replacement was in flight - and permanently if that replacement
   * failed. The previous poster now stays visible and valid until the new one
   * has actually arrived.
   */
  const live = useRef(null)
  useEffect(() => () => {
    if (live.current) { URL.revokeObjectURL(live.current); live.current = null }
  }, [])

  useEffect(() => {
    if (!poster) return undefined
    let cancelled = false
    events.downloadAttachment(poster.attachment_id)
      .then(({ data }) => {
        if (cancelled) return
        const next = URL.createObjectURL(data)
        const previous = live.current
        live.current = next
        setSrc(next)
        if (previous) URL.revokeObjectURL(previous)
      })
      .catch(() => {})      // keep the poster already on screen
    return () => { cancelled = true }
  }, [poster?.attachment_id])

  if (!poster) return (
    <div className="border rounded-xl h-28 flex items-center justify-center bg-gray-50 text-sm text-gray-400">
      No poster available
    </div>
  )

  return (
    <div>
      <div className="flex items-center justify-between mb-2">
        <p className="text-[11px] text-gray-500">Event poster</p>
        {posters.length > 1 && (
          <span className="text-[11px] text-gray-500">{index + 1} / {posters.length}</span>
        )}
      </div>

      {src
        ? <img src={src} alt="Event poster"
               className="w-full rounded-lg border object-contain max-h-96 bg-gray-50" />
        : <div className="border rounded-xl h-40 flex items-center justify-center bg-gray-50 text-sm text-gray-400">
            Loading poster…
          </div>}

      {posters.length > 1 && (
        <div className="flex items-center justify-center gap-2 mt-2">
          <button className="eu-btn-ghost text-xs" disabled={index === 0}
                  onClick={() => { setSrc(null); setIndex((i) => i - 1) }}>Previous</button>
          <button className="eu-btn-ghost text-xs" disabled={index >= posters.length - 1}
                  onClick={() => { setSrc(null); setIndex((i) => i + 1) }}>Next</button>
        </div>
      )}
    </div>
  )
}


/**
 * U - programme times display in 12-hour form (9:00 AM), never 24-hour.
 * The stored value is untouched; this only affects display.
 */
function fmtTime(hhmm) {
  if (!hhmm) return ''
  const [h, m] = String(hhmm).split(':').map(Number)
  if (Number.isNaN(h)) return hhmm
  const period = h >= 12 ? 'PM' : 'AM'
  const hour12 = h % 12 === 0 ? 12 : h % 12
  return `${hour12}:${String(m ?? 0).padStart(2, '0')} ${period}`
}

/**
 * B2 - the participant's Details tab.
 *
 * A read-only summary, matching what the mobile app shows. No inputs, no
 * uploads, no save/publish, no collaborator management, and no registration
 * action (that lives on the event card so it is reachable without opening the
 * event).
 */
function ParticipantDetails({ event }) {
  if (!event) return <p className="text-sm text-gray-400">Loading…</p>

  const rows = [
    ['Category', event.category],
    ['Starts', event.start_datetime && new Date(event.start_datetime).toLocaleString()],
    ['Ends', event.end_datetime && new Date(event.end_datetime).toLocaleString()],
    ['Mode', event.event_mode],
    ['Venue', event.venue?.venue_name || event.venue_text || 'Online'],
    ['Speaker', event.speakers],
    ['For', (event.target_classifications || []).join(', ')],
    ['Departments', (event.departments || []).join(', ')],
    ['Organizer', event.organizer],
    ['Registration', event.enable_registration
        ? (event.is_registered ? 'You are registered' : 'Registration required') : 'Not required'],
    ['Attendance', event.enable_attendance ? 'Attendance is taken' : 'Not taken'],
    ['Survey', event.enable_surveys ? 'Evaluation survey after the event' : 'None'],
  ].filter(([, v]) => v)

  return (
    <div className="max-w-3xl">
      {event.description && (
        <p className="text-sm text-gray-700 mb-5 whitespace-pre-line">{event.description}</p>
      )}

      <div className="eu-card divide-y">
        {rows.map(([k, v]) => (
          <div key={k} className="flex px-4 py-2.5">
            <span className="w-40 text-xs text-gray-500 font-semibold shrink-0">{k}</span>
            <span className="text-sm">{v}</span>
          </div>
        ))}

        {/* The meeting link IS the event, so it appears once registered - the
            same rule, and the same row, the guest view uses. */}
        {event.meeting_link && (
          <div className="flex px-4 py-2.5">
            <span className="w-40 text-xs text-gray-500 font-semibold shrink-0">Meeting link</span>
            <span className="text-sm">
              {event.is_registered
                ? <a href={event.meeting_link} target="_blank" rel="noreferrer"
                     className="text-maroon hover:underline break-all">{event.meeting_link}</a>
                : <span className="text-gray-500">Available once you are registered.</span>}
            </span>
          </div>
        )}
      </div>

      {/* REGISTRATION BELONGS ON THE EVENT THE PARTICIPANT IS READING.
          The guest Details tab has always carried it; the participant's had
          none, so signing up meant going back to the listing to find the card.
          This is the EXISTING ParticipantRegisterButton - the same control the
          card uses - so registration, cancellation, the registration window,
          the participant limit and the "not open to you" case all behave
          exactly as they already did. It renders nothing at all when the
          organizer has not enabled registration, which is the registration
          rule rather than a new one. */}
      <div className="mt-5">
        <ParticipantRegisterButton event={event} />
      </div>

      <div className="mt-5">
        <ParticipantPoster saved={event} />
      </div>
    </div>
  )
}
