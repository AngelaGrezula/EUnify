import { useNavigate, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { ArrowLeft } from 'lucide-react'
import { guest } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import SurveyAnswerForm from '../../components/SurveyAnswerForm'

/**
 * GUEST SURVEY — DEEP LINK.
 *
 * The ordinary way a guest answers a survey is the Survey tab of the event,
 * exactly as an internal participant does. This route remains for a bookmarked
 * or shared link and renders THE SAME shared component in the same shell.
 *
 * TWO THINGS CHANGED HERE, and both were causes rather than symptoms.
 *
 * 1. THE FORM IS NO LONGER REIMPLEMENTED. The question cards, category
 *    headings, rating controls, required markers, anonymity notice and submit
 *    button were previously a second copy of the participant markup, which is
 *    why the two screens looked different. There is now one implementation —
 *    components/SurveyAnswerForm — and both audiences render it.
 *
 * 2. THE `Frame` WRAPPER IS GONE. It was declared inside this component's body,
 *    so every render produced a NEW COMPONENT TYPE. React cannot reconcile a
 *    changed element type: it unmounted the whole subtree and mounted a fresh
 *    one, destroying the <textarea> that held the caret. That is precisely why
 *    a guest had to click the field again after every single character. The
 *    page chrome is now the ordinary GuestShell and the form is a stable
 *    module-scope component, so the input node survives each keystroke and
 *    keeps focus. No timer, no focus restoration, no uncontrolled input — the
 *    component identity was the bug.
 */
const guestSurveyApi = { submit: guest.submitSurvey }

export default function GuestSurvey() {
  const { surveyId } = useParams()
  const navigate = useNavigate()

  const { data: survey, isLoading, error: loadError } = useQuery({
    queryKey: ['guest-survey', surveyId],
    queryFn: async () => (await guest.survey(surveyId)).data.data,
    retry: false,
  })

  const Back = (
    <button onClick={() => navigate('/guest/dashboard')}
            className="flex items-center gap-2 text-sm text-maroon hover:underline mb-4">
      <ArrowLeft size={15}/> Back to my events
    </button>
  )

  if (isLoading) return (
    <div>{Back}<p className="text-sm text-gray-400">Loading survey…</p></div>
  )

  if (loadError) return (
    <div>
      {Back}
      <div className="eu-card p-10 text-center">
        <h2 className="text-lg font-bold text-maroon mb-2">Survey unavailable</h2>
        <p className="text-sm text-gray-600">{errorMessage(loadError)}</p>
      </div>
    </div>
  )

  return (
    <div>
      {Back}
      <h1 className="text-3xl font-bold text-maroon mb-1">Evaluation</h1>
      <p className="text-gray-500 mb-6">{survey?.event?.title}</p>

      {/* The participant's Survey tab body: one card, `p-8`, the shared form
          inside it. */}
      <div className="eu-card p-8">
        {/* A guest has no organizer to appeal to for survey access — that flow
            is a university one — so the locked state explains itself instead. */}
        <SurveyAnswerForm survey={survey} surveyId={surveyId}
                          api={guestSurveyApi} allowAccessRequest={false} />
      </div>
    </div>
  )
}
