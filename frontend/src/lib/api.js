const BASE = import.meta.env.VITE_API_URL || '/api'
const TOKEN_KEY = 'nontix.token'

let token = typeof localStorage !== 'undefined' ? localStorage.getItem(TOKEN_KEY) : null

export function setToken(value) {
  token = value || null
  // Token baru = sesi baru; pemberitahuan "sesi berakhir" boleh muncul lagi
  // kalau nanti berakhir untuk kedua kalinya.
  if (value) sudahDiberitahukan = false
  if (typeof localStorage === 'undefined') return
  if (value) localStorage.setItem(TOKEN_KEY, value)
  else localStorage.removeItem(TOKEN_KEY)
}

export function getToken() {
  return token
}

export class ApiError extends Error {
  constructor(message, status, errors, code) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.errors = errors || null
    this.code = code || null
  }
}

// ── Fase 2: sesi berakhir di tengah pemakaian ───────────────────────────────
// Transport inilah yang paling tahu kapan server menolak token (401). Ia TIDAK
// mengalihkan halaman sendiri: AuthProvider berada di luar BrowserRouter
// (lihat App.jsx), jadi tidak bisa memakai useNavigate. Yang dikerjakan di sini
// hanya membuang token + memberi tahu AuthContext; ProtectedRoute yang lalu
// mengalihkan ke halaman masuk, dan halaman masuk membaca alasannya.
//
// Dua penjagaan penting:
//   1. Hanya request terautentikasi yang dihitung. Login dengan sandi salah
//      juga membalas 401 — itu bukan sesi berakhir, jangan sampai halaman
//      masuk berkedip "sesi berakhir" saat pengguna salah ketik sandi.
//   2. /auth/logout dikecualikan, supaya keluar secara sengaja tidak
//      memunculkan pemberitahuan.
const SESI_BERAKHIR_KEY = 'nontix.sesiBerakhir'

let pendengarSesiBerakhir = null
let sudahDiberitahukan = false

export function setPendengarSesiBerakhir(fn) {
  pendengarSesiBerakhir = fn
}

/** Alasan sesi berakhir ('idle' | 'lain'); dibaca SEKALI lalu dihapus. */
export function ambilAlasanSesiBerakhir() {
  if (typeof sessionStorage === 'undefined') return null
  const alasan = sessionStorage.getItem(SESI_BERAKHIR_KEY)
  if (alasan !== null) sessionStorage.removeItem(SESI_BERAKHIR_KEY)
  return alasan
}

function tandaiSesiBerakhir(code) {
  if (typeof sessionStorage === 'undefined') return
  sessionStorage.setItem(SESI_BERAKHIR_KEY, code === 'SESSION_IDLE_EXPIRED' ? 'idle' : 'lain')
}

function tanganiSesiBerakhir(code) {
  // Banyak request bisa gagal 401 bersamaan; cukup ditangani sekali.
  if (sudahDiberitahukan) return
  sudahDiberitahukan = true
  setToken(null)
  tandaiSesiBerakhir(code)
  if (pendengarSesiBerakhir) pendengarSesiBerakhir({ code })
}

function query(params) {
  if (!params) return ''
  const entries = Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== '')
  if (!entries.length) return ''
  return '?' + new URLSearchParams(entries).toString()
}

