import { useState } from 'react'
import { Link } from 'react-router-dom'
import { UserPlus, KeyRound, CheckCircle2, Loader2, Ticket, Info, ArrowLeft } from 'lucide-react'
import { Button, Card, Field, Input, Badge, PageHeader } from '../../components/ui'
import { publicApi } from '../../lib/api'
import { formatRupiah } from '../../lib/utils'
import { isHostedProvider, paymentProviderLabel } from '../../lib/paymentProvider'

/**
 * Beli tiket addon untuk rombongan.
 *
 * Kenapa harus pakai kode pesanan: addon dijual jauh lebih murah (mis. Rp150rb
 * vs tiket utama Rp500rb). Tanpa validasi, siapa pun bisa membeli addon tanpa
 * pernah membeli tiket utama. Kode pesanan induk yang lunas adalah buktinya.
 *
 * Alur dua langkah supaya pembeli tahu kodenya sah SEBELUM membayar:
 *   1. Masukkan kode pesanan → tampil nama event + pilihan addon.
 *   2. Isi nama tiap peserta tambahan → pesanan addon menunggu pembayaran;
 *      tiket/QR tiap peserta terbit setelah pembayaran dikonfirmasi.
 */
export default function Addon() {
  const [kode, setKode] = useState('')
  const [induk, setInduk] = useState(null)
  const [pilihan, setPilihan] = useState(null)
  const [jumlah, setJumlah] = useState(1)
  const [participantNames, setParticipantNames] = useState([''])
  const [pendingOrder, setPendingOrder] = useState(null)
  const [payError, setPayError] = useState('')
  const [payLoading, setPayLoading] = useState(false)
  const [error, setError] = useState('')
  const [cekLoading, setCekLoading] = useState(false)
  const [beliLoading, setBeliLoading] = useState(false)
  const [selesai, setSelesai] = useState(null)

  const cekKode = async (e) => {
    e.preventDefault()
    const nilai = kode.trim()
    if (!nilai) {
      setError('Masukkan kode pesanan terlebih dahulu.')
      return
    }
    setError('')
    setCekLoading(true)
    try {
      const res = await publicApi.validateAddonCode({ kode_order: nilai })
      setInduk(res.data)
      setPilihan(res.data.addons[0]?.id ?? null)
      setJumlah(1)
      setParticipantNames([''])
    } catch (err) {
      setInduk(null)
      setError(err?.errors?.kode_order?.[0] || err?.message || 'Kode pesanan tidak valid.')
    } finally {
      setCekLoading(false)
    }
  }

  const beli = async (e) => {
    e.preventDefault()
    if (participantNames.length !== jumlah || participantNames.some((name) => !String(name || '').trim())) {
      setError('Isi nama untuk setiap peserta tambahan.')
      return
    }
    if (!pilihan) {
      setError('Pilih tiket addon dulu.')
      return
    }
    setError('')
    setBeliLoading(true)
    try {
      const res = await publicApi.createAddon({
        kode_order: induk.kode_order,
        ticket_type_id: pilihan,
        jumlah,
        nama: induk.nama_pembeli,
        ticket_holders: participantNames.map((name) => name.trim()),
      })
      if (res.data.status === 'lunas') setSelesai(res.data)
      else setPendingOrder(res.data)
    } catch (err) {
      setError(err?.errors?.jumlah?.[0] || err?.errors?.ticket_holders?.[0] || err?.errors?.ticket_type_id?.[0] || err?.message || 'Gagal membuat pesanan addon.')
    } finally {
      setBeliLoading(false)
    }
  }

  const bayarAddon = async () => {
    if (!pendingOrder) return
    setPayError('')
    const provider = pendingOrder.payment_provider
    if (isHostedProvider(provider)) {
      if (!pendingOrder.payment_url) {
        setPayError(`Link pembayaran ${paymentProviderLabel(provider) || 'provider'} belum tersedia. Coba beberapa saat lagi.`)
        return
      }
      window.location.href = pendingOrder.payment_url
      return
    }

    setPayLoading(true)
    try {
      const res = await publicApi.payFake(pendingOrder.kode_order)
      setSelesai(res.order)
      setPendingOrder(null)
    } catch (err) {
      setPayError(err?.message || 'Pembayaran belum berhasil. Coba lagi.')
    } finally {
      setPayLoading(false)
    }
  }

  const addonTerpilih = induk?.addons?.find((a) => Number(a.id) === Number(pilihan))
  const ubahJumlah = (value) => {
    const maks = Math.max(1, Number(addonTerpilih?.jumlah_maks) || 1)
    const next = Math.max(1, Math.min(maks, Math.floor(Number(value) || 1)))
    setJumlah(next)
    setParticipantNames((current) => Array.from({ length: next }, (_, index) => current[index] || ''))
  }
  const ubahNamaPeserta = (index, value) => setParticipantNames((current) => {
    const next = [...current]
    next[index] = value
    return next
  })

  // ── Pesanan dibuat, menunggu pembayaran melalui gateway ──────────────
  if (pendingOrder) {
    const providerLabel = paymentProviderLabel(pendingOrder.payment_provider)
    return (
      <div className="container-page max-w-lg py-16">
        <Card className="p-6">
          <h1 className="text-lg font-bold text-slate-900">Pesanan addon menunggu pembayaran</h1>
          <p className="mt-1 text-sm text-slate-500">Tiket dan QR baru terbit setelah pembayaran dikonfirmasi.</p>
          <div className="mt-4 rounded-xl bg-slate-50 p-3 text-sm">
            <p className="text-xs uppercase tracking-wide text-slate-400">Kode pesanan addon</p>
            <p className="font-mono text-base font-bold text-slate-900">{pendingOrder.kode_order}</p>
            <p className="mt-2 text-xs uppercase tracking-wide text-slate-400">Total bayar</p>
            <p className="font-bold text-slate-900">{formatRupiah(pendingOrder.total_harga)}</p>
            {pendingOrder.batas_bayar && <p className="mt-1 text-xs text-slate-500">Batas pembayaran: {new Date(pendingOrder.batas_bayar).toLocaleString('id-ID')}</p>}
          </div>
          {payError && <p className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{payError}</p>}
          <Button className="mt-5 w-full" size="lg" onClick={bayarAddon} disabled={payLoading}>
            {payLoading ? <Loader2 size={17} className="animate-spin" /> : <Ticket size={17} />}
            {payLoading ? 'Memproses…' : providerLabel ? `Bayar via ${providerLabel}` : 'Lanjutkan pembayaran'}
          </Button>
        </Card>
      </div>
    )
  }

  // ── Selesai: pembayaran addon telah dikonfirmasi ──────────────────────
  if (selesai) {
    return (
      <div className="container-page max-w-lg py-16">
        <Card className="p-6 text-center">
          <div className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-emerald-100 text-emerald-600">
            <CheckCircle2 size={30} />
          </div>
          <h1 className="mt-4 text-lg font-bold text-slate-900">Pembayaran addon berhasil</h1>
          <p className="mt-1 text-sm text-slate-500">
            E-tiket dikirim ke email yang sama dengan pesanan sebelumnya.
          </p>
          <div className="mt-4 rounded-xl bg-slate-50 p-3 text-left text-sm">
            <p className="text-xs uppercase tracking-wide text-slate-400">Kode pesanan addon</p>
            <p className="font-mono text-base font-bold text-slate-900">{selesai.kode_order}</p>
            <p className="mt-2 text-xs uppercase tracking-wide text-slate-400">Pemegang tiket</p>
            <p className="font-semibold text-slate-800">
              {(selesai.tickets || []).map((ticket) => ticket.nama_pemegang).filter(Boolean).join(', ') || selesai.buyer?.nama || selesai.nama_pembeli || induk?.nama_pembeli}
            </p>
            <p className="mt-2 text-xs uppercase tracking-wide text-slate-400">Total</p>
            <p className="font-bold text-slate-900">{formatRupiah(selesai.total_harga)}</p>
          </div>
          <div className="mt-5 flex flex-col gap-2">
            <Link to={`/tiket/saya?kode=${encodeURIComponent(selesai.kode_order)}`}>
              <Button className="w-full">
                <Ticket size={16} /> Lihat E-Tiket
              </Button>
            </Link>
            <Link to={`/tiket/saya?kode=${encodeURIComponent(induk?.kode_order || '')}`}>
              <Button variant="secondary" className="w-full">
                Lihat tiket pesanan sebelumnya
              </Button>
            </Link>
          </div>
        </Card>
      </div>
    )
  }

  return (
    <div className="container-page max-w-lg py-12">
      <PageHeader
        title="Beli Tiket Addon"
        description="Sudah punya tiket? Tambah tiket untuk pasangan atau keluarga dengan harga khusus."
      />

      {/* Langkah 1 — validasi kode pesanan */}
      {!induk && (
        <Card className="p-6">
          <div className="mb-4 flex items-start gap-3 rounded-xl border border-brand-200 bg-brand-50 p-3">
            <KeyRound size={18} className="mt-0.5 shrink-0 text-brand-700" />
            <p className="text-xs text-brand-900">
              Masukkan <b>kode pesanan tiket yang sudah kamu beli</b> (contoh: NTX-ABC123, ada di email e-tiket).
              Tiket addon hanya bisa dibeli pemilik tiket yang sudah lunas.
            </p>
          </div>

          <form onSubmit={cekKode} className="space-y-4">
            <Field label="Kode Pesanan Sebelumnya" error={error}>
              <Input
                value={kode}
                onChange={(e) => setKode(e.target.value)}
                placeholder="NTX-XXXXXX"
                className="font-mono uppercase"
              />
            </Field>
            <Button type="submit" size="lg" className="w-full" disabled={cekLoading}>
              {cekLoading ? <Loader2 size={17} className="animate-spin" /> : <KeyRound size={17} />}
              {cekLoading ? 'Memeriksa...' : 'Cek Kode Pesanan'}
            </Button>
          </form>
        </Card>
      )}

      {/* Langkah 2 — pilih addon & isi nama */}
      {induk && (
        <div className="space-y-4">
          <Card className="p-4">
            <div className="flex items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="text-xs uppercase tracking-wide text-slate-400">Pesanan ditemukan</p>
                <p className="font-mono text-sm font-bold text-slate-900">{induk.kode_order}</p>
                <p className="truncate text-sm font-semibold text-slate-700">{induk.event?.nama_event}</p>
                <p className="text-xs text-slate-500">
                  {induk.nama_pembeli} · {induk.email}
                </p>
              </div>
              <Badge color="green">Lunas</Badge>
            </div>
            <button
              type="button"
              className="mt-3 inline-flex items-center gap-1 text-xs text-slate-500 hover:text-slate-700"
              onClick={() => {
                setInduk(null)
                setParticipantNames([''])
                setError('')
              }}
            >
              <ArrowLeft size={12} /> Ganti kode pesanan
            </button>
          </Card>

          <Card className="p-5">
            <form onSubmit={beli} className="space-y-4">
              <div>
                <label className="label text-xs">Pilih Tiket Addon</label>
                <div className="mt-1 space-y-2">
                  {induk.addons.map((a) => (
                    <label
                      key={a.id}
                      className={`flex cursor-pointer items-center justify-between gap-3 rounded-xl border p-3 transition ${
                        Number(pilihan) === Number(a.id) ? 'border-brand-500 bg-brand-50' : 'border-slate-200 hover:border-slate-300'
                      }`}
                    >
                      <span className="flex items-center gap-2.5">
                        <input
                          type="radio"
                          name="addon"
                          className="h-4 w-4"
                          checked={Number(pilihan) === Number(a.id)}
                          onChange={() => { setPilihan(a.id); setJumlah(1); setParticipantNames(['']); setError('') }}
                        />
                        <span>
                          <span className="block text-sm font-semibold text-slate-800">{a.nama_tiket}</span>
                          <span className="text-xs text-slate-500">
                            Untuk {a.main_ticket_name} · maks. {a.jumlah_maks} · sisa kuota {a.sisa_kuota.toLocaleString('id-ID')}
                          </span>
                        </span>
                      </span>
                      <span className="shrink-0 text-sm font-bold text-slate-900">{formatRupiah(a.harga)}</span>
                    </label>
                  ))}
                </div>
              </div>

              <Field label="Jumlah peserta tambahan">
                <Input
                  type="number"
                  min="1"
                  max={addonTerpilih?.jumlah_maks || 1}
                  value={jumlah}
                  onChange={(e) => ubahJumlah(e.target.value)}
                />
              </Field>

              <div className="grid gap-3 sm:grid-cols-2">
                {participantNames.map((name, index) => (
                  <Field key={index} label={`Nama peserta tambahan ${index + 1}`} required error={error && !name.trim() ? error : undefined}>
                    <Input
                      value={name}
                      onChange={(e) => ubahNamaPeserta(index, e.target.value)}
                      placeholder="Nama sesuai identitas"
                      maxLength={120}
                    />
                  </Field>
                ))}
              </div>

              {addonTerpilih && (
                <div className="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2 text-sm">
                  <span className="text-slate-600">Total bayar</span>
                  <span className="font-bold text-slate-900">{formatRupiah(addonTerpilih.harga * jumlah)}</span>
                </div>
              )}

              <Button type="submit" size="lg" className="w-full" disabled={beliLoading || !pilihan}>
                {beliLoading ? <Loader2 size={17} className="animate-spin" /> : <UserPlus size={17} />}
                {beliLoading ? 'Memproses...' : 'Lanjutkan ke pembayaran'}
              </Button>
            </form>
          </Card>
        </div>
      )}

      <div className="mt-6 flex items-start gap-2 rounded-xl border border-slate-200 bg-white p-3 text-xs text-slate-500">
        <Info size={15} className="mt-0.5 shrink-0" />
        <span>
          Belum punya tiket? Addon hanya untuk yang sudah membeli tiket utama.{' '}
          <Link to="/" className="font-semibold text-brand-600 hover:underline">
            Lihat event yang tersedia
          </Link>
          .
        </span>
      </div>
    </div>
  )
}
