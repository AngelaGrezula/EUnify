import api from './client'

/** Thin wrappers so screens never hand-write URLs. */
export const auth = {
  login:    (payload) => api.post('/auth/login', payload),
  me:       () => api.get('/auth/me'),
  logout:   (refresh_token) => api.post('/auth/logout', { refresh_token }),
  logoutAll:() => api.post('/auth/logout-all'),
  activate: (payload) => api.post('/auth/activate', payload),
  forgot:   (email) => api.post('/auth/forgot-password', { email }),
  reset:    (payload) => api.post('/auth/reset-password', payload),
  changePassword: (payload) => api.post('/auth/change-password', payload),
}

export const users = {
  list:      (params) => api.get('/users', { params }),
  // Restricted picker lookup (name / department / classification only).
  // Available to organizers; GET /users remains administrator-only.
  lookup:    (search) => api.get('/users/lookup', { params: { search } }),
  create:    (payload) => api.post('/users', payload),
  update:    (id, payload) => api.patch(`/users/${id}`, payload),
  status:    (id, account_status) => api.patch(`/users/${id}/status`, { account_status }),
  resetPass: (id) => api.post(`/users/${id}/reset-password`),
  roles:     (id, role_ids) => api.put(`/users/${id}/roles`, { role_ids }),
  remove:    (id) => api.delete(`/users/${id}`),
  /** Dry run: validates the CSV and reports counts without creating anyone. */
  importPreview: (file) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post('/users/import/preview', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  importCommit: (file) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post('/users/import', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  uploadAvatar: (id, file) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post(`/users/${id}/avatar`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  avatar:    (id) => api.get(`/users/${id}/avatar`, { responseType: 'blob' }),
  deleteAvatar: (id) => api.delete(`/users/${id}/avatar`),
  regenerateActivation: (id) => api.post(`/users/${id}/regenerate-activation`),
  reference: () => api.get('/reference/users'),
}

export const events = {
  // Web is the STAFF experience: a user who also holds Participant still gets
  // the organizer/administrator listing here. The mobile app asks for
  // scope=participant instead.
  list:       (params) => api.get('/events', { params }),
  calendar:   (params) => api.get('/events/calendar', { params }),
  get:        (id) => api.get(`/events/${id}`),
  create:     (payload) => api.post('/events', payload),
  update:     (id, payload) => api.patch(`/events/${id}`, payload),
  publish:    (id) => api.post(`/events/${id}/publish`),
  status:     (id, event_status) => api.post(`/events/${id}/status`, { event_status }),
  remove:     (id) => api.delete(`/events/${id}`),
  conflicts:  (payload) => api.post('/events/check-conflicts', payload),
  reference:  () => api.get('/reference/events'),
  collaborators: (id) => api.get(`/events/${id}/collaborators`),
  addCollaborator: (id, payload) => api.post(`/events/${id}/collaborators`, payload),
  removeCollaborator: (id, cid) => api.delete(`/events/${id}/collaborators/${cid}`),
  // Delete the association once it is already Revoked/Declined.
  purgeCollaborator:  (id, cid) => api.delete(`/events/${id}/collaborators/${cid}/purge`),
  // Accept or decline a collaboration invitation. action = 'accept' | 'decline'
  respondCollaboration: (collaboratorId, action) =>
    api.post(`/collaborations/${collaboratorId}/respond`, { action }),
  respond:    (cid, action) => api.post(`/collaborations/${cid}/respond`, { action }),
  programItems: (id) => api.get(`/events/${id}/program-items`),
  addProgramItem: (id, payload) => api.post(`/events/${id}/program-items`, payload),
  updateProgramItem: (id, itemId, payload) => api.put(`/events/${id}/program-items/${itemId}`, payload),
  deleteProgramItem: (id, itemId) => api.delete(`/events/${id}/program-items/${itemId}`),
  register:   (id) => api.post(`/events/${id}/register`),
  cancelRegistration: (id) => api.delete(`/events/${id}/register`),
  registrations: (id) => api.get(`/events/${id}/registrations`),
  externals:  (id) => api.get(`/events/${id}/external-participants`),
  addExternal:(id, payload) => api.post(`/events/${id}/external-participants`, payload),
  deleteAttachment: (attachmentId) => api.delete(`/attachments/${attachmentId}`),
  // Policy-gated stream. Returns a blob; never a public URL.
  downloadAttachment: (attachmentId) =>
    api.get(`/attachments/${attachmentId}/download`, { responseType: 'blob' }),
  // Attachments are UPLOAD-ONLY. The system stores files and reads nothing
  // from them - there is no budget parsing or calculation anywhere.
  upload: (id, file, purpose) => {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('purpose', purpose)
    return api.post(`/events/${id}/attachments`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
  },
}

export const attendance = {
  /** Upload a platform report. dryRun previews without writing. */
  importOnline: (eventId, file, dryRun = false) => {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('platform', 'zoom')
    fd.append('dry_run', dryRun ? '1' : '0')
    return api.post(`/events/${eventId}/online-attendance`, fd,
      { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  sessions:      (eventId) => api.get(`/events/${eventId}/sessions`),
  createSession: (eventId, payload) => api.post(`/events/${eventId}/sessions`, payload),
  updateSession: (sid, payload) => api.patch(`/sessions/${sid}`, payload),
  deleteSession: (sid) => api.delete(`/sessions/${sid}`),
  open:          (sid) => api.post(`/sessions/${sid}/open`),
  close:         (sid) => api.post(`/sessions/${sid}/close`),
  qr:            (sid) => api.get(`/sessions/${sid}/qr`),
  // Paged roster: { page, per_page, search, status, flagged }.
  records:       (sid, params) => api.get(`/sessions/${sid}/records`, { params }),
  // Organizer correction of check-in / check-out times (manageAttendance).
  correctTimes:  (rid, payload) => api.post(`/attendance/${rid}/correct-times`, payload),
  live:          (sid) => api.get(`/sessions/${sid}/live`),
  manual:        (sid, payload) => api.post(`/sessions/${sid}/manual`, payload),
  adjust:        (rid, payload) => api.post(`/attendance/${rid}/adjust`, payload),
  // A participant's own attendance history. Existing backend route
  // GET /my-attendance - it simply had no web binding.
  mine:          () => api.get('/my-attendance'),
  // Participant check-in. Same endpoint and same validation the mobile app
  // uses - the browser scanner is another client of it, not a second system.
  checkIn:       (payload) => api.post('/attendance/check-in', payload),
  // Per-session check-out. Identical contract to the mobile client:
  // POST /attendance/check-out with the session_id in the body.
  checkOut:      (session_id) => api.post('/attendance/check-out', { session_id }),
}

export const surveys = {
  templates:  () => api.get('/survey-templates'),
  forEvent:   (eventId) => api.get(`/events/${eventId}/surveys`),
  create:     (eventId, payload) => api.post(`/events/${eventId}/surveys`, payload),
  get:        (id) => api.get(`/surveys/${id}`),
  addQuestion:(id, payload) => api.post(`/surveys/${id}/questions`, payload),
  updateQuestion: (id, qid, payload) => api.put(`/surveys/${id}/questions/${qid}`, payload),
  deleteQuestion: (id, qid) => api.delete(`/surveys/${id}/questions/${qid}`),
  open:       (id) => api.post(`/surveys/${id}/open`),
  close:      (id) => api.post(`/surveys/${id}/close`),
  results:    (id) => api.get(`/surveys/${id}/results`),
  // #6 - individual responses, one page at a time. No filters by design.
  requestAccess:   (id, reason) => api.post(`/surveys/${id}/request-access`, { reason }),
  myAccessRequest: (id) => api.get(`/surveys/${id}/my-access-request`),
  accessRequests:  (id) => api.get(`/surveys/${id}/access-requests`),
  resolveAccess:   (id, reqId, action) =>
                     api.post(`/surveys/${id}/access-requests/${reqId}/resolve`, { action }),
  responses:  (id, page = 1, perPage = 10) =>
                api.get(`/surveys/${id}/responses`, { params: { page, per_page: perPage } }),
  submit:     (id, answers) => api.post(`/surveys/${id}/submit`, { answers }),
}

export const notifications = {
  list:        () => api.get('/notifications'),
  unreadCount: () => api.get('/notifications/unread-count'),
  markAllRead: () => api.patch('/notifications/read-all'),
  markRead:    (id) => api.patch(`/notifications/${id}/read`),
}

export const activityLogs = { list: (params) => api.get('/activity-logs', { params }) }

/**
 * Administrator-managed institution presets.
 * preset = 'event-categories' | 'venues' | 'collaborator-types'
 *        | 'departments' | 'classifications'
 */
export const presets = {
  list:   (preset) => api.get(`/presets/${preset}`),
  create: (preset, payload) => api.post(`/presets/${preset}`, payload),
  update: (preset, id, payload) => api.patch(`/presets/${preset}/${id}`, payload),
  remove: (preset, id) => api.delete(`/presets/${preset}/${id}`),
}


/** Survey templates: system (admin-managed) and organizer-owned. */
export const surveyTemplates = {
  list:      () => api.get('/survey-templates'),
  get:       (id) => api.get(`/survey-templates/${id}`),
  create:    (payload) => api.post('/survey-templates', payload),
  update:    (id, payload) => api.patch(`/survey-templates/${id}`, payload),
  remove:    (id) => api.delete(`/survey-templates/${id}`),
  addQuestion:    (id, payload) => api.post(`/survey-templates/${id}/questions`, payload),
  updateQuestion: (id, qid, payload) => api.patch(`/survey-templates/${id}/questions/${qid}`, payload),
  deleteQuestion: (id, qid) => api.delete(`/survey-templates/${id}/questions/${qid}`),
  duplicate: (id, template_name) => api.post(`/survey-templates/${id}/duplicate`, { template_name }),
  applyTo:   (id, surveyId) => api.post(`/survey-templates/${id}/apply/${surveyId}`),
  saveSurveyAs: (surveyId, payload) => api.post(`/surveys/${surveyId}/save-as-template`, payload),
}

/** Event reports - an operational listing, not analytics. */
/** Online attendance report import (Online / Hybrid events). */
export const onlineAttendance = {
  imports: (eventId) => api.get(`/events/${eventId}/online-attendance`),
}

export const reports = {
  events: (params) => api.get('/reports/events', { params }),
}

/**
 * Event reports (Sprint 4): library, analytics, Google Gemini draft, organizer
 * review and approval, PDF. The Gemini API is called by the SERVER only - no
 * key ever reaches this client.
 */
export const eventReports = {
  library:    (params) => api.get('/reports', { params }),
  candidates: () => api.get('/reports/candidates'),
  forEvent:   (eventId) => api.get(`/events/${eventId}/report`),
  start:      (eventId) => api.post(`/events/${eventId}/report`),
  get:        (id) => api.get(`/reports/${id}`),
  version:    (id, versionId) => api.get(`/reports/${id}/versions/${versionId}`),
  // A third-party AI call can take a while; allow for it.
  // requestId: an idempotency key - the same key never produces a second draft.
  generate:   (id, requestId) => api.post(`/reports/${id}/generate`, requestId ? { request_id: requestId } : {}, { timeout: 90000 }),
  save:       (id, narrative, baseVersionId) =>
    api.post(`/reports/${id}/versions`, { narrative, base_version_id: baseVersionId }),
  restore:    (id, versionId, baseVersionId) =>
    api.post(`/reports/${id}/versions/${versionId}/restore`, { base_version_id: baseVersionId }),
  finalize:   (id) => api.post(`/reports/${id}/finalize`),
  reopen:     (id) => api.post(`/reports/${id}/reopen`),
  archive:    (id) => api.post(`/reports/${id}/archive`),
  unarchive:  (id) => api.post(`/reports/${id}/unarchive`),
  pdf:        (id) => api.get(`/reports/${id}/pdf`, { responseType: 'blob' }),
}

/** Certificate of Participation. */
export const certificates = {
  get:         (eventId) => api.get(`/events/${eventId}/certificate`),
  toggle:      (eventId, enabled) => api.post(`/events/${eventId}/certificate/toggle`, { enabled }),
  update:      (eventId, payload) => api.patch(`/events/${eventId}/certificate`, payload),
  uploadTemplate: (eventId, file) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post(`/events/${eventId}/certificate/template`, fd,
      { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  preview:     (eventId, sample_name) => api.post(`/events/${eventId}/certificate/preview`,
                 { sample_name }, { responseType: 'blob' }),
  eligibility: (eventId) => api.get(`/events/${eventId}/certificate/eligibility`),
  download:    (eventId) => api.get(`/events/${eventId}/certificate/download`, { responseType: 'blob' }),
}

/** Server-side limits the UI must respect rather than assume. */
export const config = {
  uploadLimits: () => api.get('/config/upload-limits'),
}


/**
 * Guest participant API.
 *
 * Uses its own Authorization header sourced from the GUEST token. Deliberately
 * separate from the university client: a page must never send a university
 * token to a guest endpoint, or the reverse.
 */
const guestAuth = () => {
  const token = localStorage.getItem('eunify_guest_token')
  return token ? { headers: { Authorization: `Bearer ${token}` } } : {}
}

export const guest = {
  // STEP ONE. Locates the identity behind an email. Returns a session only for
  // an address that already has a guest profile; a new address comes back with
  // registered: false and no token.
  access:           (email) => api.post('/guest/access', { email }),
  // The ONLY call that returns a guest token. Email alone never does.
  verify:           (email, code) => api.post('/guest/verify', { email, code }),
  register:         (payload) => api.post('/guest/register', payload),
  // Discovery (everything the guest may SEE) and participation (what they may
  // JOIN) are two endpoints because they answer two different questions.
  calendar:         (params) => api.get('/guest/calendar', { ...guestAuth(), params }),
  events:           () => api.get('/guest/events', guestAuth()),
  event:            (eventId) => api.get(`/guest/events/${eventId}`, guestAuth()),
  // ATTENDANCE — the same AttendanceService as the participant routes, reached
  // through the guest's own session. Online events use none of this: the
  // organizer's report establishes attendance.
  sessions:         (eventId) => api.get(`/guest/events/${eventId}/sessions`, guestAuth()),
  checkIn:          (payload) => api.post('/guest/attendance/check-in', payload, guestAuth()),
  checkOut:         (session_id) => api.post('/guest/attendance/check-out',
                                             { session_id }, guestAuth()),
  // Fetched as an authenticated blob rather than exposed as a URL: the poster
  // route needs the guest token, and a token in a query string would leak
  // through browser history, referrers and server logs.
  poster:           (eventId) => api.get(`/guest/events/${eventId}/poster`,
                                         { ...guestAuth(), responseType: 'blob' }),
  survey:           (surveyId) => api.get(`/guest/surveys/${surveyId}`, guestAuth()),
  submitSurvey:     (surveyId, answers) =>
                      api.post(`/guest/surveys/${surveyId}/submit`, { answers }, guestAuth()),
  me:               () => api.get('/guest/me', guestAuth()),
  logout:           () => api.post('/guest/logout', {}, guestAuth()),
  dashboard:        () => api.get('/guest/dashboard', guestAuth()),
  registerForEvent: (eventId) => api.post(`/guest/events/${eventId}/register`, {}, guestAuth()),
  certificate:      (eventId) => api.get(`/guest/events/${eventId}/certificate`, guestAuth()),
  downloadCertificate: (eventId) => api.get(`/guest/events/${eventId}/certificate/download`,
                                            { ...guestAuth(), responseType: 'blob' }),
}
