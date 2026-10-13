import { useSearchParams } from 'react-router-dom'
import ReportLibrary from './ReportLibrary'
import EventActivity from '../Reports'

/**
 * REPORTS — the central report library, plus the operational listing.
 *
 *   Report Library  (default)  every event report, its version and status
 *   Event Activity             the date-range registration/attendance table
 *                              that was the whole Reports page before Sprint 4
 *
 * The tab lives in the URL (?tab=activity) so a reload keeps it.
 */
const TABS = [
  { key: 'library',  label: 'Report Library' },
  { key: 'activity', label: 'Event Activity' },
]

export default function ReportsHub() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'activity' ? 'activity' : 'library'

  return (
    <div className="p-6">
      <h1 className="text-xl font-semibold text-maroon mb-1">Reports</h1>
      <p className="text-sm text-gray-500 mb-4">
        Finalized event documentation you can open or download. Reports are written inside the event
        itself — open a finished event and use its <b>Narrative Report</b> tab.
      </p>

      <div className="flex border-b mb-5" role="tablist">
        {TABS.map((t) => (
          <button key={t.key} role="tab" aria-selected={tab === t.key}
                  onClick={() => setParams(t.key === 'library' ? {} : { tab: t.key }, { replace: true })}
                  className={`px-5 py-2.5 text-sm font-semibold ${
                    tab === t.key ? 'text-maroon border-b-2 border-maroon' : 'text-gray-500 hover:text-gray-700'}`}>
            {t.label}
          </button>
        ))}
      </div>

      {tab === 'library' ? <ReportLibrary /> : <div className="-m-6"><EventActivity /></div>}
    </div>
  )
}
