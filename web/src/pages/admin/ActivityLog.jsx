import { useState } from 'react'
import { useQuery, keepPreviousData } from '@tanstack/react-query'
import { activityLogs } from '../../api/endpoints'

/**
 * THE ADMINISTRATIVE AUDIT TRAIL.
 *
 * Read-only: the API exposes no write route for it.
 *
 * ONE PAGE AT A TIME, FILTERED BY THE SERVER. This used to call
 * activityLogs.list() with no arguments at all, so it rendered whatever the
 * endpoint's first page happened to be, with no way to reach page two and no
 * filters - and it would have tried to render the lot if the page size were
 * ever raised. Every control here goes into the query string, so the database
 * does the narrowing and the browser only ever holds the rows it is showing.
 *
 * `keepPreviousData` keeps the current page visible while the next one loads,
 * so paging does not blank the table.
 */
export default function ActivityLogPage() {
  const [page, setPage] = useState(1)
  const [filters, setFilters] = useState({
    module_name: '', action_type: '', actor: '', from: '', to: '',
  })

  /** Only non-empty filters are sent, so the URL stays readable. */
  const params = Object.fromEntries(
    Object.entries({ ...filters, page }).filter(([, v]) => v !== '' && v != null))

  const { data, isFetching } = useQuery({
    queryKey: ['activity-logs', params],
    queryFn: async () => (await activityLogs.list(params)).data,
    placeholderData: keepPreviousData,
  })

  const logs = data?.data ?? []
  const meta = data?.meta ?? {}
  const options = meta.filters ?? { modules: [], actions: [] }

  /** Changing any filter returns to the first page of the new result set. */
  const set = (key) => (e) => {
    setFilters((f) => ({ ...f, [key]: e.target.value }))
    setPage(1)
  }

  const clear = () => {
    setFilters({ module_name: '', action_type: '', actor: '', from: '', to: '' })
    setPage(1)
  }

  const active = Object.values(filters).some((v) => v !== '')

  return (
    <div>
      <h1 className="text-3xl font-bold text-maroon mb-1">Activity Log</h1>
      <p className="text-gray-500 mb-6">
        Append-only record of administrative changes &mdash; event and report lifecycle,
        access changes, attendance overrides and account administration. Routine activity
        such as sign-ins and ordinary check-ins is not recorded here; the attendance,
        registration and survey records remain the authoritative account of those.
      </p>

      {/* FILTERS. Each one is a server query, not a filter over loaded rows. */}
      <div className="eu-card p-4 mb-4 grid grid-cols-1 md:grid-cols-5 gap-3">
        <div>
          <label className="eu-label" htmlFor="log-module">Module</label>
          <select id="log-module" className="eu-input" value={filters.module_name}
                  onChange={set('module_name')}>
            <option value="">All modules</option>
            {options.modules.map((m) => <option key={m} value={m}>{m}</option>)}
          </select>
        </div>
        <div>
          <label className="eu-label" htmlFor="log-action">Action</label>
          <select id="log-action" className="eu-input" value={filters.action_type}
                  onChange={set('action_type')}>
            <option value="">All actions</option>
            {options.actions.map((a) => (
              <option key={a.value} value={a.value}>{a.label}</option>
            ))}
          </select>
        </div>
        <div>
          <label className="eu-label" htmlFor="log-actor">Actor</label>
          <input id="log-actor" className="eu-input" placeholder="Name"
                 value={filters.actor} onChange={set('actor')}/>
        </div>
        <div>
          <label className="eu-label" htmlFor="log-from">From</label>
          <input id="log-from" type="date" className="eu-input"
                 value={filters.from} onChange={set('from')}/>
        </div>
        <div>
          <label className="eu-label" htmlFor="log-to">To</label>
          <input id="log-to" type="date" className="eu-input"
                 value={filters.to} onChange={set('to')}/>
        </div>
      </div>

      <div className="flex items-center justify-between mb-2 text-xs text-gray-500">
        <span data-testid="log-count">
          {meta.total != null
            ? `${meta.total} entr${meta.total === 1 ? 'y' : 'ies'}${active ? ' matching' : ''}`
            : 'Loading…'}
          {isFetching && ' · updating…'}
        </span>
        {active && (
          <button className="text-maroon hover:underline" onClick={clear}>Clear filters</button>
        )}
      </div>

      <div className="eu-card overflow-hidden">
        <table className="w-full text-sm">
          <thead className="text-left text-xs text-gray-500 bg-gray-50">
            <tr>
              <th className="px-4 py-3">When</th><th>Actor</th><th>Action</th>
              <th>Module</th><th>Description</th><th>IP</th>
            </tr>
          </thead>
          <tbody>
            {logs.map((l) => (
              <tr key={l.log_id} className="border-t">
                <td className="px-4 py-2 text-xs text-gray-500 whitespace-nowrap">
                  {new Date(l.created_at).toLocaleString()}
                </td>
                <td className="text-gray-700">{l.actor}</td>
                {/* The readable label, with the technical code kept on the
                    element for anyone who needs it. */}
                <td className="text-maroon whitespace-nowrap" title={l.action_type}>
                  {l.action_label ?? l.action_type}
                </td>
                <td className="text-gray-600">{l.module_name}</td>
                <td className="text-gray-600">{l.description}</td>
                <td className="text-xs text-gray-400">{l.ip_address}</td>
              </tr>
            ))}
            {logs.length === 0 && !isFetching && (
              <tr><td colSpan={6} className="px-4 py-10 text-center text-gray-400">
                {active ? 'No entries match these filters.' : 'No administrative activity recorded yet.'}
              </td></tr>
            )}
          </tbody>
        </table>
      </div>

      {/* PAGINATION. The page number is a server parameter. */}
      {meta.last_page > 1 && (
        <div className="flex items-center justify-between mt-4">
          <button className="eu-btn-ghost text-xs" disabled={page <= 1}
                  onClick={() => setPage((p) => Math.max(1, p - 1))}>Previous</button>
          <span className="text-xs text-gray-500" data-testid="log-page">
            Page {meta.current_page} of {meta.last_page}
          </span>
          <button className="eu-btn-ghost text-xs" disabled={page >= meta.last_page}
                  onClick={() => setPage((p) => p + 1)}>Next</button>
        </div>
      )}
    </div>
  )
}
