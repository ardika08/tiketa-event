import { Suspense, lazy, useCallback, useEffect, useState } from 'react'
import { AlertCircle, Camera, CheckCircle2, LoaderCircle, QrCode, XCircle } from 'lucide-react'
import { Card } from '../../components/ui'
import { staffApi } from '../../lib/api'

const QrScannerModal = lazy(() => import('../../components/QrScannerModal'))

const resultLabel = {
  valid: 'Check-in berhasil', used: 'QR sudah digunakan', wrong_session: 'Sesi tidak cocok',
  not_open: 'Check-in belum dibuka', closed: 'Check-in sudah ditutup', unpaid: 'Tiket belum lunas',
  invalid: 'QR tidak valid', cancelled: 'Tiket dibatalkan',
}

export default function StaffScan() {
  const [events, setEvents] = useState([])
  const [eventId, setEventId] = useState('')
  const [sessionInfo, setSessionInfo] = useState(null)
  const [code, setCode] = useState('')
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)
  const [cameraOpen, setCameraOpen] = useState(false)

  useEffect(() => {
    staffApi.events().then((res) => {
      const list = res.data || []
      setEvents(list)
      setEventId(list[0] ? String(list[0].id) : '')
    }).catch((err) => setError(err.message || 'Gagal memuat event.'))
  }, [])

  useEffect(() => {
    if (!eventId) { setSessionInfo(null); return }
    staffApi.sessions(eventId).then(setSessionInfo).catch((err) => setError(err.message || 'Tidak dapat memuat sesi check-in.'))
  }, [eventId])

  const check = useCallback(async (rawCode) => {
    if (!eventId) return { status: 'invalid', message: 'Pilih event terlebih dahulu.' }
    const qr = String(rawCode || '').trim()
    if (!qr) return { status: 'invalid', message: 'Masukkan kode QR.' }
    setLoading(true)
    setError('')
    try {
      // Sesi di layar boleh belum buka; tiket lama memakai sesi bawaan server.
      const res = await staffApi.scan({ event_id: Number(eventId), session_id: sessionInfo?.sesi_bawaan_id ?? sessionInfo?.sesi_aktif_id ?? undefined, kode_qr: qr })
      setResult(res)
      setCode('')
      return res
    } catch (err) {
      const rejected = { status: 'invalid', message: err?.message || 'Scan gagal.' }
      setResult(rejected)
      return rejected
    } finally {
      setLoading(false)
    }
  }, [eventId, sessionInfo])

  const submit = async (e) => { e.preventDefault(); await check(code) }
  const activeSession = (sessionInfo?.data || []).find((session) => session.id === sessionInfo?.sesi_aktif_id)
  const status = result?.status
  const success = status === 'valid'

  return (
    <div className="mx-auto max-w-3xl space-y-6">
      <div><p className="text-sm font-semibold text-indigo-700">Pemeriksaan tiket</p><h1 className="mt-1 text-2xl font-bold">Scan QR check-in</h1><p className="mt-1 text-sm text-slate-600">Hasil scan diverifikasi server dan dicatat atas nama akunmu.</p></div>
      {events.length > 0 && <label className="block text-sm font-medium text-slate-700">Event<select className="input mt-1" value={eventId} onChange={(e) => { setEventId(e.target.value); setResult(null) }}>{events.map((event) => <option key={event.id} value={event.id}>{event.nama_event}</option>)}</select></label>}
      {error && <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">{error}</div>}
      {!events.length && <Card className="p-8 text-center"><p className="font-semibold">Tidak ada event tersedia</p><p className="mt-1 text-sm text-slate-600">Hubungi penyelenggara untuk memeriksa penugasanmu.</p></Card>}
      {eventId && <>
        <Card className="flex flex-wrap items-center justify-between gap-3 p-4">
          <div><p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Sesi aktif</p><p className="mt-1 font-semibold">{activeSession?.label || activeSession?.nama_session || 'Otomatis ditentukan server'}</p><p className="mt-1 text-xs text-slate-500">Gate dan identitas petugas ditentukan dari akun.</p></div>
          <button type="button" onClick={() => setCameraOpen(true)} disabled={loading} className="inline-flex min-h-11 items-center gap-2 rounded-lg bg-indigo-700 px-4 py-2.5 font-semibold text-white hover:bg-indigo-800 disabled:opacity-60"><Camera size={18} /> Buka kamera</button>
        </Card>
        <Card className="p-5">
          <h2 className="font-semibold">Input kode manual</h2>
          <form onSubmit={submit} className="mt-3 flex flex-col gap-3 sm:flex-row"><label className="sr-only" htmlFor="staff-qr">Kode QR tiket</label><input id="staff-qr" className="input flex-1" value={code} onChange={(e) => setCode(e.target.value)} placeholder="Tempel atau ketik kode QR" autoComplete="off"/><button type="submit" disabled={loading || !code.trim()} className="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 font-semibold text-white disabled:opacity-50">{loading ? <LoaderCircle className="animate-spin" size={17} /> : <QrCode size={17} />} Periksa tiket</button></form>
        </Card>
        {result && <Card role="status" aria-live="polite" className={`border p-5 ${success ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50'}`}>
          <div className="flex items-start gap-3">{success ? <CheckCircle2 className="mt-0.5 text-emerald-700" /> : <XCircle className="mt-0.5 text-amber-700" />}<div className="min-w-0"><h2 className={`font-bold ${success ? 'text-emerald-900' : 'text-amber-900'}`}>{resultLabel[status] || 'QR tidak dapat diproses'}</h2><p className="mt-1 text-sm">{result.message || result.pesan_pengunjung || 'Tidak ada keterangan tambahan.'}</p>{result.ticket && <dl className="mt-4 grid gap-2 text-sm sm:grid-cols-2"><div><dt className="text-slate-500">Pemegang tiket</dt><dd className="font-semibold">{result.ticket.nama_pemegang || '—'}</dd></div><div><dt className="text-slate-500">Jenis tiket</dt><dd className="font-semibold">{result.ticket.nama_tiket || '—'}</dd></div><div><dt className="text-slate-500">Sesi tiket</dt><dd className="font-semibold">{result.ticket.sesi_label || result.ticket.sesi_nama || '—'}</dd></div><div><dt className="text-slate-500">Waktu server</dt><dd className="font-semibold">{result.sekarang || '—'}</dd></div></dl>}</div></div>
        </Card>}
      </>}
      <Suspense fallback={null}><QrScannerModal open={cameraOpen} onClose={() => setCameraOpen(false)} onDecoded={check} subtitle={activeSession?.label || activeSession?.nama_session || 'Scan QR tiket event'} /></Suspense>
    </div>
  )
}
