import { useEffect, useMemo, useState } from 'react'
import { Search, Download, Users, CheckCircle2, Clock, CalendarDays, LayoutGrid } from 'lucide-react'
import { Button, Card, Input, PageHeader, Stat, StatusBadge, EmptyState, Badge, ProgressBar, Select } from '../../components/ui'
import { partnerApi } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { formatTanggal, cn, slugify } from '../../lib/utils'
import { downloadXlsx, namaFileXlsx } from '../../lib/csv'
import { labelCakupanSesi, slugCakupanSesi, rowsLaporanKehadiran } from '../../lib/attendanceExport'

export default function Attendance() {
  const [q, setQ] = useState('')
  const [sessionFilter, setSessionFilter] = useState('all')
  const [ticketFilter, setTicketFilter] = useState('all')

  const { data: eventsData } = useApi(() => partnerApi.events(), [])
  const events = eventsData?.data || []
  const [eventId, setEventId] = useState(null)

  useEffect(() => {
    if (!eventId && events.length) setEventId(events[0].id)
  }, [events, eventId])

  const [snapshot, setSnapshot] = useState(null)
  useEffect(() => {
    if (!eventId) return
    let current = true
    setSnapshot(null)
    partnerApi.attendance({ event_id: eventId }).then(
      (report) => { if (current) setSnapshot({ eventId, report }) },
      (error) => { if (current) setSnapshot({ eventId, error }) },
    )
    // Respons event sebelumnya tidak boleh mengubah data atau status loading.
    return () => { current = false }
  }, [eventId])
  const currentSnapshot = snapshot?.eventId === eventId ? snapshot : null
  const data = currentSnapshot?.report
  const loading = Boolean(eventId && !currentSnapshot)
  const sessions = data?.sessions || []
  const checkins = data?.checkins || []

  const filtered = useMemo(
    () =>
      checkins.filter((c) => {
        const matchSession = sessionFilter === 'all' || c.event_session_id === sessionFilter
        const matchQuery =
          (c.nama_pemegang || '').toLowerCase().includes(q.toLowerCase()) ||
          (c.kode_qr || '').toLowerCase().includes(q.toLowerCase())
        return matchSession && matchQuery
      }),
    [checkins, q, sessionFilter],
  )

  const scope = sessionFilter === 'all' ? sessions : sessions.filter((s) => s.id === sessionFilter)
  const hadir = scope.reduce((s, x) => s + (x.total_hadir || 0), 0)
  const totalTiket = scope.reduce((s, x) => s + (x.total_pass || 0), 0)
  const persen = totalTiket ? Math.round((hadir / totalTiket) * 100) : 0

  // Rekap per kategori, di-scope mengikuti filter sesi yang sedang aktif supaya
  // angkanya tidak pernah bertabrakan dengan kartu statistik di atas.
  const kategori = useMemo(() => {
    const semua = data?.kategori || []
    return semua.map((k) => {
      if (sessionFilter === 'all') return k
      const s = k.per_sesi?.[String(sessionFilter)] || {}
      const totalPass = s.total_pass || 0
      const totalHadir = s.total_hadir || 0
      return {
        ...k,
        total_pass: totalPass,
        total_hadir: totalHadir,
        persentase: totalPass ? Math.round((totalHadir / totalPass) * 100) : 0,
      }
    })
  }, [data, sessionFilter])

  const sesiAktif = sessions.find((s) => s.id === sessionFilter)
  const cakupanKategori =
    sessionFilter === 'all'
      ? 'Semua sesi'
      : labelCakupanSesi(sesiAktif)

  const totalKategoriPass = kategori.reduce((s, k) => s + (k.total_pass || 0), 0)
  const totalKategoriHadir = kategori.reduce((s, k) => s + (k.total_hadir || 0), 0)

  // Sertakan kategori yang belum terjual dan kategori dengan pass historis
  // ketika penempatan sesi di katalog sudah berubah.
  const pilihanTiket = kategori.filter((k) => sessionFilter === 'all'
    || k.session_ids?.some((id) => String(id) === String(sessionFilter))
    || k.per_sesi?.[String(sessionFilter)])
  const tiketEkspor = pilihanTiket.find((k) => String(k.id) === ticketFilter)

  const pilihSesi = (id) => {
    setSessionFilter(id)
    setTicketFilter('all')
  }

  // Jenis tiket hanya menyaring Excel; sesi dan pencarian tetap seperti sebelumnya.
  const unduhLaporan = async () => {
    const namaEvent = events.find((e) => e.id === eventId)?.nama_event || 'event'
    const rows = rowsLaporanKehadiran({
      namaEvent,
      cakupanSesi: cakupanKategori,
      cakupanTiket: tiketEkspor?.nama_tiket,
      kategori: tiketEkspor ? [tiketEkspor] : kategori,
      checkins: tiketEkspor ? filtered.filter((c) => String(c.ticket_type_id) === String(tiketEkspor.id)) : filtered,
      formatWaktu: (v) => formatTanggal(v, { withTime: true }),
    })
    const suffixTiket = tiketEkspor ? `-${slugify(tiketEkspor.nama_tiket) || `tiket-${tiketEkspor.id}`}` : ''
    await downloadXlsx(
      namaFileXlsx(`kehadiran-${slugify(namaEvent)}-${slugCakupanSesi(sesiAktif, slugify)}${suffixTiket}`),
      rows,
    )
  }

  return (
    <div>
      <PageHeader
        title="Riwayat Kehadiran"
        description="Pantau kehadiran per sesi dan per kategori tiket."
        action={
          <div className="flex min-w-0 flex-wrap items-center gap-2">
            <Select aria-label="Jenis tiket untuk Excel" className="max-w-full sm:w-56" value={tiketEkspor ? ticketFilter : 'all'}
              onChange={(e) => setTicketFilter(e.target.value)} disabled={!pilihanTiket.length}>
              <option value="all">Semua jenis tiket (Excel)</option>
              {pilihanTiket.map((k) => <option key={k.id} value={k.id}>{k.nama_tiket}</option>)}
            </Select>
            <Button variant="secondary" onClick={unduhLaporan} disabled={!data || loading || (!kategori.length && !filtered.length)}>
              <Download size={16} /> Unduh Laporan (Excel)
            </Button>
          </div>
        }
      />

      {currentSnapshot?.error && (
        <p role="alert" className="mb-4 rounded-xl bg-red-50 p-3 text-sm text-red-800">Laporan gagal dimuat. Muat ulang halaman untuk mencoba lagi.</p>
      )}

      {events.length > 1 && (
        <Card className="mb-4 p-4">
          <Select value={eventId || ''} onChange={(e) => { setEventId(Number(e.target.value)); pilihSesi('all') }} className="sm:w-72">
            {events.map((e) => <option key={e.id} value={e.id}>{e.nama_event}</option>)}
          </Select>
        </Card>
      )}

      <div className="mb-6 flex flex-wrap gap-2">
        <button
          onClick={() => pilihSesi('all')}
          className={cn(
            'rounded-xl border px-4 py-2 text-sm font-semibold transition',
            sessionFilter === 'all' ? 'border-brand-600 bg-brand-50 text-brand-700 ring-2 ring-brand-100' : 'border-slate-200 bg-white text-slate-600 hover:border-brand-300',
          )}
        >
          Semua Sesi
        </button>
        {sessions.map((s) => (
          <button
            key={s.id}
            onClick={() => pilihSesi(s.id)}
            className={cn(
              'rounded-xl border px-4 py-2 text-left transition',
              sessionFilter === s.id ? 'border-brand-600 bg-brand-50 ring-2 ring-brand-100' : 'border-slate-200 bg-white hover:border-brand-300',
            )}
          >
            <span className={cn('text-xs font-bold uppercase tracking-wide', sessionFilter === s.id ? 'text-brand-700' : 'text-slate-500')}>{s.label}</span>
            <span className="block text-sm font-semibold text-slate-900">{s.nama_session}</span>
          </button>
        ))}
      </div>

      <div className="grid gap-4 sm:grid-cols-3">
        <Stat label="Sudah Hadir" value={hadir.toLocaleString('id-ID')} icon={CheckCircle2} color="green" />
        <Stat label="Total Tiket" value={totalTiket.toLocaleString('id-ID')} icon={Users} color="brand" />
        <Stat label="Kehadiran" value={`${persen}%`} icon={Clock} color="amber" hint={`${hadir} dari ${totalTiket} tiket sudah masuk`} />
      </div>

      <Card className="mt-6 p-5">
        <div className="mb-4 flex items-center gap-2">
          <CalendarDays size={18} className="text-brand-600" />
          <h2 className="font-bold text-slate-900">Laporan per Sesi</h2>
        </div>
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {sessions.map((s) => {
            const pct = s.total_pass ? Math.round((s.total_hadir / s.total_pass) * 100) : 0
            return (
              <div key={s.id} className="rounded-xl border border-slate-200 p-4">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="text-xs font-bold uppercase tracking-wide text-brand-700">{s.label}</p>
                    <p className="text-sm font-semibold text-slate-800">{s.nama_session}</p>
                  </div>
                  <Badge color={pct >= 75 ? 'green' : pct >= 40 ? 'amber' : 'slate'}>{pct}%</Badge>
                </div>
                <div className="mb-1 mt-3 flex justify-between text-xs text-slate-500">
                  <span>{(s.total_hadir || 0).toLocaleString('id-ID')} hadir</span>
                  <span>{(s.total_pass || 0).toLocaleString('id-ID')} tiket</span>
                </div>
                <ProgressBar value={s.total_hadir || 0} max={s.total_pass || 1} />
              </div>
            )
          })}
          {sessions.length === 0 && <p className="text-sm text-slate-400">Belum ada data sesi.</p>}
        </div>
      </Card>

      <Card className="mt-6 p-5">
        <div className="mb-1 flex items-center gap-2">
          <LayoutGrid size={18} className="text-brand-600" />
          <h2 className="font-bold text-slate-900">Laporan per Kategori</h2>
        </div>
        <p className="mb-4 text-xs text-slate-500">
          Cakupan: <span className="font-semibold text-slate-600">{cakupanKategori}</span> — mengikuti filter sesi di
          atas. 1 tiket = 1 baris, dihitung dari tiket yang sudah lunas.
        </p>
        {loading ? (
          <div className="h-40 animate-pulse rounded-xl bg-slate-100" />
        ) : kategori.length === 0 ? (
          <EmptyState
            icon={LayoutGrid}
            title="Belum ada kategori tiket"
            description="Kategori akan muncul setelah kamu membuat jenis tiket di event ini."
          />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[820px] text-sm">
              <thead>
                <tr className="border-b border-slate-100 text-left text-xs uppercase tracking-wide text-slate-400">
                  <th className="px-5 py-3 font-semibold">Kategori</th>
                  <th className="whitespace-nowrap px-5 py-3 text-right font-semibold">Total Tiket</th>
                  <th className="whitespace-nowrap px-5 py-3 text-right font-semibold">Sudah Hadir</th>
                  <th className="whitespace-nowrap px-5 py-3 text-right font-semibold">Belum Hadir</th>
                  <th className="whitespace-nowrap px-5 py-3 font-semibold">Kehadiran</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {kategori.map((k) => {
                  const belum = Math.max(0, (k.total_pass || 0) - (k.total_hadir || 0))
                  return (
                    <tr key={k.id} className="hover:bg-slate-50">
                      <td className="px-5 py-3 font-medium text-slate-800">{k.nama_tiket}</td>
                      <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums text-slate-600">
                        {(k.total_pass || 0).toLocaleString('id-ID')}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums font-semibold text-emerald-600">
                        {(k.total_hadir || 0).toLocaleString('id-ID')}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums text-slate-500">
                        {belum.toLocaleString('id-ID')}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3">
                        <div className="flex items-center gap-2">
                          <div className="w-24 shrink-0">
                            <ProgressBar value={k.total_hadir || 0} max={k.total_pass || 1} />
                          </div>
                          <span className="w-9 text-right text-xs font-semibold text-slate-600">
                            {k.persentase || 0}%
                          </span>
                        </div>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
              <tfoot>
                <tr className="border-t border-slate-200 bg-slate-50 font-semibold text-slate-800">
                  <td className="px-5 py-3">Total</td>
                  <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums">{totalKategoriPass.toLocaleString('id-ID')}</td>
                  <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums text-emerald-700">
                    {totalKategoriHadir.toLocaleString('id-ID')}
                  </td>
                  <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums">
                    {Math.max(0, totalKategoriPass - totalKategoriHadir).toLocaleString('id-ID')}
                  </td>
                  <td className="px-5 py-3 text-xs">
                    {totalKategoriPass ? Math.round((totalKategoriHadir / totalKategoriPass) * 100) : 0}%
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        )}
      </Card>

      <Card className="mt-6">
        <div className="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-center sm:justify-between">
          <div className="relative sm:w-72">
            <Search size={17} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
            <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari nama atau kode tiket..." className="pl-10" />
          </div>
          <Badge color="green">{hadir} hadir</Badge>
        </div>
        {loading ? (
          <div className="m-4 h-56 animate-pulse rounded-xl bg-slate-100" />
        ) : filtered.length === 0 ? (
          <EmptyState icon={Users} title="Belum ada data kehadiran" description="Data akan muncul setelah petugas melakukan scan." />
        ) : (
          <div className="overflow-x-auto">
            {/* Lebar kolom ditentukan header, bukan oleh QR mentah dari log scan. */}
            <table className="w-full min-w-[61rem] table-fixed text-sm [overflow-wrap:anywhere]">
              <thead>
                <tr className="border-b border-slate-100 text-left text-xs uppercase tracking-wide text-slate-400">
                  <th scope="col" className="w-[18%] px-3 py-3 font-semibold">Nama</th>
                  <th scope="col" className="w-[8.5rem] px-3 py-3 font-semibold">Kode Tiket</th>
                  <th scope="col" className="w-[18%] px-3 py-3 font-semibold">Sesi</th>
                  <th scope="col" className="w-[10%] px-3 py-3 font-semibold">Gate</th>
                  <th scope="col" className="w-[11%] px-3 py-3 font-semibold">Petugas</th>
                  <th scope="col" className="w-[18%] px-3 py-3 font-semibold">Waktu Masuk</th>
                  <th scope="col" className="px-3 py-3 font-semibold">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {filtered.map((c) => (
                  <tr key={c.id} className="hover:bg-slate-50">
                    <td className="px-3 py-3 font-medium text-slate-800">{c.nama_pemegang}</td>
                    <td className="px-3 py-3 font-mono text-xs text-slate-500">{c.kode_qr}</td>
                    <td className="px-3 py-3">
                      <Badge color="slate">{c.session?.label ?? '—'}</Badge>
                    </td>
                    <td className="px-3 py-3 text-slate-600">{c.gate?.nama_gate ?? '—'}</td>
                    <td className="px-3 py-3 text-slate-600">
                      {c.staff?.nama ?? '—'}
                      {c.staff?.peran && (
                        <p className="text-xs text-slate-400">{c.staff.peran}</p>
                      )}
                    </td>
                    <td className="px-3 py-3 text-slate-600">{formatTanggal(c.checked_in_at, { withTime: true })}</td>
                    <td className="px-3 py-3">
                      <StatusBadge status={c.status} />
                      {c.catatan && (
                        <p className={cn('mt-0.5 max-w-[220px] text-xs', c.status === 'berhasil' ? 'text-emerald-600' : 'text-rose-500')}>
                          {c.catatan}
                        </p>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
