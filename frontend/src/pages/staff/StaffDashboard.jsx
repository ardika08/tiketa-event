import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertCircle, CheckCircle2, CircleDashed, QrCode, Users } from 'lucide-react'
import { Card } from '../../components/ui'
import { staffApi } from '../../lib/api'

const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value || 0))

export default function StaffDashboard() {
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [sessions, setSessions] = useState([])
  const [sessionId, setSessionId] = useState('')
  const [summary, setSummary] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    staffApi.events().then((res) => {
      const list = res.data || []
      setEvents(list)
      setEventId(list[0] ? String(list[0].id) : '')
    }).catch((err) => setError(err.message || 'Gagal memuat daftar event.'))
  }, [])

  useEffect(() => {
    if (!eventId) { setSessions([]); return }
    staffApi.sessions(eventId).then((res) => setSessions(res.data || [])).catch(() => setSessions([]))
  }, [eventId])

  useEffect(() => {
    if (!eventId) { setSummary(null); setLoading(false); return }
    let live = true
    setLoading(true)
    setError('')
    staffApi.dashboard({ event_id: eventId, ...(sessionId ? { session_id: sessionId } : {}) })
      .then((res) => live && setSummary(res))
      .catch((err) => live && setError(err.message || 'Gagal memuat ringkasan kehadiran.'))
      .finally(() => live && setLoading(false))
    return () => { live = false }
  }, [eventId, sessionId])

  const stats = useMemo(() => [
    { label: 'Tiket valid', value: summary?.total, icon: Users, color: 'text-indigo-700 bg-indigo-50' },
    { label: 'Sudah check-in', value: summary?.hadir, icon: CheckCircle2, color: 'text-emerald-700 bg-emerald-50' },
    { label: 'Belum check-in', value: summary?.belum_hadir, icon: CircleDashed, color: 'text-amber-700 bg-amber-50' },
  ], [summary])

  return (
    <div className="space-y-6">
      <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
        <div><p className="text-sm font-semibold text-indigo-700">Ringkasan</p><h1 className="mt-1 text-2xl font-bold">Kehadiran event</h1><p className="mt-1 text-sm text-slate-600">Pantau tiket yang sudah dan belum check-in.</p></div>
        <Link to="/staff/scan" className="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-indigo-700 px-4 py-2.5 font-semibold text-white hover:bg-indigo-800"><QrCode size={18} /> Buka scanner</Link>
      </div>
      {events.length > 0 && <div className="grid gap-3 sm:grid-cols-2">
        <label className="text-sm font-medium text-slate-700">Event<select className="input mt-1" value={eventId} onChange={(e) => { setEventId(e.target.value); setSessionId('') }}><option value="">Pilih event</option>{events.map((event) => <option key={event.id} value={event.id}>{event.nama_event}</option>)}</select></label>
        <label className="text-sm font-medium text-slate-700">Sesi<select className="input mt-1" value={sessionId} onChange={(e) => setSessionId(e.target.value)}><option value="">Semua sesi</option>{sessions.map((session) => <option key={session.id} value={session.id}>{session.label || session.nama_session}</option>)}</select></label>
      </div>}
      {error && <div role="alert" className="flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700"><AlertCircle size={18} className="mt-0.5 shrink-0" />{error}</div>}
      {!events.length && !error && <Card className="p-8 text-center"><h2 className="font-semibold">Belum ada event yang ditugaskan</h2><p className="mt-1 text-sm text-slate-600">Minta penyelenggara menautkan akunmu ke gate/event.</p></Card>}
      {eventId && <>
        <div className="grid gap-4 sm:grid-cols-3">
          {stats.map(({ label, value, icon: Icon, color }) => <Card key={label} className="p-5"><div className="flex items-center justify-between"><span className="text-sm font-medium text-slate-600">{label}</span><span className={`grid h-10 w-10 place-items-center rounded-xl ${color}`}><Icon size={20} /></span></div><p className="mt-4 text-3xl font-bold">{loading ? '—' : number(value)}</p></Card>)}
        </div>
        <Card className="overflow-hidden">
          <div className="border-b border-slate-200 px-5 py-4"><h2 className="font-semibold">Kehadiran per jenis tiket</h2><p className="mt-1 text-sm text-slate-500">{summary?.event?.nama_event || 'Memuat…'}</p></div>
          <div className="overflow-x-auto"><table className="w-full min-w-[540px] text-left text-sm"><thead className="bg-slate-50 text-slate-600"><tr><th className="px-5 py-3 font-semibold">Jenis tiket</th><th className="px-5 py-3 text-right font-semibold">Valid</th><th className="px-5 py-3 text-right font-semibold">Hadir</th><th className="px-5 py-3 text-right font-semibold">Belum hadir</th></tr></thead><tbody>{(summary?.kategori || []).map((item) => <tr key={item.id} className="border-t border-slate-100"><td className="px-5 py-3 font-medium">{item.nama_tiket}</td><td className="px-5 py-3 text-right">{number(item.total)}</td><td className="px-5 py-3 text-right text-emerald-700">{number(item.hadir)}</td><td className="px-5 py-3 text-right text-amber-700">{number(item.belum_hadir)}</td></tr>)}{!loading && !summary?.kategori?.length && <tr><td colSpan="4" className="px-5 py-8 text-center text-slate-500">Belum ada jenis tiket untuk event ini.</td></tr>}</tbody></table></div>
        </Card>
      </>}
    </div>
  )
}
