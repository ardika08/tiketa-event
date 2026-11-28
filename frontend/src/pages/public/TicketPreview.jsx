import { useEffect, useRef, useState } from 'react'
import QRCode from 'qrcode'
import { QrCode, Search, Loader2, AlertCircle, RefreshCw } from 'lucide-react'
import { Button, Card, Field, Input, Badge } from '../../components/ui'
import { publicApi } from '../../lib/api'
import { formatTanggal } from '../../lib/utils'

/**
 * PREVIEW QR INTERNAL — hanya untuk cek cepat tiket berdasarkan kode pesanan.
 *
 * Halaman ini sengaja tidak didaftarkan di menu mana pun dan tidak ditautkan
 * dari halaman publik. Bukan fitur pembeli: tujuannya supaya admin bisa
 * memastikan QR sebuah pesanan benar-benar terbentuk sebelum/sesudah dikirim.
 *
 * Catatan keamanan: endpoint /orders/{kode} memang publik (dipakai halaman
 * pembayaran), jadi halaman ini tidak menambah celah baru — tapi URL-nya
 * sebaiknya tetap tidak dibagikan ke pembeli.
 */

function QrCanvas({ value, size = 180 }) {
  const ref = useRef(null)

  useEffect(() => {
    if (!ref.current || !value) return
    QRCode.toCanvas(ref.current, value, {
      width: size * 3,
      margin: 1,
      errorCorrectionLevel: 'M',
      color: { dark: '#0f172a', light: '#ffffff' },
    })
      .then(() => {
        if (ref.current) {
          ref.current.style.width = `${size}px`
          ref.current.style.height = `${size}px`
        }
      })
      .catch(() => {})
  }, [value, size])

  return (
    <div className="inline-block rounded-2xl border border-slate-200 bg-white p-3">
      <canvas
        ref={ref}
        style={{ width: size, height: size, maxWidth: size, maxHeight: size }}
        className="block rounded-lg"
      />
    </div>
  )
}

function passesOf(ticket) {
  // Tiket lama bisa belum punya pass; pakai kode tiketnya sebagai QR.
  return ticket.passes?.length
    ? ticket.passes
    : [{ kode_qr: ticket.kode_tiket, session_label: ticket.session_label, session_name: ticket.session_name, status: 'belum_hadir' }]
}

export default function TicketPreview() {
  const [kode, setKode] = useState('')
  const [order, setOrder] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)

  const cari = async (nilai) => {
    const target = String(nilai ?? kode).trim().toUpperCase()
    if (!target) {
      setError('Masukkan kode pesanan dulu.')
      return
    }
    setError('')
    setLoading(true)
    try {
      const res = await publicApi.order(target)
      if (!res?.data) {
        setOrder(null)
        setError('Pesanan tidak ditemukan.')
        return
      }
      setOrder(res.data)
      setKode(target)
      // Simpan di URL supaya bisa di-refresh tanpa mengetik ulang.
      window.history.replaceState(null, '', `?kode=${encodeURIComponent(target)}`)
    } catch (err) {
      setOrder(null)
      setError(err?.status === 404 ? 'Pesanan tidak ditemukan. Cek lagi kodenya.' : err.message || 'Gagal memuat pesanan.')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    const awal = new URLSearchParams(window.location.search).get('kode')
    if (awal) {
      setKode(awal)
      cari(awal)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const tickets = order?.tickets || []

  return (
    <div className="container-page max-w-3xl py-8">
      <div className="mb-5 flex items-center gap-3">
        <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-slate-900 text-white">
          <QrCode size={22} />
        </div>
        <div>
          <h1 className="text-xl font-bold text-slate-900">Preview QR Tiket</h1>
          <p className="text-xs text-slate-500">Alat internal — cek QR sebuah pesanan berdasarkan kode pesanan.</p>
        </div>
      </div>

      <Card className="p-5">
        <form
          className="flex flex-col gap-3 sm:flex-row sm:items-end"
          onSubmit={(e) => {
            e.preventDefault()
            cari()
          }}
        >
          <div className="flex-1">
            <Field label="Kode Pesanan" error={error}>
              <Input
                value={kode}
                onChange={(e) => setKode(e.target.value)}
                placeholder="NTX-XXXXXX"
                autoFocus
                className="font-mono uppercase"
              />
            </Field>
          </div>
          <Button type="submit" size="lg" disabled={loading} className="sm:mb-[1px]">
            {loading ? <Loader2 size={17} className="animate-spin" /> : <Search size={17} />}
            {loading ? 'Mencari...' : 'Cari'}
          </Button>
        </form>
      </Card>

      {!order && !error && (
        <p className="mt-6 text-center text-sm text-slate-400">Masukkan kode pesanan untuk melihat QR-nya.</p>
      )}

      {order && (
        <>
          <Card className="mt-4 p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="min-w-0">
                <p className="font-mono text-sm font-bold text-slate-900">{order.kode_order}</p>
                <p className="truncate text-sm text-slate-600">{order.event?.nama_event}</p>
                <p className="text-xs text-slate-500">
                  {order.nama_pembeli} · {order.email}
                </p>
                {order.event?.tanggal_mulai && (
                  <p className="text-xs text-slate-500">{formatTanggal(order.event.tanggal_mulai, { withTime: true })}</p>
                )}
              </div>
              <div className="flex items-center gap-2">
                <Badge color={order.status === 'lunas' ? 'green' : 'slate'}>{order.status}</Badge>
                <Button variant="secondary" size="sm" onClick={() => cari(order.kode_order)} disabled={loading}>
                  <RefreshCw size={13} /> Muat ulang
                </Button>
              </div>
            </div>
          </Card>

          <div className="mt-4 space-y-3">
            {tickets.length === 0 && (
              <Card className="p-6 text-center text-sm text-slate-500">
                Pesanan ini belum punya tiket. QR dibuat setelah pesanan lunas.
              </Card>
            )}

            {tickets.map((t, i) => (
              <Card key={t.kode_tiket || i} className="p-4">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <p className="text-sm font-bold text-slate-900">{t.nama_pemegang}</p>
                    <p className="text-xs text-slate-500">{t.nama_tiket}</p>
                  </div>
                  <p className="font-mono text-xs text-slate-400">{t.kode_tiket}</p>
                </div>

                <div className="flex flex-wrap gap-4">
                  {passesOf(t).map((pass, pIdx) => (
                    <div key={pass.kode_qr || pIdx} className="flex flex-col items-center gap-1.5 text-center">
                      <QrCanvas value={pass.kode_qr} size={160} />
                      {pass.session_label && (
                        <p className="text-[11px] font-semibold text-slate-700">{pass.session_label}</p>
                      )}
                      {pass.session_name && <p className="text-[11px] text-slate-500">{pass.session_name}</p>}
                      <p className="break-all rounded-md bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-bold tracking-wider text-slate-700">
                        {pass.kode_qr}
                      </p>
                      <Badge color={pass.status === 'hadir' ? 'green' : 'slate'}>
                        {pass.status === 'hadir' ? 'Sudah check-in' : 'Belum check-in'}
                      </Badge>
                      {pass.cancelled_at && <Badge color="rose">Dibatalkan</Badge>}
                    </div>
                  ))}
                </div>
              </Card>
            ))}
          </div>
        </>
      )}

      <div className="mt-6 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
        <AlertCircle size={15} className="mt-0.5 shrink-0" />
        <span>
          Halaman ini menampilkan QR asli yang bisa dipakai check-in. Jangan dibagikan ke pembeli dan jangan tanamkan link-nya di halaman publik.
        </span>
      </div>
    </div>
  )
}
