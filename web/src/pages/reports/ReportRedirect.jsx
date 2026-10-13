import { useQuery } from '@tanstack/react-query'
import { Navigate, useParams } from 'react-router-dom'
import { eventReports } from '../../api/endpoints'
import { errorMessage } from '../../api/client'

/**
 * /reports/:reportId  ->  the event's Narrative Report tab.
 *
 * Reports are created and edited inside their event. This keeps any link made
 * before that was true - or pasted from a notification - working, by sending it
 * to the one place the report is actually worked on.
 */
export default function ReportRedirect() {
  const { reportId } = useParams()

  const { data, error } = useQuery({
    queryKey: ['report-redirect', reportId],
    queryFn: async () => (await eventReports.get(reportId)).data.data,
    retry: false,
  })

  if (error) return <div className="p-6 text-sm text-red-700">{errorMessage(error)}</div>
  if (!data) return <div className="p-6 text-sm text-gray-400">Opening report…</div>

  return <Navigate replace to={`/events/${data.event.event_id}?tab=${encodeURIComponent('Narrative Report')}`} />
}
