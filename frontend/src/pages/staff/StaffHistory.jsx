import { useEffect, useState } from 'react'
import { AlertCircle, ChevronLeft, ChevronRight, ClipboardList } from 'lucide-react'
import { Card } from '../../components/ui'
import { staffApi } from '../../lib/api'

const localDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—'

export default function StaffHistory() {
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [sessions, setSessions] = useState([])
  const [filters, setFilters] = useState({ session_id: '', date: '', gate_id: '', staff_id: '' })
  const [data, setData] = useState([])
  const [filterOptions, setFilterOptions] = useState({ gates: [], staff: [] })
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)

  useEffect(() => {
    staffApi.events().then((res) => {
      const list = res.data || []
      setEvents(list)
      setEventId(list[0] ? String(list[0].id) : '')
    }).catch((err) => setError(err.message || 'Gagal memuat event.'))
  }, [])
  useEffect(() => {
    if (!eventId) { setSessions([]); return }
    staffApi.sessions(eventId).then((res) => setSessions(res.data || [])).catch(() => setSessions([]))
  }, [eventId])
  useEffect(() => {
    if (!eventId) { setData([]); return }
    let live = true
    setLoading(true)
    setError('')
    staffApi.history({ event_id: eventId, page, ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value)) })
      .then((res) => {
        if (!live) return
        setData(res.data || [])
        setFilterOptions(res.filters || { gates: [], staff: [] })
        setMeta(res.meta || { current_page: 1, last_page: 1, total: 0 })
      })
      .catch((err) => live && setError(err.message || 'Gagal memuat riwayat.'))
      .finally(() => live && setLoading(false))
    return () => { live = false }
  }, [eventId, filters, page])

  const setFilter = (key, value) => { setFilters((current) => ({ ...current, [key]: value })); setPage(1) }

  return (
    <div className="space-y-6">
      <div><p className="text-sm font-semibold text-indigo-700">Audit kehadiran</p><h1 className="mt-1 text-2xl font-bold">Riwayat check-in</h1><p className="mt-1 text-sm text-slate-600">Data ditampilkan seperlunya; QR, email, dan nomor telepon tidak ditampilkan.</p></div>
      {!events.length && !error && <Card className="p-8 text-center"><ClipboardList className="mx-auto text-slate-400"/><p className="mt-2 font-semibold">Belum ada event yang ditugaskan</p></Card>}
      {!!events.length && <>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <label className="text-sm font-medium text-slate-700">Event<select className="input mt-1" value={eventId} onChange={(e) => { setEventId(e.target.value); setFilters({ session_id: '', date: '', gate_id: '', staff_id: '' }); setPage(1) }}>{events.map((event) => <option key={event.id} value={event.id}>{event.nama_event}</option>)}</select></label>
          <label className="text-sm font-medium text-slate-700">Sesi<select className="input mt-1" value={filters.session_id} onChange={(e) => setFilter('session_id', e.target.value)}><option value="">Semua sesi</option>{sessions.map((item) => <option key={item.id} value={item.id}>{item.label || item.nama_session}</option>)}</select></label>
          <label className="text-sm font-medium text-slate-700">Tanggal<input className="input mt-1" type="date" value={filters.date} onChange={(e) => setFilter('date', e.target.value)} /></label>
          <label className="text-sm font-medium text-slate-700">Gate<select className="input mt-1" value={filters.gate_id} onChange={(e) => setFilter('gate_id', e.target.value)}><option value="">Semua gate</option>{filterOptions.gates.map((item) => <option key={item.id} value={item.id}>{item.nama_gate}</option>)}</select></label>
          <label className="text-sm font-medium text-slate-700">Petugas<select className="input mt-1" value={filters.staff_id} onChange={(e) => setFilter('staff_id', e.target.value)}><option value="">Semua petugas</option>{filterOptions.staff.map((item) => <option key={item.id} value={item.id}>{item.nama}</option>)}</select></label>
        </div>
        {error && <div role="alert" className="flex gap-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700"><AlertCircle size={18}/>{error}</div>}
        <Card className="overflow-hidden">
          <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4"><h2 className="font-semibold">Catatan berhasil</h2><span className="text-sm text-slate-500">{loading ? 'Memuat…' : `${meta.total || 0} data`}</span></div>
          <div className="overflow-x-auto"><table className="w-full min-w-[820px] text-left text-sm"><thead className="bg-slate-50 text-slate-600"><tr><th className="px-5 py-3 font-semibold">Waktu</th><th className="px-5 py-3 font-semibold">Pemegang tiket</th><th className="px-5 py-3 font-semibold">Sesi</th><th className="px-5 py-3 font-semibold">Jenis tiket</th><th className="px-5 py-3 font-semibold">Gate</th><th className="px-5 py-3 font-semibold">Petugas</th></tr></thead><tbody>{data.map((item) => <tr key={item.id} className="border-t border-slate-100"><td className="whitespace-nowrap px-5 py-3">{localDate(item.checked_in_at)}</td><td className="px-5 py-3 font-medium">{item.nama_pemegang || '—'}</td><td className="px-5 py-3">{item.session?.label || item.session?.nama_session || '—'}</td><td className="px-5 py-3">{item.ticket_type?.nama_tiket || '—'}</td><td className="px-5 py-3">{item.gate?.nama_gate || '—'}</td><td className="px-5 py-3">{item.staff?.nama || '—'}</td></tr>)}{!loading && !data.length && <tr><td colSpan="6" className="px-5 py-10 text-center text-slate-500">Tidak ada catatan yang cocok dengan filter.</td></tr>}</tbody></table></div>
          <div className="flex items-center justify-between border-t border-slate-200 px-5 py-3 text-sm"><span className="text-slate-500">Halaman {meta.current_page || 1} dari {meta.last_page || 1}</span><div className="flex gap-2"><button type="button" className="inline-flex min-h-9 items-center gap-1 rounded-md border border-slate-300 px-3 disabled:opacity-40" disabled={page <= 1 || loading} onClick={() => setPage((n) => Math.max(1, n - 1))}><ChevronLeft size={16}/>Sebelumnya</button><button type="button" className="inline-flex min-h-9 items-center gap-1 rounded-md border border-slate-300 px-3 disabled:opacity-40" disabled={page >= (meta.last_page || 1) || loading} onClick={() => setPage((n) => n + 1)}>Berikutnya<ChevronRight size={16}/></button></div></div>
        </Card>
      </>}
    </div>
  )
}
