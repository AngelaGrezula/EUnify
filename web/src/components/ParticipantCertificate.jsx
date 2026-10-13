import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { certificates } from '../api/endpoints'
import { errorMessage } from '../api/client'

/**
 * Participant-facing certificate download.
 *
 * The request carries NO user identifier: the server builds the certificate for
 * whoever is authenticated, so nobody can obtain another participant's copy by
 * editing a URL. The name is taken from the account, never typed here - for a
 * guest that is guest_participants.full_name.
 *
 * `api` LETS A GUEST USE THIS SAME SCREEN, defaulting to the university routes
 * so nothing changes for a participant. Both sets of routes resolve through the
 * one CertificateService, so the requirement matrix, the eligibility decision
 * and the outstanding list are identical - only the address differs.
 */
export default function ParticipantCertificate({ eventId, api = certificates }) {
  const [busy, setBusy]   = useState(false)
  const [error, setError] = useState(null)

  const { data } = useQuery({
    queryKey: ['certificate-eligibility', eventId],
    queryFn: async () => (await api.eligibility(eventId)).data.data,
  })

  if (!data?.enabled) return null

  const download = async () => {
    setBusy(true); setError(null)
    try {
      const res = await api.download(eventId)
      const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
      const a = document.createElement('a')
      a.href = url; a.download = 'certificate.pdf'; a.click()
      URL.revokeObjectURL(url)
    } catch (e) { setError(errorMessage(e)) }
    finally { setBusy(false) }
  }

  return (
    <div className="eu-card p-4">
      <div className="text-sm font-medium mb-1">Certificate of Participation</div>
      {error && <div className="mb-2 text-xs text-red-700">{error}</div>}

      {data.eligible ? (
        <>
          <p className="text-[11px] text-green-700 mb-3">
            Certificate available — you have satisfied this event's requirements.
          </p>
          <button className="eu-btn-primary" onClick={download} disabled={busy}>
            {busy ? 'Preparing…' : 'Download Certificate'}
          </button>
        </>
      ) : (
        <>
          <p className="text-sm text-gray-600 mb-2">Certificate unavailable.</p>

          {/* Shows WHICH requirement is outstanding, so the participant knows
              what to do. Only the requirements the organizer enabled are
              listed - a disabled one is not the participant's concern. */}
          <div className="text-[11px] space-y-0.5 mb-2">
            {['registration', 'attendance', 'survey']
              .filter((k) => data.requirements?.[k])
              .map((k) => {
                const met  = data.satisfied?.[k]
                const name = k === 'registration' ? 'Registration'
                           : k === 'attendance'   ? 'Attendance'
                           : 'Survey completion'
                return (
                  <div key={k} className={met ? 'text-green-700' : 'text-gray-600'}>
                    {met ? '\u2713' : '\u2717'} {name}
                  </div>
                )
              })}
          </div>

          {data.missing?.includes('survey') && (
            <p className="text-[11px] text-gray-500">Complete the survey to unlock your certificate.</p>
          )}
          {data.missing?.includes('attendance') && (
            <p className="text-[11px] text-gray-500">Your attendance for this event has not been recorded.</p>
          )}
          {data.missing?.includes('registration') && (
            <p className="text-[11px] text-gray-500">You are not registered for this event.</p>
          )}
        </>
      )}
    </div>
  )
}
