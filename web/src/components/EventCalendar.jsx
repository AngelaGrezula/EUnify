import { useState } from 'react'
import { ChevronLeft, ChevronRight } from 'lucide-react'

/**
 * THE month calendar, shared by the participant dashboard and the guest
 * dashboard.
 *
 * It was lifted out of the organizer Dashboard unchanged - same grid, same
 * category colouring, same multi-day rule, same Draft/Cancelled treatment - so
 * that a guest sees the institution's calendar rather than a second, simpler
 * one built alongside it. The only things a caller varies are the data and what
 * a click is allowed to do.
 *
 * Callers supply:
 *   events          - rows carrying start_datetime, end_datetime, category,
 *                     event_status and (optionally) can_participate
 *   categories      - the admin-managed preset list, for the legend + colours
 *   onOpenEvent(e)  - open an event, or omit to make entries inert
 *   canOpenEvent(e) - defaults to "anything not explicitly locked"
 *   onSelectDay(d)  - optional; only the organizer passes this (create event)
 */

/** Zero-pads a month/day. */
export const pad = (n) => String(n).padStart(2, '0')

/** A local calendar-day key, so UTC never shifts an evening event to the next day. */
export const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`

/**
 * Colours are assigned deterministically by position, so a category keeps the
 * same colour across reloads without needing a stored colour column.
 */
export const PALETTE = ['#6B1414', '#C99A2E', '#2F7D46', '#2C5C8A', '#8B2020', '#A67D1F', '#4A0E0E', '#5B7C99']
export const colourFor = (index) => PALETTE[index % PALETTE.length]

export default function EventCalendar({
  events = [],
  categories = [],
  onOpenEvent,
  canOpenEvent = () => true,
  onSelectDay,
  legendTitle = 'Calendars Legend',
  legendNote = 'Event categories, managed by an administrator under Presets.',
  cursor: controlledCursor,
  onCursorChange,
  children,
}) {
  // The month is CONTROLLABLE. A caller that fetches one month at a time owns
  // the cursor, so moving to the next month refetches; a caller that already
  // holds every event can let the calendar keep the cursor itself.
  const [ownCursor, setOwnCursor] = useState(new Date())
  const cursor = controlledCursor ?? ownCursor
  const setCursor = (d) => (onCursorChange ? onCursorChange(d) : setOwnCursor(d))

  const [categoryFilters, setCategoryFilters] = useState([])

  const toggleCategory = (name) => setCategoryFilters((cur) =>
    cur.includes(name) ? cur.filter((c) => c !== name) : [...cur, name])

  const from = new Date(cursor.getFullYear(), cursor.getMonth(), 1)
  const to   = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0, 23, 59)

  const colourOfCategory = (name) => {
    const i = categories.findIndex((c) => c.category_name === name)
    return i === -1 ? '#B9B2AC' : colourFor(i)
  }

  // Build the 6x7 month grid.
  const firstWeekday = from.getDay()
  const daysInMonth  = to.getDate()
  const cells = [
    ...Array(firstWeekday).fill(null),
    ...Array.from({ length: daysInMonth }, (_, i) => i + 1),
  ]
  while (cells.length % 7 !== 0) cells.push(null)

  // MULTI-DAY: an event occupies EVERY day it runs, not only its start date.
  // Dates are compared as local calendar days so an evening event does not
  // slide into the next day through UTC.
  const runsOn = (e, cellDate) => {
    const key   = dayKey(cellDate)
    const start = dayKey(new Date(e.start_datetime))
    const end   = dayKey(new Date(e.end_datetime ?? e.start_datetime))
    return key >= start && key <= end
  }

  const eventsOn = (day) => {
    const cellDate = new Date(from.getFullYear(), from.getMonth(), day)
    return events
      .filter((e) => runsOn(e, cellDate))
      .filter((e) => categoryFilters.length === 0 || categoryFilters.includes(e.category))
  }

  return (
    <div className="grid grid-cols-1 xl:grid-cols-3 gap-6">
      {/* self-start stops the grid stretching this card to match the tallest
          sidebar column. Without it the calendar inherits the height of the
          announcements beside it and trails a band of empty space under the
          last week row. The grid itself is unchanged. */}
      <div className="xl:col-span-2 eu-card p-6 self-start">
        <div className="flex items-center justify-between mb-5">
          <h2 className="text-xl font-semibold">
            {cursor.toLocaleString('en-US', { month: 'long' })} {cursor.getFullYear()}
          </h2>
          <div className="flex items-center gap-2">
            <button className="p-2 border rounded-lg hover:bg-gray-50"
              onClick={() => setCursor(new Date(cursor.getFullYear(), cursor.getMonth() - 1, 1))}>
              <ChevronLeft size={16}/>
            </button>
            <button className="px-4 py-2 border rounded-lg text-sm hover:bg-gray-50"
              onClick={() => setCursor(new Date())}>Today</button>
            <button className="p-2 border rounded-lg hover:bg-gray-50"
              onClick={() => setCursor(new Date(cursor.getFullYear(), cursor.getMonth() + 1, 1))}>
              <ChevronRight size={16}/>
            </button>
          </div>
        </div>

        <div className="grid grid-cols-7 gap-1.5 text-center text-[11px] font-semibold text-gray-500 mb-2">
          {['SUN','MON','TUE','WED','THU','FRI','SAT'].map((d) => <div key={d}>{d}</div>)}
        </div>

        <div className="grid grid-cols-7 gap-1.5">
          {cells.map((day, i) => (
            <div key={i}
                 onClick={() => {
                   if (!day || !onSelectDay) return
                   onSelectDay(new Date(cursor.getFullYear(), cursor.getMonth(), day, 9, 0))
                 }}
                 className={`min-h-[86px] rounded-lg border p-1.5 text-left transition ${
                   day ? 'bg-white hover:border-maroon/40 hover:shadow-sm' : 'bg-gray-50 border-transparent'} ${
                   day && onSelectDay ? 'cursor-pointer' : ''}`}>
              {day && <div className="text-xs text-gray-600 mb-1">{day}</div>}
              {day && eventsOn(day).slice(0, 2).map((e) => {
                // A Draft is visible to staff but must never look like a normal
                // published event; a Cancelled event stays on the calendar but
                // reads as cancelled.
                const isDraft     = e.event_status === 'Draft'
                const isCancelled = e.event_status === 'Cancelled'
                const openable    = !!onOpenEvent && canOpenEvent(e)
                return (
                  <div key={e.event_id}
                       onClick={(ev) => {
                         ev.stopPropagation()
                         if (openable) onOpenEvent(e)
                       }}
                       title={`${e.title} — ${e.category ?? 'Uncategorised'} — ${e.event_status}`}
                       className={`text-[10px] leading-tight px-1.5 py-1 mb-0.5 rounded truncate transition ${
                         openable ? 'cursor-pointer hover:brightness-110 hover:ring-1 hover:ring-black/20' : ''} ${
                         !openable && onOpenEvent
                           ? 'bg-gray-100 text-gray-400 cursor-not-allowed border border-gray-300'
                         : isCancelled
                           ? 'bg-gray-200 text-gray-500 line-through'
                           : isDraft
                             ? 'bg-white border border-dashed border-gray-400 text-gray-500 italic'
                             : 'text-white font-medium'}`}
                       style={openable && !isDraft && !isCancelled
                         ? { backgroundColor: colourOfCategory(e.category) } : undefined}>
                    {!openable && onOpenEvent && <span>🔒 </span>}
                    {isDraft && <span className="font-semibold not-italic">DRAFT </span>}
                    {e.title}
                  </div>
                )
              })}
            </div>
          ))}
        </div>
      </div>

      <div className="space-y-6">
        <div className="eu-card p-6">
          <h3 className="font-semibold mb-1">{legendTitle}</h3>
          <p className="text-[11px] text-gray-500 mb-4">{legendNote}</p>
          {/* The legend doubles as a category filter. */}
          {categories.map((c, i) => {
            const active = categoryFilters.includes(c.category_name)
            return (
              <button key={c.category_id} type="button"
                      aria-pressed={active}
                      onClick={() => toggleCategory(c.category_name)}
                      className={`w-full flex items-center gap-3 mb-1.5 px-2 py-1 rounded transition ${
                        active ? 'bg-gray-100 font-semibold' : 'hover:bg-gray-50'}`}>
                <span className="w-3.5 h-3.5 rounded shrink-0" style={{ background: colourFor(i) }} />
                <span className="text-sm text-gray-700">{c.category_name}</span>
              </button>
            )
          })}
          {categoryFilters.length > 0 && (
            <button className="text-[11px] text-maroon hover:underline mt-2"
                    onClick={() => setCategoryFilters([])}>
              Clear {categoryFilters.length === 1 ? 'filter' : `all ${categoryFilters.length} filters`}
            </button>
          )}
          {categories.length === 0 && (
            <p className="text-sm text-gray-400">No event categories defined yet.</p>
          )}
        </div>

        {/* Whatever the caller wants beside the calendar: announcements for a
            participant, participation summary for a guest. */}
        {children}
      </div>
    </div>
  )
}