async function request(path, { method = 'GET', body, auth = true } = {}) {
  const headers = { Accept: 'application/json' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (auth && token) headers.Authorization = `Bearer ${token}`

  let res
  try {
    res = await fetch(`${BASE}${path}`, {
      method,
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch (err) {
    throw new ApiError('Tidak dapat terhubung ke server.', 0, null)
  }

  const text = await res.text()
  let data = null
  if (text) {
    try {
      data = JSON.parse(text)
    } catch {
      data = text
    }
  }

  if (!res.ok) {
    const message = data?.message || (typeof data === 'string' ? data : 'Terjadi kesalahan.')
    const code = data?.code || null
    if (res.status === 401 && auth && token && path !== '/auth/logout') {
      tanganiSesiBerakhir(code)
    }
    throw new ApiError(message, res.status, data?.errors || null, code)
  }

  return data
}

async function upload(path, file, extra = {}, auth = true) {
  const form = new FormData()
  form.append('file', file)
  Object.entries(extra).forEach(([key, value]) => form.append(key, value))

  const headers = { Accept: 'application/json' }
  if (auth && token) headers.Authorization = `Bearer ${token}`

  let res
  try {
    res = await fetch(`${BASE}${path}`, { method: 'POST', headers, body: form })
  } catch {
    throw new ApiError('Tidak dapat terhubung ke server.', 0, null)
  }

  const text = await res.text()
  let data = null
  if (text) {
    try {
      data = JSON.parse(text)
    } catch {
      data = text
    }
  }

  if (!res.ok) {
    const message = data?.message || (typeof data === 'string' ? data : 'Gagal mengunggah file.')
    const code = data?.code || null
    if (res.status === 401 && auth && token) {
      tanganiSesiBerakhir(code)
    }
    throw new ApiError(message, res.status, data?.errors || null, code)
  }

  return data
}

// ── Unduh berkas (PDF/CSV) ──────────────────────────────────────────────────
// Tidak memakai request() karena balasannya biner, bukan JSON. Tetap memakai
// token yang sama supaya sesi berakhir tertangani seperti request lain.
// Mengembalikan { blob, namaFile } — pemanggil yang memutuskan cara menyimpan.
async function unduhBerkas(path, opts = {}) {
  const auth = opts.auth !== false
  const headers = { Accept: 'application/pdf, text/csv, */*' }
  if (auth && token) headers.Authorization = `Bearer ${token}`

  let res
  try {
    res = await fetch(`${BASE}${path}`, { headers })
  } catch {
    throw new ApiError('Tidak dapat terhubung ke server.', 0, null)
  }

  if (!res.ok) {
    // Galat tetap dikirim server sebagai JSON, bukan sebagai berkas.
    let pesan = 'Gagal mengunduh berkas.'
    let code = null
    try {
      const data = await res.json()
      pesan = data?.message || pesan
      code = data?.code || null
    } catch {
      /* balasan bukan JSON — pakai pesan bawaan */
    }
    if (res.status === 401 && auth && token) tanganiSesiBerakhir(code)
    throw new ApiError(pesan, res.status, null, code)
  }

  // Nama berkas diambil dari header supaya penamaan tetap ditentukan server.
  //
  // Urutan penting: filename* (RFC 5987) memuat nama UTF-8 sebenarnya, jadi
  // harus didahulukan. Header lama hanya punya filename biasa.
  // Catatan: header ini baru terbaca kalau server mengirim
  // Access-Control-Expose-Headers pada respons lintas origin.
  const disposisi = res.headers.get('Content-Disposition') || ''
  const utf8 = disposisi.match(/filename\*\s*=\s*(?:UTF-8'')?([^;]+)/i)
  const biasa = disposisi.match(/filename\s*=\s*"?([^";]+)"?/i)

  let namaFile = 'unduhan'
  if (utf8) {
    try {
      namaFile = decodeURIComponent(utf8[1].trim().replace(/^"|"$/g, ''))
    } catch {
      /* nama tidak ter-encode — pakai cadangan di bawah */
    }
  } else if (biasa) {
    namaFile = biasa[1].trim()
  }

  return { blob: await res.blob(), namaFile }
}

export const api = {
  get: (path, opts) => request(path, { ...opts }),
  unduh: (path, opts) => unduhBerkas(path, opts),
  post: (path, body, opts) => request(path, { method: 'POST', body, ...opts }),
  put: (path, body, opts) => request(path, { method: 'PUT', body, ...opts }),
  delete: (path, opts) => request(path, { method: 'DELETE', ...opts }),
}

export const authApi = {
  login: (payload) => api.post('/auth/login', payload, { auth: false }),
  registerPartner: (payload) => api.post('/auth/partner/register', payload, { auth: false }),
  me: () => api.get('/auth/me'),
  logout: () => api.post('/auth/logout'),
}

export const publicApi = {
  events: (params) => api.get(`/events${query(params)}`, { auth: false }),
  event: (slug) => api.get(`/events/${slug}`, { auth: false }),
  checkoutTicket: (eventSlug, ticketSlug) => api.get(`/events/${eventSlug}/tiket/${ticketSlug}`, { auth: false }),
  validateVoucher: (payload) => api.post('/vouchers/validate', payload, { auth: false }),
  createOrder: (payload) => api.post('/orders', payload, { auth: false }),
  order: (kode) => api.get(`/orders/${kode}`, { auth: false }),
  tickets: (params) => api.get(`/tickets${query(params)}`, { auth: false }),
  resendTicket: (payload) => api.post('/tickets/resend', payload, { auth: false }),
  // Addon: validasi kode pesanan induk, lalu buat pesanan addon tertaut.
  validateAddonCode: (payload) => api.post('/addons/validate', payload, { auth: false }),
  createAddon: (payload) => api.post('/addons', payload, { auth: false }),
  payFake: (kode) => api.get(`/payments/${kode}/fake`, { auth: false }),
  paymentStatus: (kode) => api.get(`/payments/${kode}/status`, { auth: false }),
  syncPayment: (kode) => api.get(`/payments/${kode}/sync`, { auth: false }),
  gateways: () => api.get('/payments/gateways', { auth: false }),
}

export const staffApi = {
  profile: () => api.get('/staff/profile'),
  events: () => api.get('/staff/events'),
  dashboard: (params) => api.get(`/staff/dashboard${query(params)}`),
  sessions: (eventId) => api.get(`/staff/scan/sessions/${eventId}`),
  scan: (payload) => api.post('/staff/scan', payload),
  history: (params) => api.get(`/staff/history${query(params)}`),
}

export const partnerApi = {
  staffSessionOptions: () => api.get('/partner/staff-session-options'),
  events: () => api.get('/partner/events'),
  event: (id) => api.get(`/partner/events/${id}`),
  createEvent: (payload) => api.post('/partner/events', payload),
  updateEvent: (id, payload) => api.put(`/partner/events/${id}`, payload),
  deleteEvent: (id) => api.delete(`/partner/events/${id}`),
  createSession: (eventId, payload) => api.post(`/partner/events/${eventId}/sessions`, payload),
  updateSession: (eventId, sessionId, payload) => api.put(`/partner/events/${eventId}/sessions/${sessionId}`, payload),
  deleteSession: (eventId, sessionId) => api.delete(`/partner/events/${eventId}/sessions/${sessionId}`),

  ticketTypes: (params) => api.get(`/partner/ticket-types${query(params)}`),
  createTicketType: (payload) => api.post('/partner/ticket-types', payload),
  updateTicketType: (id, payload) => api.put(`/partner/ticket-types/${id}`, payload),
  deleteTicketType: (id) => api.delete(`/partner/ticket-types/${id}`),
  syncTicketSessions: (id, sessionIds) => api.put(`/partner/ticket-types/${id}/sessions`, { session_ids: sessionIds }),

  vouchers: () => api.get('/partner/vouchers'),
  createVoucher: (payload) => api.post('/partner/vouchers', payload),
  updateVoucher: (id, payload) => api.put(`/partner/vouchers/${id}`, payload),
  deleteVoucher: (id) => api.delete(`/partner/vouchers/${id}`),

  gates: () => api.get('/partner/gates'),
  createGate: (payload) => api.post('/partner/gates', payload),
  updateGate: (id, payload) => api.put(`/partner/gates/${id}`, payload),
  deleteGate: (id) => api.delete(`/partner/gates/${id}`),

  staffs: () => api.get('/partner/staffs'),
  createStaff: (payload) => api.post('/partner/staffs', payload),
  updateStaff: (id, payload) => api.put(`/partner/staffs/${id}`, payload),
  deleteStaff: (id) => api.delete(`/partner/staffs/${id}`),

  formFields: (params) => api.get(`/partner/form-fields${query(params)}`),
  createFormField: (payload) => api.post('/partner/form-fields', payload),
  updateFormField: (id, payload) => api.put(`/partner/form-fields/${id}`, payload),
  deleteFormField: (id) => api.delete(`/partner/form-fields/${id}`),

  seatPlan: (eventId) => api.get(`/partner/events/${eventId}/seat-plan`),
  saveSeatPlan: (eventId, payload) => api.put(`/partner/events/${eventId}/seat-plan`, payload),

  profile: () => api.get('/partner/profile'),
  updateProfile: (payload) => api.put('/partner/profile', payload),
  updateLegal: (payload) => api.put('/partner/profile/legal', payload),

  analytics: (params) => api.get(`/partner/analytics${query(params)}`),
  buyers: () => api.get('/partner/buyers'),
  ticketCancellationList: (eventId, query) => api.get(`/partner/ticket-cancellations/${eventId}?query=${encodeURIComponent(query)}`),
  cancelTickets: (eventId, payload) => api.post(`/partner/ticket-cancellations/${eventId}`, payload),
  retryCancellationEmail: (eventId, id) => api.post(`/partner/ticket-cancellations/${eventId}/retry/${id}`),
  resendTicket: (orderId) => api.post(`/partner/orders/${orderId}/resend`),
  // Riwayat pengiriman email pesanan + jalur darurat kirim ke alamat lain.
  riwayatEmail: (orderId) => api.get(`/partner/orders/${orderId}/emails`),
  kirimEmailAlternatif: (orderId, payload) => api.post(`/partner/orders/${orderId}/email-alternatif`, payload),
  // Penjualan manual (OTS/tunai/transfer): langsung lunas + QR + email.
  buatOrderManual: (payload) => api.post('/partner/manual-orders', payload),
  finance: () => api.get('/partner/finance'),
  /** Laporan keuangan PDF — mengembalikan { blob, namaFile }. */
  financePdf: () => api.unduh('/partner/finance/pdf'),
  // Laporan data pembeli: berkas PDF, bukan JSON — memakai jalur unduh yang sama.
  buyersPdf: () => api.unduh('/partner/buyers/pdf'),
  sales: () => api.get('/partner/sales'),

  payouts: () => api.get('/partner/payouts'),
  createPayout: (payload) => api.post('/partner/payouts', payload),
  cancelPayout: (id) => api.delete(`/partner/payouts/${id}`),

  upload: (file, folder) => upload('/partner/uploads', file, folder ? { folder } : {}),

  scanSessions: (eventId) => api.get(`/partner/scan/sessions/${eventId}`),
  updateCheckinSchedule: (eventId, payload) => api.put(`/partner/scan/sessions/${eventId}/jadwal`, payload),
  scan: (payload) => api.post('/partner/scan', payload),
  attendance: (params) => api.get(`/partner/attendance${query(params)}`),
}

export const adminApi = {
  dashboard: (params) => api.get(`/admin/dashboard${query(params)}`),
  partners: () => api.get('/admin/partners'),
  partner: (id) => api.get(`/admin/partners/${id}`),
  updatePartner: (id, payload) => api.put(`/admin/partners/${id}`, payload),
  events: () => api.get('/admin/events'),
  revenue: (params) => api.get(`/admin/revenue${query(params)}`),
  reports: (params) => api.get(`/admin/reports${query(params)}`),
  payouts: () => api.get('/admin/payouts'),
  updatePayout: (id, payload) => api.put(`/admin/payouts/${id}`, payload),
  upload: (file) => upload('/admin/uploads', file),
  paymentSettings: () => api.get('/admin/payment-settings'),
  updatePaymentSettings: (payload) => api.put('/admin/payment-settings', payload),
}
