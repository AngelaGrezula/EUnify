import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { certificates } from '../api/endpoints'
import { errorMessage } from '../api/client'
import { useToast } from './Toast'

/**
 * CERTIFICATE OF PARTICIPATION — organizer configuration.
 *
 * LAYOUT MODEL, and why it is one number: the organizer uploads a background
 * with an empty band where a name belongs, and sets how far down the name sits.
 * Horizontal placement is always centred. That covers every sensible
 * certificate design without a drag-and-drop editor, and the number typed here
 * is the number used in the generated PDF.
 *
 * Nothing is stored per participant. Certificates are generated on demand from
 * this template plus the participant's verified name.
 */
export default function CertificateModule({ eventId, readOnly = false }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [error, setError] = useState(null)
  const [busy, setBusy]   = useState(false)
  const [sample, setSample] = useState('Juan Dela Cruz')

  const { data } = useQuery({
    queryKey: ['certificate', eventId],
    queryFn: async () => (await certificates.get(eventId)).data.data,
  })

  const cfg      = data?.config
  const enabled  = !!data?.enabled
  const editable = !readOnly

  const refresh = () => qc.invalidateQueries({ queryKey: ['certificate', eventId] })

  const toggle = async (next) => {
    try { await certificates.toggle(eventId, next); refresh()
          toast.success(next ? 'Certificates enabled for this event.' : 'Certificates disabled.') }
    catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
  }

  const upload = async (file) => {
    if (!file) return
    setBusy(true); setError(null)
    try { await certificates.uploadTemplate(eventId, file); refresh()
          toast.success('Certificate background uploaded.') }
    catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
    finally { setBusy(false) }
  }

  /** Returns a promise so callers can chain a confirmation toast. */
  const save = async (patch) => {
    try { await certificates.update(eventId, patch); refresh() }
    catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)); throw e }
  }

  /** Opens the generated PDF so the organizer sees the real output, not a mock. */
  const preview = async () => {
    setBusy(true); setError(null)
    try {
      const res = await certificates.preview(eventId, sample)
      const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
      window.open(url, '_blank', 'noopener')
    } catch (e) { setError(errorMessage(e)); toast.error(errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <div>
      {error && <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{error}</div>}

      <div className="eu-card p-4 mb-5">
        {/* A TOGGLE, not a checkbox: the control itself must visibly carry the
            state, so an organizer never sees a success message next to a
            control that still looks off. */}
        <div className="flex items-center justify-between gap-4">
          <div>
            <div className="text-sm font-medium">Certificate of Participation</div>
            <div className={`text-[11px] font-semibold mt-0.5 ${
                  enabled ? 'text-green-700' : 'text-gray-400'}`}>
              {enabled ? 'ON' : 'OFF'}
            </div>
          </div>

          <button type="button" role="switch" aria-checked={enabled}
                  aria-label="Enable Certificate of Participation"
                  disabled={!editable}
                  onClick={() => toggle(!enabled)}
                  className={`relative inline-flex h-7 w-12 shrink-0 items-center rounded-full
                              transition-colors ${enabled ? 'bg-green-600' : 'bg-gray-300'}
                              ${editable ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed'}`}>
            <span className={`inline-block h-5 w-5 transform rounded-full bg-white shadow
                              transition-transform ${enabled ? 'translate-x-6' : 'translate-x-1'}`} />
          </button>
        </div>

        <p className="text-[11px] text-gray-500 mt-2">
          When enabled, participants recorded as <b>Present</b> or <b>Late</b> can download a
          personalised certificate. Registration alone does not qualify.
        </p>
      </div>

      {!enabled && (
        <p className="text-sm text-gray-400">
          Enable certificates above to configure the template.
        </p>
      )}

      {enabled && (
        <>
          <div className="eu-card p-4 mb-5">
            <div className="text-sm font-medium mb-1">Certificate requirements</div>
            <p className="text-[11px] text-gray-500 mb-3">
              Select the requirements participants must satisfy before a Certificate of
              Participation becomes available. All selected requirements must be satisfied.
            </p>

            {[
              ['require_registration', 'Registration Required',
               'The participant must be registered for this event.'],
              ['require_attendance', 'Attendance Required',
               'The participant must be recorded as Present or Late.'],
              ['require_survey', 'Survey Completion Required',
               'The participant must have submitted the event survey.'],
            ].map(([key, label, note]) => (
              <label key={key} className="flex items-start gap-3 py-1.5">
                <input type="checkbox" className="mt-1" disabled={!editable}
                       checked={!!cfg?.[key]}
                       onChange={(e) => save({ [key]: e.target.checked })
                         .catch(() => {})} />
                <span>
                  <span className="text-sm">{label}</span>
                  <span className="block text-[11px] text-gray-500">{note}</span>
                </span>
              </label>
            ))}

            {/* Plain-language restatement of the saved configuration, so the
                organizer can see the rule rather than infer it from boxes. */}
            <div className="mt-3 p-3 rounded-lg bg-gray-50 text-[11px]">
              <div className="font-semibold mb-1">Certificate eligibility</div>
              {['registration', 'attendance', 'survey'].map((k) => {
                const on = !!cfg?.[`require_${k}`]
                const name = k === 'registration' ? 'Registration'
                           : k === 'attendance'   ? 'Attendance'
                           : 'Survey completion'
                return (
                  <div key={k} className={on ? 'text-gray-800' : 'text-gray-400'}>
                    {name} {on ? 'required' : 'not required'}
                  </div>
                )
              })}
              {!cfg?.require_registration && !cfg?.require_attendance && !cfg?.require_survey && (
                <div className="text-red-700 mt-1">
                  Select at least one requirement — a certificate cannot be issued with none.
                </div>
              )}
            </div>

            {/* Requirements are configurable while the event is a draft, so the
                organizer can plan the certificate before writing the survey.
                Publishing is where the plan has to be keepable, so that is what
                this warns about — it does not disable the checkbox. */}
            {cfg?.require_survey && data?.has_survey === false && (
              <div className="mt-3 p-3 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-900">
                {data?.event_status === 'Draft' ? (
                  <>
                    <span className="font-semibold">Survey still needed.</span>{' '}
                    You can plan this requirement now, but this event cannot be published
                    until it has a survey participants can complete.
                  </>
                ) : (
                  <>
                    <span className="font-semibold">This event has no survey.</span>{' '}
                    Survey completion is required, so no participant can become eligible
                    until a survey exists.
                  </>
                )}
              </div>
            )}
          </div>

          <div className="eu-card p-4 mb-5">
            <div className="text-sm font-medium mb-1">Certificate template</div>
            <p className="text-[11px] text-gray-500 mb-3">
              Upload a certificate background/template with an open area for the participant's name.
              Adjust the vertical position to place the name correctly.
            </p>

            {cfg?.template_path
              ? <p className="text-xs text-green-700 mb-2">A background is uploaded.</p>
              : <p className="text-xs text-amber-700 mb-2">No background uploaded yet.</p>}

            <input type="file" accept="image/png,image/jpeg" disabled={!editable || busy}
                   onChange={(e) => upload(e.target.files?.[0])} className="text-sm" />
          </div>

          <div className="eu-card p-4 mb-5">
            <div className="text-sm font-medium mb-3">Name placement</div>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
              <div><label className="eu-label">Vertical position (px from top)</label>
                <input type="number" className="eu-input" min={0} max={794}
                       defaultValue={cfg?.name_y ?? 400} disabled={!editable}
                       onBlur={(e) => save({ name_y: Number(e.target.value) })} />
                <p className="text-[11px] text-gray-500 mt-1">Page height is 794px (A4 landscape).</p>
              </div>

              <div><label className="eu-label">Font size</label>
                <input type="number" className="eu-input" min={10} max={96}
                       defaultValue={cfg?.name_font_size ?? 36} disabled={!editable}
                       onBlur={(e) => save({ name_font_size: Number(e.target.value) })} />
              </div>

              <div><label className="eu-label">Horizontal alignment</label>
                <input className="eu-input bg-gray-50" value="Centered" readOnly />
                <p className="text-[11px] text-gray-500 mt-1">Always centred on the page.</p>
              </div>
            </div>
          </div>

          <div className="eu-card p-4">
            <div className="text-sm font-medium mb-3">Preview</div>
            <div className="flex flex-wrap items-end gap-3">
              <div><label className="eu-label">Sample name</label>
                <input className="eu-input" value={sample}
                       onChange={(e) => setSample(e.target.value)} /></div>
              <button className="eu-btn-primary" onClick={preview}
                      disabled={busy || !cfg?.template_path}>
                {busy ? 'Generating…' : 'Preview certificate'}
              </button>
            </div>
            <p className="text-[11px] text-gray-500 mt-2">
              The preview is the real generated PDF using the same positioning logic as the
              participant's certificate, so what you see is what they receive.
            </p>

            <button className="eu-btn-ghost text-xs mt-3" disabled={!editable || busy}
                    onClick={() => save({
                      name_y: Number(cfg?.name_y ?? 400),
                      name_font_size: Number(cfg?.name_font_size ?? 36),
                    }).then(() => toast.success('Certificate configuration saved.'))}>
              Save Certificate Configuration
            </button>
          </div>
        </>
      )}
    </div>
  )
}
