/**
 * THE CERTIFICATE STATE, RENDERED — NEVER DECIDED.
 *
 * This component computes nothing. It is handed the `certificate` block the
 * server attached to the event, which is CertificateService::evaluate()'s own
 * return value, and it states that answer.
 *
 * THIS IS THE POINT OF THE COMPONENT. The participant's card could show
 * "SURVEY DONE" and then say nothing about the certificate even where every
 * configured requirement was satisfied — there was no certificate state in the
 * payload and no element to render it. Putting the decision in the client
 * instead would have been worse: the requirement matrix (registration,
 * attendance, survey) is independently configurable per event, so a client that
 * guessed would be wrong for every event whose organizer enabled a different
 * combination. In particular, a completed survey is NOT eligibility — `eligible`
 * is true only when every ENABLED requirement is satisfied, and only the server
 * knows which those are.
 *
 * Requirement names are the server's own keys, shown in the words the rest of
 * the interface uses.
 */
const REQUIREMENT_LABELS = {
  registration: 'registration',
  attendance:   'attendance',
  survey:       'the survey',
}

export default function CertificateStateBadge({ certificate, onOpen }) {
  // Certificates switched off for this event: there is no state to report.
  if (!certificate?.enabled) return null

  if (certificate.eligible) {
    return onOpen ? (
      <button onClick={onOpen}
              className="eu-pill bg-gold/20 text-maroon border border-gold hover:bg-gold/30 transition">
        Certificate ready
      </button>
    ) : (
      <span className="eu-pill bg-gold/20 text-maroon border border-gold">Certificate ready</span>
    )
  }

  const missing = (certificate.missing ?? []).map((m) => REQUIREMENT_LABELS[m] ?? m)
  if (missing.length === 0) return null

  // Not eligible: say WHAT is outstanding rather than only that it is not ready.
  return (
    <span className="text-[11px] text-amber-800">
      Certificate needs {missing.join(' and ')}
    </span>
  )
}
