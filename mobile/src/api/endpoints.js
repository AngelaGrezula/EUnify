import api from './client'

export const auth = {
  login:  (payload) => api.post('/auth/login', payload),
  // #15 - activation and recovery reuse the SAME endpoints as the web portal.
  activate: (payload) => api.post('/auth/activate', payload),
  forgot:   (email) => api.post('/auth/forgot-password', { email }),
  reset:    (payload) => api.post('/auth/reset-password', payload),
  me:     () => api.get('/auth/me'),
  logout: (refresh_token) => api.post('/auth/logout', { refresh_token }),
}

export const events = {
  list:     (params) => api.get('/events', { params: { ...params, scope: 'participant' } }),
  // Mobile is always the PARTICIPANT experience, even for a user who also
  // holds Organizer. Roles are unchanged; the client just asks for its scope.
  get:      (id) => api.get(`/events/${id}`),
  calendar: (params) => api.get('/events/calendar', { params }),
  register: (id) => api.post(`/events/${id}/register`),
  cancel:   (id) => api.delete(`/events/${id}/register`),
  sessions: (id) => api.get(`/events/${id}/sessions`),
  reference:() => api.get('/reference/events'),
}

export const attendance = {
  /**
   * Send a scanned token (or a typed short code) to the server.
   * The SERVER decides whether this counts as attendance - the app never does.
   */
  checkIn:  (payload) => api.post('/attendance/check-in', payload),
  checkOut: (session_id) => api.post('/attendance/check-out', { session_id }),
  mine:     () => api.get('/my-attendance'),
  // One page of the history, newest first: { data, meta }.
  history:  (page = 1, perPage = 10) => api.get('/my-attendance', { params: { page, per_page: perPage } }),
  dispute:  (payload) => api.post('/attendance/dispute', payload),
}

export const surveys = {
  mine:   () => api.get('/my-surveys'),
  get:    (id) => api.get(`/surveys/${id}`),
  submit: (id, answers) => api.post(`/surveys/${id}/submit`, { answers }),
}

export const notifications = {
  list:        () => api.get('/notifications'),
  unreadCount: () => api.get('/notifications/unread-count'),
  markAllRead: () => api.patch('/notifications/read-all'),
}


/**
 * Certificate of Participation.
 *
 * Eligibility is decided by the SERVER from the participant's attendance
 * record. The app never computes it, and the download endpoint takes no user
 * id, so a participant can only ever receive their own certificate.
 */
/**
 * Event reports (Sprint 4) - READ-ONLY on mobile: the library and the approved
 * report. Drafting, the Google Gemini draft, editing and approval are done on
 * the web. The Gemini API is called by the server only; no key is in this app.
 */
export const reports = {
  library: (params) => api.get('/reports', { params }),
  get:     (id) => api.get(`/reports/${id}`),
}

export const certificates = {
  eligibility: (eventId) => api.get(`/events/${eventId}/certificate/eligibility`),
  downloadUrl: (eventId) => `/events/${eventId}/certificate/download`,
  download:    (eventId) => api.get(`/events/${eventId}/certificate/download`,
                                    { responseType: 'arraybuffer' }),
}


/**
 * Guest participant API (mobile).
 *
 * Sends the GUEST token explicitly, read from SecureStore by the caller and
 * passed in. Kept apart from the university client so a university token can
 * never reach a guest endpoint, or the reverse.
 */
export const guest = {
  // STEP ONE. Locates the identity behind an email. Returns a session only for
  // an address that already has a guest profile; a new address comes back with
  // registered: false and no token.
  access:    (email) => api.post('/guest/access', { email }),
  // The ONLY call that returns a guest token. Email alone never does.
  verify:    (email, code) => api.post('/guest/verify', { email, code }),
  register:  (payload) => api.post('/guest/register', payload),
  me:        (token) => api.get('/guest/me', authFor(token)),
  logout:    (token) => api.post('/guest/logout', {}, authFor(token)),
  dashboard: (token) => api.get('/guest/dashboard', authFor(token)),
  // Discovery (everything the guest may SEE) and participation (what they may
  // JOIN) are two endpoints because they answer two different questions.
  calendar:  (token, params) => api.get('/guest/calendar', { ...authFor(token), params }),
  events:    (token) => api.get('/guest/events', authFor(token)),
  event:     (token, eventId) => api.get(`/guest/events/${eventId}`, authFor(token)),
  // Derived server-side from the guest's own participation state.
  notifications: (token) => api.get('/guest/notifications', authFor(token)),
  // Fetched as an authenticated blob: the poster route needs the guest token,
  // and a token in a query string would leak through logs and history.
  poster:    (token, eventId) => api.get(`/guest/events/${eventId}/poster`,
                                         { ...authFor(token), responseType: 'arraybuffer' }),
  registerForEvent: (token, eventId) =>
    api.post(`/guest/events/${eventId}/register`, {}, authFor(token)),

  // ATTENDANCE — the EXISTING guest routes, which have always been there and
  // which the web guest view already uses. Only these client wrappers were
  // missing, which is why the mobile guest screen had no attendance section to
  // build from. No new endpoint, no second attendance mechanism: each of these
  // is a thin entrance to the same AttendanceService the university
  // participant goes through.
  sessions: (token, eventId) => api.get(`/guest/events/${eventId}/sessions`, authFor(token)),
  checkIn:  (token, payload)   => api.post('/guest/attendance/check-in', payload, authFor(token)),
  checkOut: (token, sessionId) =>
    api.post('/guest/attendance/check-out', { session_id: sessionId }, authFor(token)),

  // Survey: the SAME surveys and service the university participant answers
  // under, reached through the guest token.
  survey:       (token, surveyId) => api.get(`/guest/surveys/${surveyId}`, authFor(token)),
  submitSurvey: (token, surveyId, answers) =>
    api.post(`/guest/surveys/${surveyId}/submit`, { answers }, authFor(token)),

  // Certificate. Eligibility is the SERVER's answer and the download carries no
  // identifier, so a guest can only ever receive their own.
  certificate: (token, eventId) =>
    api.get(`/guest/events/${eventId}/certificate`, authFor(token)),
  downloadCertificate: (token, eventId) =>
    api.get(`/guest/events/${eventId}/certificate/download`,
            { ...authFor(token), responseType: 'arraybuffer' }),
}

const authFor = (token) => (token ? { headers: { Authorization: `Bearer ${token}` } } : {})
