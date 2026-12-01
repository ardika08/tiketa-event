import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { ArrowLeft, BadgePercent, Check, Ticket as TicketIcon, Info, Layers, FormInput } from 'lucide-react'
import { Button, Card, Field, Input, Badge, EmptyState, Modal } from '../../components/ui'
import { groupItemsBySession } from '../../lib/ticketGroups'
import { publicApi } from '../../lib/api'
import { formatRupiah, formatTanggal, cn } from '../../lib/utils'
import { useOrder } from '../../context/OrderContext'
import { paymentProviderLabel, isHostedProvider } from '../../lib/paymentProvider'
import { checkoutFields, duplicateBuyerField, restoreScopedAnswers } from '../../lib/buyerFields'

const DEFAULT_FIELDS = [
  { id: 'instagram', label: 'Instagram', key: 'instagram', tipe: 'sosial', wajib: false },
  { id: 'tiktok', label: 'TikTok', key: 'tiktok', tipe: 'sosial', wajib: false },
  { id: 'threads', label: 'Threads', key: 'threads', tipe: 'sosial', wajib: false },
]

function collectFieldErrors(fields, form, errors) {
  for (const { field, inputKey } of fields) {
    if (field.wajib && !String(form[inputKey] || '').trim()) {
      errors[inputKey] = `${field.label} wajib diisi`
    }
  }
  return errors
}

