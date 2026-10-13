/**
 * SERVER-SIDE PAGINATION CONTROLS.
 *
 * Renders what the API's `meta` reports - current_page, last_page, total,
 * per_page, from, to - and nothing it does not. Used by the events list, the
 * user accounts list and the attendance roster so the three read the same.
 */
export default function Pagination({ meta, onPage, noun = 'results', pageSizes, perPage, onPerPage }) {
  if (!meta) return null
  const page = meta.current_page ?? 1
  const last = Math.max(1, meta.last_page ?? 1)
  const total = meta.total ?? 0
  const from = meta.from ?? (total ? 1 : 0)
  const to = meta.to ?? Math.min(total, page * (meta.per_page ?? total))

  return (
    <div className="flex items-center justify-between gap-3 flex-wrap text-xs text-gray-600 py-3"
         data-testid="pagination">
      <span data-testid="pagination-summary">
        {total === 0 ? `No ${noun}` : `Showing ${from}–${to} of ${total} ${noun}`}
        {last > 1 && <> · Page {page} of {last}</>}
      </span>
      <span className="flex items-center gap-2">
        {pageSizes && onPerPage && (
          <label className="flex items-center gap-1">
            Per page
            <select className="eu-input py-1 text-xs w-auto" value={perPage}
                    onChange={(e) => onPerPage(Number(e.target.value))}>
              {pageSizes.map((n) => <option key={n} value={n}>{n}</option>)}
            </select>
          </label>
        )}
        <button className="eu-btn-ghost text-xs py-1" disabled={page <= 1}
                onClick={() => onPage(page - 1)}>‹ Previous</button>
        <button className="eu-btn-ghost text-xs py-1" disabled={page >= last}
                onClick={() => onPage(page + 1)}>Next ›</button>
      </span>
    </div>
  )
}
