/**
 * Report labels, shared by the event's Narrative Report tab and the global
 * Reports library so the two never describe the same state differently.
 */
export const REPORT_STATUS_STYLE = {
  Draft:     'bg-amber-100 text-amber-800',
  Finalized: 'bg-green-100 text-green-700',
  Archived:  'bg-gray-200 text-gray-700',
}

/** "Finalized" is the organizer's approval; say both words. */
export const reportStatusLabel = (s) => (s === 'Finalized' ? 'Finalized · Approved' : s)

export const versionSourceLabel = (source) =>
  source === 'AIGenerated' ? 'Google Gemini draft (not yet reviewed)' : 'Organizer-saved'