export default function Checkout() {
  const { state } = useLocation()
  const [searchParams] = useSearchParams()
  const navigate = useNavigate()
  const { draft, updateDraft, createOrder, markPaid } = useOrder()

  const event = state?.event || draft?.event || searchParams.get('event') || null
  const sourceItems = state?.items || draft?.items || []
  const addonIds = useMemo(() => new Set((event?.addons || []).map((addon) => Number(addon.id))), [event?.addons])
  const primaryItems = useMemo(
    () => sourceItems.filter((item) => !addonIds.has(Number(item.ticketId ?? item.id))),
    [sourceItems, addonIds],
  )
  const [addonQuantities, setAddonQuantities] = useState(() => Object.fromEntries(
    sourceItems
      .filter((item) => addonIds.has(Number(item.ticketId ?? item.id)))
      .map((item) => [Number(item.ticketId ?? item.id), Number(item.jumlah) || 0]),
  ))
  const primaryQuantityById = useMemo(() => new Map(
    primaryItems.map((item) => [Number(item.ticketId ?? item.id), Number(item.jumlah) || 0]),
  ), [primaryItems])
  const eligibleAddons = useMemo(
    () => (event?.addons || []).filter((addon) => primaryQuantityById.get(Number(addon.addon_for_ticket_type_id)) > 0),
    [event?.addons, primaryQuantityById],
  )
  const maxAddonQuantity = useMemo(() => (addon) => {
    const parentQuantity = primaryQuantityById.get(Number(addon.addon_for_ticket_type_id)) || 0
    const perParentLimit = Number(addon.max_per_order) || 1
    return Math.min(parentQuantity * perParentLimit, Number(addon.sisa_kuota) || 0)
  }, [primaryQuantityById])
  const items = useMemo(() => [
    ...primaryItems,
    ...eligibleAddons
      .map((addon) => ({ ...addon, ticketId: addon.id, jumlah: Math.min(Number(addonQuantities[Number(addon.id)]) || 0, maxAddonQuantity(addon)) }))
      .filter((addon) => addon.jumlah > 0),
  ], [primaryItems, eligibleAddons, addonQuantities, maxAddonQuantity])
  const itemGroups = groupItemsBySession(event, items)
  const eventFields = (event?.formFields || []).filter((f) => f.status !== 'nonaktif')
  const allFields = eventFields.length
    ? eventFields.map((f) => ({ ...f, key: f.key || f.label.toLowerCase() }))
    : DEFAULT_FIELDS
  // Field order-level: tanpa scope tiket. Field sisanya muncul per grup jenis tiket.
  const relevantFields = checkoutFields(allFields, items.map((it) => it.ticketId ?? it.id))
  const globalFields = relevantFields.filter(({ ticketId }) => ticketId === null)

  const matchingDraft = draft?.event?.id && draft.event.id === event?.id ? draft : null
  const [form, setForm] = useState({
    nama: '', email: '', whatsapp: '', instagram: '', tiktok: '', threads: '',
    ...restoreScopedAnswers(matchingDraft?.buyer || {}, matchingDraft?.event?.formFields || [], relevantFields),
  })
  const [addonHolderNames, setAddonHolderNames] = useState(() => matchingDraft?.buyer?.addon_holder_names || {})
  const [errors, setErrors] = useState({})
  const [voucherCode, setVoucherCode] = useState('')
  const orderItems = items.map((it) => ({ ticket_type_id: it.ticketId ?? it.id, jumlah: it.jumlah }))
  const cartKey = JSON.stringify([event?.id, orderItems.map((item) => [Number(item.ticket_type_id), Number(item.jumlah)]).sort((a, b) => a[0] - b[0] || a[1] - b[1])])
  const [voucherQuote, setVoucherQuote] = useState(matchingDraft?.voucher || null)
  const [checkingVoucher, setCheckingVoucher] = useState(false)
  const voucher = voucherQuote?.cartKey === cartKey ? voucherQuote : null
  const [voucherMsg, setVoucherMsg] = useState(null)
  const [checkoutError, setCheckoutError] = useState(null)
  const [submitting, setSubmitting] = useState(false)
  const [pendingOrder, setPendingOrder] = useState(null)
  const [paying, setPaying] = useState(false)
  const [payError, setPayError] = useState(null)
  const lastDraftCartKey = useRef(null)

  useEffect(() => {
    if (!event || items.length === 0) return
    updateDraft({ items, event, buyer: { ...form, addon_holder_names: addonHolderNames }, voucher })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    if (!event || primaryItems.length === 0) return
    const cartDraftKey = JSON.stringify(items.map((item) => [Number(item.ticketId ?? item.id), Number(item.jumlah)]).sort((a, b) => a[0] - b[0]))
    if (lastDraftCartKey.current === cartDraftKey) return
    lastDraftCartKey.current = cartDraftKey
    updateDraft({ items, event })
  }, [event, items, primaryItems.length, updateDraft])

  const cartSubtotal = useMemo(() => items.reduce((s, it) => s + it.harga * it.jumlah, 0), [items])

  useEffect(() => {
    if (voucherQuote && !voucher) {
      setVoucherQuote(null)
      setVoucherCode(voucherQuote.kode)
      setVoucherMsg({ type: 'error', text: 'Keranjang berubah. Pakai ulang voucher untuk menghitung diskon.' })
    }
  }, [voucherQuote, voucher])

  const subtotal = voucher?.subtotal ?? cartSubtotal
  const diskon = Math.min(subtotal, Number(voucher?.diskon) || 0)
  const total = voucher?.total_harga ?? subtotal - diskon
  const ticketPrice = (item) => voucher?.harga_tiket?.[item.ticketId ?? item.id] ?? item.harga

  if (!event || items.length === 0) {
    return (
      <div className="container-page py-20">
        <Card>
          <EmptyState
            icon={Info}
            title="Belum ada tiket dipilih"
            description="Silakan pilih event dan tiket terlebih dahulu."
            action={<Link to="/"><Button>Jelajahi Event</Button></Link>}
          />
        </Card>
      </div>
    )
  }

  const validate = () => {
    const e = {}
    if (!form.nama.trim()) e.nama = 'Nama lengkap wajib diisi'
    if (!form.email.trim()) e.email = 'Email wajib diisi'
    else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email)) e.email = 'Format email tidak valid'
    if (!form.whatsapp.trim()) e.whatsapp = 'Nomor WhatsApp wajib diisi'
    else if (!/^[0-9+\-\s]{8,16}$/.test(form.whatsapp)) e.whatsapp = 'Format WhatsApp tidak valid'
    collectFieldErrors(relevantFields, form, e)
    for (const addon of eligibleAddons) {
      const id = Number(addon.id)
      const quantity = Number(addonQuantities[id]) || 0
      const names = addonHolderNames[id] || []
      for (let index = 0; index < quantity; index++) {
        if (!String(names[index] || '').trim()) e[`addon_holder_${id}_${index}`] = `Nama peserta tambahan ${index + 1} wajib diisi`
      }
    }
    setErrors(e)
    return Object.keys(e).length === 0
  }

  const applyVoucher = async () => {
    const code = voucherCode.trim().toUpperCase()
    if (!code || checkingVoucher || submitting) return
    setCheckingVoucher(true)
    setVoucherMsg(null)
    try {
      const res = await publicApi.validateVoucher({ kode: code, event_id: event.id, items: orderItems })
      setVoucherQuote({ ...res, cartKey })
      setVoucherMsg({ type: 'success', text: `Voucher ${res.kode} berhasil dipakai!` })
    } catch (err) {
      setVoucherQuote(null)
      setVoucherMsg({ type: 'error', text: err.message })
    } finally {
      setCheckingVoucher(false)
    }
  }

  const removeVoucher = () => {
    setVoucherQuote(null)
    setVoucherCode('')
    setVoucherMsg(null)
  }

  const handleCheckout = async () => {
    if (checkingVoucher || submitting) return
    setCheckoutError(null)
    const duplicate = duplicateBuyerField(relevantFields.map(({ field, ticketId, inputKey }) => ({
      label: field.label, ticketKeys: ticketId === null ? null : [ticketId], inputKey,
    })))
    if (duplicate) {
      setCheckoutError(`Kolom “${duplicate}” terdaftar dua kali untuk pesanan ini. Hubungi penyelenggara sebelum melanjutkan.`)
      return
    }
    if (!validate()) return
    updateDraft({ items, event, buyer: { ...form, addon_holder_names: addonHolderNames }, voucher })

    const orderLevel = {}
    const perTicket = {}
    for (const { field: f, ticketId, inputKey } of relevantFields) {
      const value = form[inputKey] ?? ''
      if (ticketId !== null) {
        perTicket[ticketId] = { ...(perTicket[ticketId] || {}), [f.label]: value }
      } else {
        orderLevel[f.label] = value
      }
    }
    const formData = {}
    if (Object.keys(orderLevel).length) formData.order = orderLevel
    if (Object.keys(perTicket).length) formData.tickets = perTicket
    const ticketHolders = {}
    for (const addon of eligibleAddons) {
      const id = Number(addon.id)
      const quantity = Number(addonQuantities[id]) || 0
      if (quantity > 0) ticketHolders[id] = (addonHolderNames[id] || []).slice(0, quantity).map((name) => name.trim())
    }
    if (Object.keys(ticketHolders).length) formData.ticket_holders = ticketHolders

    const getSocialVal = (socialKey) => {
      const found = globalFields.find(({ field: f }) => f.key === socialKey || f.label.toLowerCase() === socialKey)
      return found ? (form[found.inputKey] || null) : null
    }

    const payload = {
      event_id: event.id,
      nama: form.nama,
      email: form.email,
      whatsapp: form.whatsapp,
      instagram: getSocialVal('instagram'),
      tiktok: getSocialVal('tiktok'),
      threads: getSocialVal('threads'),
      form_data: formData,
      voucher_code: voucher?.kode || null,
      items: orderItems,
    }
    try {
      setSubmitting(true)
      setPayError(null)
      const created = await createOrder(payload)

      // Total Rp 0 sudah dilunasi server (lihat OrderController) supaya QR
      // langsung terbit. Tidak ada gateway yang perlu dibayar, jadi jangan
      // minta pembeli menekan tombol bayar lagi.
      if (created?.status === 'lunas') {
        // createOrder() sudah menyimpan kode order terakhir, jadi halaman
        // sukses bisa memuatnya sendiri. Sertakan juga di query agar refresh
        // halaman tetap menunjuk order yang benar.
        navigate(`/pembayaran/berhasil?order=${encodeURIComponent(created.kode_order)}`)
        return
      }

      setPendingOrder(created)
    } catch (err) {
      if (err.errors) {
        const fieldErrMap = {}
        for (const [errKey, messages] of Object.entries(err.errors)) {
          const msg = Array.isArray(messages) ? messages[0] : messages
          const matches = relevantFields.filter(({ field: f, ticketId }) =>
            `form_data.${f.id}` === errKey || f.key === errKey || f.label === errKey ||
            (ticketId !== null && `form_data.tickets.${ticketId}.${f.id}` === errKey))
          if (matches.length) {
            for (const { inputKey } of matches) fieldErrMap[inputKey] = msg
          } else {
            fieldErrMap[errKey] = msg
          }
        }
        setErrors((prev) => ({ ...prev, ...fieldErrMap }))
      }
      setCheckoutError(err.message || 'Gagal memproses pesanan. Periksa kembali data formulir.')
    } finally {
      setSubmitting(false)
    }
  }

  const handlePay = async () => {
    if (!pendingOrder) return
    setPayError(null)

    const provider = pendingOrder.payment_provider
    const hosted = isHostedProvider(provider)

    if (hosted) {
      if (!pendingOrder.payment_url) {
        setPayError(`Link pembayaran ${paymentProviderLabel(provider) ?? 'penyedia pembayaran'} belum tersedia. Coba beberapa saat lagi.`)
        return
      }
      window.location.href = pendingOrder.payment_url
      return
    }

    try {
      setPaying(true)
      await markPaid()
      navigate('/pembayaran/berhasil')
    } catch (err) {
      setPayError(err.message)
    } finally {
      setPaying(false)
    }
  }

  const set = (key, value) => setForm((f) => ({ ...f, [key]: value }))
  const setAddonQuantity = (addonId, value) => {
    const id = Number(addonId)
    const quantity = Math.max(0, Math.floor(Number(value) || 0))
    setAddonQuantities((current) => ({ ...current, [id]: quantity }))
    setAddonHolderNames((current) => ({
      ...current,
      [id]: Array.from({ length: quantity }, (_, index) => current[id]?.[index] || ''),
    }))
  }
  const setAddonHolderName = (addonId, index, value) => {
    const id = Number(addonId)
    setAddonHolderNames((current) => {
      const names = [...(current[id] || [])]
      names[index] = value
      return { ...current, [id]: names }
    })
  }

  return (
    <div className="container-page py-8">
      <Link to={`/event/${event.slug}`} className="mb-4 inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-brand-700">
        <ArrowLeft size={16} /> Kembali ke event
      </Link>
      <h1 className="mb-6 text-2xl font-bold text-slate-900">Checkout</h1>

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="min-w-0 space-y-6 lg:col-span-2">
          <Card className="p-6">
            <h2 className="mb-4 text-lg font-bold text-slate-900">Data Pembeli</h2>
            <div className="grid gap-4 sm:grid-cols-2">
              <Field label="Nama Lengkap" required error={errors.nama}>
                <Input value={form.nama} onChange={(e) => set('nama', e.target.value)} placeholder="Sesuai identitas" />
              </Field>
              <Field label="Email Aktif" required error={errors.email}>
                <Input type="email" value={form.email} onChange={(e) => set('email', e.target.value)} placeholder="nama@email.com" />
              </Field>
              <Field label="Nomor WhatsApp" required error={errors.whatsapp}>
                <Input value={form.whatsapp} onChange={(e) => set('whatsapp', e.target.value)} placeholder="08xxxxxxxxxx" />
              </Field>
              {globalFields.map(({ field: f, inputKey }) => (
                <Field key={inputKey} label={f.label} required={f.wajib} error={errors[inputKey]} hint={f.wajib ? undefined : 'Opsional'}>
                  <Input
                    type={f.tipe === 'nomor' ? 'number' : f.tipe === 'email' ? 'email' : 'text'}
                    value={form[inputKey] || ''}
                    onChange={(e) => set(inputKey, e.target.value)}
                    placeholder={f.tipe === 'sosial' ? `@${f.key || ''}` : `Isi ${f.label}`}
                  />
                </Field>
              ))}
            </div>
          </Card>

          {eligibleAddons.length > 0 && (
            <Card className="p-6">
              <h2 className="mb-1 text-lg font-bold text-slate-900">Peserta tambahan untuk tiket pilihanmu</h2>
              <p className="mb-4 text-sm text-slate-500">Pilih addon opsional; setiap peserta tambahan mengisi nama sendiri dan akan mendapat tiket/QR sendiri. Bisa dibeli sekarang atau setelah pesanan utama lunas.</p>
              <div className="space-y-4">
                {eligibleAddons.map((addon) => {
                  const parentId = Number(addon.addon_for_ticket_type_id)
                  const parent = primaryItems.find((item) => Number(item.ticketId ?? item.id) === parentId)
                  const perParentLimit = Number(addon.max_per_order) || 1
                  const maxQuantity = maxAddonQuantity(addon)
                  const id = Number(addon.id)
                  const quantity = Math.min(Number(addonQuantities[id]) || 0, maxQuantity)
                  const names = addonHolderNames[id] || []
                  return (
                    <div key={addon.id} className="space-y-3 rounded-xl border border-slate-200 p-3">
                      <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                          <p className="font-semibold text-slate-800">{addon.nama_tiket}</p>
                          <p className="text-xs text-slate-500">Untuk {parent?.nama_tiket || addon.main_ticket_name} · {formatRupiah(addon.harga)} per peserta tambahan</p>
                          <p className="text-xs text-slate-500">Maks. {maxQuantity} peserta ({perParentLimit} per tiket utama)</p>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                          <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            aria-label={`Kurangi ${addon.nama_tiket}`}
                            disabled={quantity <= 0 || submitting}
                            onClick={() => setAddonQuantity(id, quantity - 1)}
                          >−</Button>
                          <span className="min-w-5 text-center font-semibold">{quantity}</span>
                          <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            aria-label={`Tambah ${addon.nama_tiket}`}
                            disabled={quantity >= maxQuantity || submitting}
                            onClick={() => setAddonQuantity(id, Math.min(maxQuantity, quantity + 1))}
                          >+</Button>
                        </div>
                      </div>
                      {quantity > 0 && (
                        <div className="grid gap-3 border-t border-slate-100 pt-3 sm:grid-cols-2">
                          {Array.from({ length: quantity }, (_, index) => (
                            <Field
                              key={`${id}-${index}`}
                              label={`Nama peserta tambahan ${index + 1}`}
                              required
                              error={errors[`addon_holder_${id}_${index}`]}
                            >
                              <Input
                                value={names[index] || ''}
                                onChange={(e) => setAddonHolderName(id, index, e.target.value)}
                                placeholder="Nama sesuai identitas"
                                maxLength={120}
                              />
                            </Field>
                          ))}
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
            </Card>
          )}

          <Card className="p-6">
            <h2 className="mb-4 text-lg font-bold text-slate-900">Kode Voucher</h2>
            <div className="flex gap-2">
              <Input
                value={voucherCode}
                onChange={(e) => setVoucherCode(e.target.value.toUpperCase())}
                placeholder="Masukkan kode promo"
                disabled={!!voucher || checkingVoucher || submitting}
              />
              {voucher ? (
                <Button variant="secondary" onClick={removeVoucher}>Hapus</Button>
              ) : (
                <Button variant="secondary" onClick={applyVoucher} disabled={checkingVoucher || submitting}><BadgePercent size={16} /> {checkingVoucher ? 'Memeriksa…' : 'Pakai'}</Button>
              )}
            </div>
            {voucherMsg && (
              <p className={cn('mt-2 text-sm font-medium', voucherMsg.type === 'error' ? 'text-rose-600' : 'text-emerald-600')}>
                {voucherMsg.text}
              </p>
            )}
          </Card>
        </div>

        <div>
          <Card className="p-6 lg:sticky lg:top-24">
            <h2 className="mb-4 text-lg font-bold text-slate-900">Ringkasan Pesanan</h2>
            <div className="rounded-xl bg-slate-50 p-3.5">
              <p className="text-sm font-semibold text-slate-800">{event.nama_event}</p>
              <p className="text-xs text-slate-500">{event.lokasi}</p>
            </div>
            <div className="mt-4 space-y-4">
              {itemGroups.map(({ session, bundle, items: sessionItems }, index) => (
                <div key={session?.id || `event-${index}`} className="space-y-3">
                  {session && (
                    <div className="rounded-[var(--radius-control)] bg-brand-50 p-3 ring-1 ring-brand-100">
                      <p className="text-xs font-bold uppercase tracking-wide text-brand-700">{session.label}</p>
                      <p className="text-sm font-semibold text-slate-800">{session.nama_session}</p>
                      <p className="text-xs text-slate-500">{formatTanggal(session.tanggal_mulai, { withTime: true })}</p>
                    </div>
                  )}
                  {bundle && (
                    <div className="flex items-center gap-2 rounded-[var(--radius-control)] bg-brand-50 p-3 ring-1 ring-brand-100">
                      <Layers size={15} className="text-brand-700" />
                      <div>
                        <p className="text-xs font-bold uppercase tracking-wide text-brand-700">Paket Multi-Hari</p>
                        <p className="text-sm font-semibold text-slate-800">Berlaku untuk semua hari yang tercakup</p>
                      </div>
                    </div>
                  )}
                  {sessionItems.map((it) => (
                    <div key={it.id} className="flex items-start justify-between gap-3 text-sm">
                      <div>
                        <p className="font-medium text-slate-700">{it.nama_tiket}</p>
                        <p className="text-xs text-slate-500">{formatRupiah(ticketPrice(it))} × {it.jumlah}</p>
                      </div>
                      <p className="font-semibold text-slate-800">{formatRupiah(ticketPrice(it) * it.jumlah)}</p>
                    </div>
                  ))}
                  {sessionItems.map((it) => {
                    const fields = relevantFields.filter(({ ticketId }) => ticketId === Number(it.ticketId ?? it.id))
                    if (!fields.length) return null
                    return (
                        <div key={it.id} className="space-y-3 rounded-[var(--radius-control)] bg-brand-50 p-3 ring-1 ring-brand-100">
                          <p className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-brand-700">
                            <FormInput size={14} /> Data tambahan: {it.nama_tiket}
                          </p>
                          {fields.map(({ field: f, inputKey }) => (
                            <Field key={inputKey} label={f.label} required={f.wajib} error={errors[inputKey]} hint={f.wajib ? undefined : 'Opsional'}>
                              <Input
                                type={f.tipe === 'nomor' ? 'number' : f.tipe === 'email' ? 'email' : 'text'}
                                value={form[inputKey] || ''}
                                onChange={(e) => set(inputKey, e.target.value)}
                                placeholder={f.tipe === 'sosial' ? `@${f.key || ''}` : `Isi ${f.label}`}
                              />
                            </Field>
                          ))}
                        </div>
                    )
                  })}
                </div>
              ))}
            </div>
            <div className="mt-4 space-y-2 border-t border-slate-100 pt-4 text-sm">
              <div className="flex justify-between text-slate-500">
                <span>Subtotal</span>
                <span>{formatRupiah(subtotal)}</span>
              </div>
              {diskon > 0 && (
                <div className="flex justify-between text-emerald-600">
                  <span className="flex items-center gap-1"><Check size={14} /> Diskon {voucher?.kode}</span>
                  <span>-{formatRupiah(diskon)}</span>
                </div>
              )}
              <div className="flex justify-between border-t border-slate-100 pt-2 text-base">
                <span className="font-semibold text-slate-800">Total Bayar</span>
                <span className="font-bold text-brand-700">{formatRupiah(total)}</span>
              </div>
            </div>

            {checkoutError && (
              <div className="mt-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm font-medium text-rose-700">
                {checkoutError}
              </div>
            )}

            <Button className="mt-5 w-full" size="lg" onClick={handleCheckout} disabled={submitting || checkingVoucher}>
              <TicketIcon size={18} /> {submitting ? 'Memproses...' : 'Checkout'}
            </Button>
            <p className="mt-3 text-center text-xs text-slate-400">
              Dengan checkout kamu menyetujui Syarat & Ketentuan Nontix.
            </p>
          </Card>
        </div>
      </div>

      <Modal
        open={!!pendingOrder}
        onClose={() => { if (!paying) setPendingOrder(null) }}
        title="Detail Pesanan"
        footer={
          <>
            <Button variant="secondary" onClick={() => setPendingOrder(null)} disabled={paying}>Kembali</Button>
            <Button onClick={handlePay} disabled={paying}>
              {paying ? 'Memproses...' : 'Bayar Sekarang'}
            </Button>
          </>
        }
      >
        {pendingOrder && (
          <div className="space-y-4">
            <div className="rounded-xl bg-slate-50 p-4 text-sm">
              <div className="flex items-center justify-between">
                <span className="text-slate-500">Kode Pesanan</span>
                <span className="font-mono font-bold text-slate-800">{pendingOrder.kode_order}</span>
              </div>
              <div className="mt-2 flex items-center justify-between gap-3">
                <span className="text-slate-500">Event</span>
                <span className="truncate text-right font-medium text-slate-700">{pendingOrder.event?.nama_event}</span>
              </div>
              <div className="mt-2 flex items-center justify-between gap-3">
                <span className="text-slate-500">Pembeli</span>
                <span className="truncate text-right font-medium text-slate-700">{pendingOrder.buyer?.nama}</span>
              </div>
            </div>

            <div className="space-y-2 text-sm">
              {pendingOrder.items?.map((it) => (
                <div key={it.id} className="flex items-start justify-between gap-3">
                  <span className="text-slate-600">{it.nama_tiket} × {it.jumlah}</span>
                  <span className="shrink-0 font-medium text-slate-800">{formatRupiah(it.harga * it.jumlah)}</span>
                </div>
              ))}
            </div>

            <div className="space-y-1 border-t border-slate-100 pt-3 text-sm">
              <div className="flex justify-between text-slate-500"><span>Subtotal</span><span>{formatRupiah(pendingOrder.subtotal)}</span></div>
              {pendingOrder.diskon > 0 && (
                <div className="flex justify-between text-emerald-600"><span>Diskon</span><span>-{formatRupiah(pendingOrder.diskon)}</span></div>
              )}
              <div className="flex justify-between pt-1 text-base">
                <span className="font-semibold text-slate-800">Total Bayar</span>
                <span className="font-bold text-brand-700">{formatRupiah(pendingOrder.total)}</span>
              </div>
            </div>

            {payError && <p className="text-sm font-medium text-rose-600">{payError}</p>}

            {isHostedProvider(pendingOrder.payment_provider) && (
              <p className="text-xs text-slate-400">
                Kamu akan diarahkan ke halaman pembayaran aman {paymentProviderLabel(pendingOrder.payment_provider)}.
              </p>
            )}
          </div>
        )}
      </Modal>
    </div>
  )
}
