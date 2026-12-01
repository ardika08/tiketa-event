import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import {
  ArrowLeft, Save, Send, Plus, Trash2, GripVertical, Info,
  AlertTriangle, Pencil, Power, PowerOff, Ticket as TicketIcon, Download,
} from 'lucide-react'
import { Button, Card, Field, Input, Select, Textarea, Badge, PageHeader, Modal } from '../../components/ui'
import { ImagePicker } from '../../components/ImagePicker'
import { KATEGORI } from '../../lib/constants'
import { ticketSessionIds, isBundleTicket } from '../../lib/ticketGroups'
import { partnerApi } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { normalizeEvent } from '../../lib/normalize'
import { duplicateBuyerField } from '../../lib/buyerFields'
import { cn, formatRupiah } from '../../lib/utils'

/**
 * Cari celah jam antar kategori tiket — mis. Baby Shower tutup 10:00 tapi
 * Reguler baru buka 10:30: selama 30 menit itu semua QR ditolak di gerbang.
 * Kategori tanpa jam masuk (bebas masuk kapan saja) tidak ikut dihitung.
 */
function cariCelahJam(daftar) {
  const berjadwal = daftar
    .filter((t) => t.jam_masuk_mulai && t.jam_masuk_selesai && t.jam_masuk_mulai < t.jam_masuk_selesai)
    .map((t) => ({ nama: t.nama_tiket || 'Tanpa nama', mulai: t.jam_masuk_mulai, selesai: t.jam_masuk_selesai }))
    .sort((a, b) => a.mulai.localeCompare(b.mulai))

  const celah = []
  const bentrok = []

  for (let i = 0; i < berjadwal.length - 1; i += 1) {
    const ini = berjadwal[i]
    const lanjut = berjadwal[i + 1]
    if (ini.selesai < lanjut.mulai) {
      celah.push({ dari: ini.selesai, ke: lanjut.mulai, sebelum: ini.nama, sesudah: lanjut.nama })
    } else if (ini.selesai > lanjut.mulai) {
      bentrok.push({ nama: ini.nama, dengan: lanjut.nama })
    }
  }

  return { celah, bentrok, jumlahBerjadwal: berjadwal.length }
}

const TABS = [
  { id: 'info', label: 'Informasi Event' },
  { id: 'sesi', label: 'Sesi / Hari' },
  { id: 'tiket', label: 'Jenis Tiket & Kuota' },
  { id: 'form', label: 'Formulir Pembeli' },
  { id: 'gate', label: 'Gate' },
  { id: 'seat', label: 'Denah' },
  { id: 'staff', label: 'Staff' },
]

function TicketScopePicker({ field, tickets, onChange }) {
  const keys = field.ticket_keys
  const options = tickets.filter((ticket) => ticket.nama_tiket)
  const selected = options.filter((ticket) => keys?.includes(String(ticket._key)))
  let summary = 'Pilih tiket'
  if (keys === null) summary = 'Semua tiket'
  else if (selected.length === 1) summary = selected[0].nama_tiket
  else if (selected.length) summary = `${selected.length} tiket dipilih`

  return (
    <details className="w-full max-w-[250px] rounded-xl border border-slate-200 bg-white text-sm text-slate-700">
      <summary className="cursor-pointer break-words px-3 py-2.5 font-medium focus-visible:ring-2 focus-visible:ring-brand-500" aria-label={`${summary} — cakupan ${field.label}`}>
        {summary}
      </summary>
      <fieldset className="space-y-2 border-t border-slate-100 p-3">
        <legend className="sr-only">Tiket untuk {field.label}</legend>
        <div className="flex flex-wrap gap-x-3 gap-y-1">
          <button type="button" onClick={() => onChange(null)} aria-pressed={keys === null} className="min-h-6 font-semibold text-brand-700 underline">Semua tiket</button>
          {options.length > 0 && (
            <button type="button" onClick={() => onChange(options.map((ticket) => String(ticket._key)))} className="min-h-6 font-semibold text-brand-700 underline">Centang semua yang ada</button>
          )}
        </div>
        <div className="max-h-56 overflow-y-auto">
          {options.map((ticket) => {
            const key = String(ticket._key)
            return (
              <label key={key} className="flex min-h-7 cursor-pointer items-center gap-2 py-0.5">
                <input type="checkbox" checked={keys?.includes(key) ?? false} onChange={(e) =>
                  onChange(e.target.checked ? [...(keys ?? []), key] : keys.filter((id) => id !== key))} />
                <span className="min-w-0 break-words">{ticket.nama_tiket}</span>
              </label>
            )
          })}
        </div>
      </fieldset>
    </details>
  )
}

export default function EventForm() {
  const { id } = useParams()
  return <EventFormEditor key={id} id={id} />
}

function EventFormEditor({ id }) {
  const navigate = useNavigate()
  const isNew = id === 'baru'

  const { data, reload: reloadEvent } = useApi(() => (isNew ? Promise.resolve(null) : partnerApi.event(id)), [id])
  const existing = useMemo(() => normalizeEvent(data?.data), [data])
  const { data: gatesData } = useApi(() => partnerApi.gates(), [])
  const { data: staffsData } = useApi(() => partnerApi.staffs(), [])
  const { data: fieldsData, reload: reloadFields } = useApi(() => partnerApi.formFields(), [])

  const [tab, setTab] = useState('info')
  const [saved, setSaved] = useState(false)
  const [saving, setSaving] = useState(false)
  const savingRef = useRef(false)
  const createdEventId = useRef(null)
  const [form, setForm] = useState({
    nama_event: '',
    kategori: 'Konser',
    tanggal_mulai: '',
    tanggal_selesai: '',
    lokasi: '',
    deskripsi: '',
    hero_image_url: '',
    syarat_ketentuan: '',
    status: 'draft',
  })
  const [tiket, setTiket] = useState([])
  const [sessions, setSessions] = useState([])
  const [eventSessions, setEventSessions] = useState([])
  const [originalTicketIds, setOriginalTicketIds] = useState([])
  const [fields, setFields] = useState([])
  const [originalFieldIds, setOriginalFieldIds] = useState([])
  const [gates, setGates] = useState([])
  const [staffs, setStaffs] = useState([])
  const [denah, setDenah] = useState({ nama: 'Layout Utama', gambar_url: '' })

  useEffect(() => {
    if (!existing) return
    setForm({ ...existing })
    setTiket((existing.tiket || []).map((t) => ({
      ...t,
      _key: t.id,
      addon_for_ticket_type_key: t.addon_for_ticket_type_id ? String(t.addon_for_ticket_type_id) : '',
    })))
    setSessions((existing.sessions || []).map((s) => ({ ...s, _key: s.id })))
    setEventSessions(existing.sessions || [])
    setOriginalTicketIds((existing.tiket || []).map((t) => t.id))
  }, [existing])

  useEffect(() => { if (gatesData) setGates(gatesData.data || []) }, [gatesData])
  useEffect(() => { if (staffsData) setStaffs(staffsData.data || []) }, [staffsData])
  useEffect(() => {
    if (!fieldsData) return
    // Hanya field milik event ini + field organizer-level (event_id NULL).
    const mine = (fieldsData.data || []).filter((f) => !f.event_id || f.event_id === existing?.id)
    setFields(mine.map((f) => ({
      ...f,
      ticket_keys: f.ticket_type_ids?.map(String) ?? (f.ticket_type_id == null ? null : [String(f.ticket_type_id)]),
      _key: f.id,
    })))
    setOriginalFieldIds(mine.map((f) => f.id))
  }, [fieldsData, existing?.id])

  const set = (key, value) => setForm((f) => ({ ...f, [key]: value }))

  const save = async (status) => {
    if (savingRef.current) return
    if (draft?.addon_enabled && !(draft.addon_name || '').trim()) {
      setTab('tiket')
      window.alert('Nama addon peserta tambahan wajib diisi.')
      return
    }
    if (draft?.addon_enabled && (Number(draft.addon_quota) < 1 || Number(draft.addon_max_per_main) < 1)) {
      setTab('tiket')
      window.alert('Kuota dan batas peserta addon per tiket utama minimal 1.')
      return
    }

    // Kalau modal edit tiket masih terbuka, isiannya belum masuk daftar.
    // Tanpa ini, perubahan terakhir partner hilang tanpa peringatan.
    const tiketFinal = gabungDraft(tiket)
    if (draft) { setTiket(tiketFinal); setTiketModal(null); setDraft(null) }

    const namedTicketKeys = new Set(tiketFinal.filter((t) => t.nama_tiket).map((t) => String(t._key)))
    const unassignedField = fields.find((f) => f.ticket_keys !== null && !f.ticket_keys.some((key) => namedTicketKeys.has(key)))
    if (unassignedField) {
      setTab('form')
      window.alert(`Pilih minimal satu tiket untuk “${unassignedField.label}”, atau ubah menjadi Semua tiket.`)
      return
    }

    const duplicate = duplicateBuyerField(fields.filter((f) => f.status !== 'nonaktif').map((f) => ({
      label: f.label || '', ticketKeys: f.ticket_keys?.filter((key) => namedTicketKeys.has(key)) ?? null,
    })))
    if (duplicate) {
      setTab('form')
      window.alert(`“${duplicate}” dipakai lebih dari sekali pada cakupan yang sama. Ubah nama kolom atau pilih tiket yang berbeda.`)
      return
    }

    // FASE 3: kategori tiket wajib punya minimal 1 sesi. Kategori tanpa sesi
    // menghasilkan QR yang tidak bisa dipakai check-in di gate mana pun.
    const tanpaSesi = tiketFinal.filter((t) => t.nama_tiket && ticketSessionIds(t).length === 0)
    if (tanpaSesi.length > 0) {
      const daftar = tanpaSesi.map((t) => `• ${t.nama_tiket}`).join('\n')
      window.alert(
        eventSessions.length === 0
          ? `Event ini belum punya sesi/hari.\n\nBuka tab "Sesi", tambahkan minimal 1 sesi, lalu pilih sesi itu di setiap kategori tiket.\n\nKategori yang belum punya sesi:\n${daftar}`
          : `Setiap kategori tiket wajib punya minimal 1 sesi, supaya QR-nya bisa dipakai check-in.\n\nKategori yang belum punya sesi:\n${daftar}`,
      )
      return
    }

    const unpairedAddon = tiketFinal.find((t) => t.is_addon && !tiketFinal.some((parent) => !parent.is_addon && String(parent._key) === String(t.addon_for_ticket_type_key)))
    if (unpairedAddon) {
      setTab('tiket')
      window.alert(`Pilih tiket utama pasangan untuk addon “${unpairedAddon.nama_tiket}”.`)
      return
    }

    savingRef.current = true
    setSaving(true)
    try {
      const sessionsPayload = sessions
        .filter((s) => s.label || s.nama_session)
        .map((s, i) => ({
          id: s.id || undefined,
          label: (s.label || `Day ${i + 1}`).trim(),
          nama_session: (s.nama_session || `Sesi ${i + 1}`).trim(),
          tanggal_mulai: s.tanggal_mulai || null,
          tanggal_selesai: s.tanggal_selesai || null,
          lokasi: s.lokasi || null,
          kapasitas: Number(s.kapasitas) || 0,
          urutan: Number(s.urutan) || i + 1,
          status: s.status || 'aktif',
        }))

      const eventPayload = {
        nama_event: form.nama_event,
        kategori: form.kategori,
        deskripsi: form.deskripsi,
        hero_image_url: form.hero_image_url,
        tanggal_mulai: form.tanggal_mulai || null,
        tanggal_selesai: form.tanggal_selesai || null,
        lokasi: form.lokasi,
        syarat_ketentuan: form.syarat_ketentuan,
        sembunyikan_sisa_kuota: !!form.sembunyikan_sisa_kuota,
        status: status || form.status,
        sessions: sessionsPayload,
      }

      // Simpan ID segera, meski penyimpanan tiket atau formulir nanti gagal.
      let eventId = isNew ? createdEventId.current : existing?.id
      if (isNew && !eventId) {
        const res = await partnerApi.createEvent(eventPayload)
        eventId = res.data.id
        createdEventId.current = eventId
      } else {
        await partnerApi.updateEvent(eventId, eventPayload)
      }

      // Addon disimpan setelah semua tiket utama agar tiket utama baru sudah punya ID.
      const ticketsToSave = [...tiketFinal].sort((a, b) => Number(!!a.is_addon) - Number(!!b.is_addon))
      const keptIds = []
      const ticketIdByKey = new Map()
      for (const t of ticketsToSave) {
        if (!t.nama_tiket) continue
        const ticketPayload = {
          event_id: eventId,
          nama_tiket: t.nama_tiket,
          harga: Number(t.harga) || 0,
          kuota: Number(t.kuota) || 0,
          max_per_order: Number(t.max_per_order) || 1,
          jam_masuk_mulai: t.jam_masuk_mulai || null,
          jam_masuk_selesai: t.jam_masuk_selesai || null,
          gambar_url: t.gambar_url || null,
          status: t.status || 'aktif',
          is_addon: !!t.is_addon,
          addon_for_ticket_type_id: t.is_addon
            ? ticketIdByKey.get(String(t.addon_for_ticket_type_key)) ?? Number(t.addon_for_ticket_type_key)
            : null,
          session_ids: ticketSessionIds(t),
        }
        if (t.id) {
          await partnerApi.updateTicketType(t.id, ticketPayload)
          keptIds.push(t.id)
          ticketIdByKey.set(String(t._key), t.id)
        } else {
          const res = await partnerApi.createTicketType(ticketPayload)
          const ticketId = res.data.id
          setTiket((list) => list.map((row) => row._key === t._key ? { ...row, id: ticketId } : row))
          setOriginalTicketIds((ids) => [...ids, ticketId])
          keptIds.push(ticketId)
          ticketIdByKey.set(String(t._key), ticketId)
        }
      }
      for (const oldId of originalTicketIds) {
        if (oldId && !keptIds.includes(oldId)) {
          await partnerApi.deleteTicketType(oldId)
          setOriginalTicketIds((ids) => ids.filter((ticketId) => ticketId !== oldId))
        }
      }

      // Formulir custom: simpan field sungguhan (create/update/delete) + scope tiket.
      const keptFieldIds = []
      let fieldUrutan = 1
      for (const f of fields.filter((x) => !x.event_id || x.event_id === eventId)) {
        const targetIds = f.ticket_keys?.filter((key) => ticketIdByKey.has(key)).map((key) => ticketIdByKey.get(key)) ?? null
        const payload = {
          label: (f.label || '').trim() || 'Field Baru',
          tipe: f.tipe || 'teks',
          wajib: !!f.wajib,
          urutan: fieldUrutan++,
          ticket_type_ids: targetIds,
        }
        if (!f.id) {
          const res = await partnerApi.createFormField({ ...payload, event_id: eventId })
          const fieldId = res.data.id
          setFields((list) => list.map((row) => row._key === f._key ? { ...row, id: fieldId, event_id: eventId } : row))
          setOriginalFieldIds((ids) => [...ids, fieldId])
          keptFieldIds.push(fieldId)
        } else {
          const upd = { ...payload }
          if (!f.event_id && targetIds) upd.event_id = eventId // field organizer-level di-scope ke event ini
          await partnerApi.updateFormField(f.id, upd)
          if (upd.event_id) {
            setFields((list) => list.map((row) => row._key === f._key ? { ...row, event_id: eventId } : row))
          }
          keptFieldIds.push(f.id)
        }
      }
      for (const oldId of originalFieldIds) {
        if (oldId && !keptFieldIds.includes(oldId)) {
          await partnerApi.deleteFormField(oldId)
          setOriginalFieldIds((ids) => ids.filter((fieldId) => fieldId !== oldId))
        }
      }

      await reloadFields() // sinkronkan state fields dengan data terbaru dari server

      setSaved(true)
      setTimeout(() => setSaved(false), 2500)
      if (isNew) navigate(`/partner/master/event/${eventId}`)
      else await reloadEvent()
    } catch (err) {
      window.alert(err.message)
    } finally {
      savingRef.current = false
      setSaving(false)
    }
  }

  const addSession = () =>
    setSessions((list) => [
      ...list,
      {
        _key: `new-${Date.now()}`,
        id: null,
        label: `Day ${list.length + 1}`,
        nama_session: '',
        tanggal_mulai: '',
        tanggal_selesai: '',
        lokasi: '',
        kapasitas: 0,
        urutan: list.length + 1,
        status: 'aktif',
      },
    ])

  const updateSession = (key, field, value) =>
    setSessions((list) => list.map((s) => (s._key === key ? { ...s, [field]: value } : s)))

  const removeSession = (key) => setSessions((list) => list.filter((s) => s._key !== key))

  // Modal edit tiket: tiket di tab ini masih DRAF di memori (belum tersimpan
  // ke server), jadi perubahannya ditahan dulu di `draft`, lalu baru masuk ke
  // daftar saat partner menekan Simpan. Dengan begitu tabel tetap ringkas
  // walau tiketnya banyak, dan tombol Batal benar-benar membatalkan.
  const [tiketModal, setTiketModal] = useState(null) // _key tiket yang diedit
  const [draft, setDraft] = useState(null)

  const getAddonForTicket = (list, parentKey) => list.find((row) =>
    row.is_addon && String(row.addon_for_ticket_type_key) === String(parentKey),
  )

  const bukaModalTiket = (t) => {
    const addon = getAddonForTicket(tiket, t._key)
    setTiketModal(t._key)
    setDraft({
      ...t,
      is_addon: false,
      session_ids: [...ticketSessionIds(t)],
      addon_enabled: !!addon && addon.status !== 'nonaktif',
      addon_row_key: addon?._key ?? null,
      addon_row_id: addon?.id ?? null,
      addon_name: addon?.nama_tiket || '',
      addon_price: Number(addon?.harga) || 0,
      addon_quota: Number(addon?.kuota) || Math.max(1, Number(t.kuota) || 1),
      addon_max_per_main: Number(addon?.max_per_order) || 2,
    })
  }

  // Batal pada tiket BARU berarti membuang baris kosongnya. Tanpa ini,
  // daftar menyimpan entri tanpa nama yang membingungkan saat event disimpan.
  const batalDraft = () => {
    if (draft && !draft.id && !(draft.nama_tiket || '').trim()) {
      setTiket((l) => l.filter((x) => x._key !== draft._key))
    }
    setTiketModal(null)
    setDraft(null)
  }

  const ubahDraft = (field, value) => setDraft((d) => (d ? { ...d, [field]: value } : d))

  const toggleDraftSession = (sessionId) => {
    setDraft((d) => {
      if (!d) return d
      const ada = ticketSessionIds(d).includes(sessionId)
      return {
        ...d,
        session_ids: ada
          ? ticketSessionIds(d).filter((s) => s !== sessionId)
          : [...ticketSessionIds(d), sessionId],
      }
    })
  }

  const gabungDraft = (daftar) => {
    if (!draft) return daftar.filter((t) => (t.nama_tiket || '').trim() || t.id)

    const current = daftar.find((t) => String(t._key) === String(draft._key))
    const addon = getAddonForTicket(daftar, draft._key)
    const {
      addon_enabled, addon_row_key, addon_row_id, addon_name, addon_price,
      addon_quota, addon_max_per_main, ...mainDraft
    } = draft
    const main = {
      ...mainDraft,
      id: current?.id ?? mainDraft.id,
      nama_tiket: (mainDraft.nama_tiket || '').trim(),
      is_addon: false,
      addon_for_ticket_type_key: '',
    }
    let next = daftar.map((t) => String(t._key) === String(draft._key) ? main : t)

    if (addon_enabled && (addon_name || '').trim()) {
      const child = {
        ...(addon || {}),
        _key: addon?._key ?? addon_row_key ?? `addon-${draft._key}`,
        id: addon?.id ?? addon_row_id ?? null,
        nama_tiket: addon_name.trim(),
        harga: Math.max(0, Number(addon_price) || 0),
        kuota: Math.max(1, Number(addon_quota) || 1),
        max_per_order: Math.max(1, Number(addon_max_per_main) || 1),
        sisa_kuota: addon?.sisa_kuota ?? Math.max(1, Number(addon_quota) || 1),
        jam_masuk_mulai: main.jam_masuk_mulai || null,
        jam_masuk_selesai: main.jam_masuk_selesai || null,
        gambar_url: main.gambar_url || null,
        is_addon: true,
        status: 'aktif',
        addon_for_ticket_type_key: String(main._key),
        session_ids: ticketSessionIds(main),
      }
      next = addon
        ? next.map((t) => String(t._key) === String(addon._key) ? child : t)
        : [...next, child]
    } else if (addon) {
      next = next.map((t) => String(t._key) === String(addon._key) ? { ...t, status: 'nonaktif' } : t)
    }

    return next.filter((t) => (t.nama_tiket || '').trim() || t.id)
  }

  const simpanDraft = () => {
    if (!draft) return
    const nama = (draft.nama_tiket || '').trim()
    if (!nama) return alert('Nama tiket wajib diisi.')
    if (Number(draft.kuota) < 1) return alert('Kuota minimal 1.')
    if (draft.addon_enabled && !(draft.addon_name || '').trim()) return alert('Nama addon peserta tambahan wajib diisi.')
    if (draft.addon_enabled && Number(draft.addon_quota) < 1) return alert('Kuota addon minimal 1.')
    if (draft.addon_enabled && Number(draft.addon_max_per_main) < 1) return alert('Batas addon per tiket utama minimal 1.')
    if (eventSessions.length > 0 && ticketSessionIds(draft).length === 0) {
      return alert('Pilih minimal 1 sesi — tanpa sesi, QR tiket ini tidak bisa dipakai check-in.')
    }
    setTiket((list) => gabungDraft(list))
    setTiketModal(null)
    setDraft(null)
  }

  return (
    <div>
      <Link to="/partner/master/event" className="mb-4 inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-brand-700">
        <ArrowLeft size={16} /> Kembali ke daftar event
      </Link>
      <PageHeader
        title={isNew ? 'Buat Event Baru' : 'Kelola Event'}
        description={isNew ? 'Lengkapi informasi acara sebelum dipublikasikan.' : form.nama_event}
        action={
          <div className="flex gap-2">
            <Button variant="secondary" onClick={() => save('draft')} disabled={saving}><Save size={16} /> {saving ? 'Menyimpan...' : 'Simpan Draf'}</Button>
            <Button onClick={() => save('aktif')} disabled={saving}><Send size={16} /> Terbitkan</Button>
          </div>
        }
      />

      {saved && (
        <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700">
          Perubahan berhasil disimpan.
        </div>
      )}

      <div className="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200">
        {TABS.map((t) => (
          <button
            key={t.id}
            onClick={() => setTab(t.id)}
            className={cn(
              'whitespace-nowrap border-b-2 px-4 py-2.5 text-sm font-medium transition',
              tab === t.id ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700',
            )}
          >
            {t.label}
          </button>
        ))}
      </div>

      {tab === 'info' && (
        <Card className="p-6">
          <div className="grid gap-5 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Field label="Nama Event" required>
                <Input value={form.nama_event} onChange={(e) => set('nama_event', e.target.value)} placeholder="Contoh: Konser Senja Nusantara" />
              </Field>
            </div>
            <Field label="Kategori">
              <Select value={form.kategori} onChange={(e) => set('kategori', e.target.value)}>
                {KATEGORI.map((k) => <option key={k}>{k}</option>)}
              </Select>
            </Field>
            <Field label="Status">
              <Select value={form.status} onChange={(e) => set('status', e.target.value)}>
                <option value="draft">Draf</option>
                <option value="aktif">Aktif</option>
                <option value="selesai">Selesai</option>
              </Select>
            </Field>
            <Field label="Tanggal & Jam Mulai">
              <Input type="datetime-local" value={form.tanggal_mulai?.slice(0, 16) || ''} onChange={(e) => set('tanggal_mulai', e.target.value)} />
            </Field>
            <Field label="Tanggal & Jam Selesai">
              <Input type="datetime-local" value={form.tanggal_selesai?.slice(0, 16) || ''} onChange={(e) => set('tanggal_selesai', e.target.value)} />
            </Field>
            <div className="sm:col-span-2">
              <Field label="Lokasi">
                <Input value={form.lokasi} onChange={(e) => set('lokasi', e.target.value)} placeholder="Nama venue & kota" />
              </Field>
            </div>
            <div className="sm:col-span-2">
              <Field label="Deskripsi">
                <Textarea value={form.deskripsi} onChange={(e) => set('deskripsi', e.target.value)} placeholder="Ceritakan tentang acaramu..." />
              </Field>
            </div>
            <div className="sm:col-span-2">
              <Field label="Gambar Utama" hint="Rasio disarankan 16:9, format JPG/PNG/WEBP maks 2MB">
                <ImagePicker
                  value={form.hero_image_url}
                  onChange={(url) => set('hero_image_url', url)}
                  folder="events"
                  label="Unggah Gambar Utama"
                  previewClassName="h-24 w-40"
                />
              </Field>
            </div>
            <div className="sm:col-span-2">
              <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
                <input
                  type="checkbox"
                  checked={!!form.sembunyikan_sisa_kuota}
                  onChange={(e) => set('sembunyikan_sisa_kuota', e.target.checked)}
                  className="mt-0.5 h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                />
                <span>
                  <span className="block text-sm font-semibold text-slate-800">Sembunyikan sisa kuota dari pembeli</span>
                  <span className="mt-0.5 block text-xs text-slate-500">
                    Jika aktif, halaman publik hanya menampilkan status "Tersedia/Habis" tanpa angka sisa tiket.
                  </span>
                </span>
              </label>
            </div>
            <div className="sm:col-span-2">
              <Field label="Syarat & Ketentuan">
                <Textarea value={form.syarat_ketentuan} onChange={(e) => set('syarat_ketentuan', e.target.value)} placeholder="1. ..." />
              </Field>
            </div>
          </div>
        </Card>
      )}

      {tab === 'sesi' && (
        <Card className="p-6">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="font-bold text-slate-900">Sesi / Hari Acara</h2>
              <p className="text-sm text-slate-500">Tambahkan hari/sesi (mis. Day 1, Day 2). Jenis tiket bisa dikaitkan ke satu atau beberapa sesi.</p>
            </div>
            <Button variant="secondary" size="sm" onClick={addSession}>
              <Plus size={15} /> Tambah Sesi
            </Button>
          </div>

          {sessions.length === 0 ? (
            <div className="rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 p-6 text-center text-sm text-slate-500">
              Belum ada sesi. Klik <span className="font-semibold text-slate-700">Tambah Sesi</span> untuk membuat Day 1, Day 2, dst.
            </div>
          ) : (
            <div className="space-y-4">
              {sessions.map((s) => (
                <div key={s._key} className="rounded-xl border border-slate-200 p-3">
                  <div className="grid gap-3 sm:grid-cols-12">
                    <div className="sm:col-span-2">
                      <label className="label text-xs">Label</label>
                      <Input value={s.label} onChange={(e) => updateSession(s._key, 'label', e.target.value)} placeholder="Day 1" />
                    </div>
                    <div className="sm:col-span-4">
                      <label className="label text-xs">Nama Sesi</label>
                      <Input value={s.nama_session} onChange={(e) => updateSession(s._key, 'nama_session', e.target.value)} placeholder="Malam Pembuka" />
                    </div>
                    <div className="sm:col-span-2">
                      <label className="label text-xs">Kapasitas</label>
                      <Input type="number" value={s.kapasitas} onChange={(e) => updateSession(s._key, 'kapasitas', e.target.value)} />
                    </div>
                    <div className="sm:col-span-3">
                      <label className="label text-xs">Lokasi</label>
                      <Input value={s.lokasi || ''} onChange={(e) => updateSession(s._key, 'lokasi', e.target.value)} placeholder="Venue" />
                    </div>
                    <div className="flex items-end sm:col-span-1">
                      <Button variant="ghost" size="icon" className="text-rose-600" onClick={() => removeSession(s._key)}>
                        <Trash2 size={16} />
                      </Button>
                    </div>
                  </div>
                  <div className="mt-3 grid gap-3 sm:grid-cols-2">
                    <div>
                      <label className="label text-xs">Mulai</label>
                      <Input type="datetime-local" value={s.tanggal_mulai?.slice(0, 16) || ''} onChange={(e) => updateSession(s._key, 'tanggal_mulai', e.target.value)} />
                    </div>
                    <div>
                      <label className="label text-xs">Selesai</label>
                      <Input type="datetime-local" value={s.tanggal_selesai?.slice(0, 16) || ''} onChange={(e) => updateSession(s._key, 'tanggal_selesai', e.target.value)} />
                    </div>
                  </div>
                </div>
              ))}
            </div>
          )}

          <div className="mt-4 rounded-xl bg-slate-50 p-4 text-xs text-slate-500">
            Klik <span className="font-semibold text-slate-700">Simpan Draf / Terbitkan</span> untuk menyimpan sesi. Setelah tersimpan, buka tab
            <span className="font-semibold text-slate-700"> Jenis Tiket &amp; Kuota</span> untuk mengaitkan tiket ke sesi (pilih &gt;1 sesi = tiket bundle).
          </div>
        </Card>
      )}

      {tab === 'tiket' && (
        <Card className="p-6">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="font-bold text-slate-900">Jenis Tiket</h2>
              <p className="text-sm text-slate-500">Atur harga, kuota, gambar tiket (opsional), dan batas pembelian.</p>
            </div>
            <Button
              variant="secondary"
              size="sm"
              onClick={() => {
                // Langsung buka modal: menambah baris kosong ke tabel hanya
                // membuat partner harus mengklik Edit lagi.
                const baru = {
                  _key: `new-${Date.now()}`,
                  id: null,
                  nama_tiket: '',
                  harga: 0,
                  kuota: 0,
                  sisa_kuota: 0,
                  max_per_order: 4,
                  jam_masuk_mulai: '',
                  jam_masuk_selesai: '',
                  gambar_url: '',
                  is_addon: false,
                  addon_for_ticket_type_key: '',
                  session_ids: [],
                }
                setTiket((l) => [...l, baru])
                bukaModalTiket(baru)
              }}
            >
              <Plus size={15} /> Tambah
            </Button>
          </div>
          {(() => {
            const { celah, bentrok, jumlahBerjadwal } = cariCelahJam(tiket.filter((t) => !t.is_addon))
            if (!jumlahBerjadwal) return null
            return (
              <div className="mb-4 space-y-2">
                {celah.map((c, i) => (
                  <div key={`celah-${i}`} className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                    <AlertTriangle size={16} className="mt-0.5 shrink-0" />
                    <p>
                      Ada celah jadwal <strong>{c.dari}–{c.ke}</strong> antara <strong>{c.sebelum}</strong> dan{' '}
                      <strong>{c.sesudah}</strong>. Selama celah itu semua QR ditolak di gerbang — rapatkan jamnya kalau tidak disengaja.
                    </p>
                  </div>
                ))}
                {bentrok.map((b, i) => (
                  <div key={`bentrok-${i}`} className="flex items-start gap-2 rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-800">
                    <Info size={16} className="mt-0.5 shrink-0" />
                    <p>
                      Jam masuk <strong>{b.nama}</strong> dan <strong>{b.dengan}</strong> tumpang tindih — kedua kategori boleh masuk bersamaan.
                    </p>
                  </div>
                ))}
              </div>
            )
          })()}
          <div className="space-y-4">
            {tiket.filter((t) => !t.is_addon).length === 0 && (
              <div className="rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 p-6 text-center text-sm text-slate-500">
                Belum ada jenis tiket. Klik <span className="font-semibold text-slate-700">Tambah</span> untuk menambahkan.
              </div>
            )}
            {tiket.filter((t) => !t.is_addon).length > 0 && (
              <div className="overflow-x-auto rounded-xl border border-slate-200">
                <table className="w-full min-w-[660px] text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-400">
                      <th className="px-4 py-2.5 font-semibold">Jenis Tiket</th>
                      <th className="px-4 py-2.5 font-semibold">Harga</th>
                      <th className="px-4 py-2.5 font-semibold">Kuota</th>
                      <th className="px-4 py-2.5 font-semibold">Jam Masuk</th>
                      <th className="px-4 py-2.5 font-semibold">Sesi</th>
                      <th className="sticky right-0 bg-slate-50 px-4 py-2.5 text-right font-semibold">Aksi</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {tiket.filter((t) => !t.is_addon).map((t) => {
                      const sesi = ticketSessionIds(t)
                      const addon = getAddonForTicket(tiket, t._key)
                      const bundle = isBundleTicket(t)
                      const belumSesi = eventSessions.length > 0 && sesi.length === 0
                      return (
                        <tr key={t._key} className={belumSesi ? 'bg-rose-50' : 'bg-white hover:bg-slate-50'}>
                          <td className="px-4 py-2.5">
                            <div className="flex items-center gap-2.5">
                              <span className="grid h-9 w-14 shrink-0 place-items-center overflow-hidden rounded-lg bg-brand-100 text-brand-700">
                                {t.gambar_url ? (
                                  <img
                                    src={t.gambar_url}
                                    alt={t.nama_tiket}
                                    className="h-full w-full object-cover"
                                    onError={(ev) => { ev.currentTarget.style.display = 'none' }}
                                  />
                                ) : <TicketIcon size={14} />}
                              </span>
                              <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-1.5">
                                  <span className="font-semibold text-slate-800">{t.nama_tiket || '(tanpa nama)'}</span>
                                  {bundle && <Badge color="brand">Bundle</Badge>}
                                </div>
                                <p className="text-[11px] text-slate-400">maks {t.max_per_order}/pesanan</p>
                                {addon && addon.status !== 'nonaktif' && (
                                  <p className="mt-0.5 text-[11px] font-medium text-brand-700">
                                    Addon: {addon.nama_tiket} · {formatRupiah(addon.harga)} · maks {addon.max_per_order}/peserta utama
                                  </p>
                                )}
                              </div>
                            </div>
                          </td>
                          <td className="px-4 py-2.5 font-semibold text-slate-800">{formatRupiah(t.harga)}</td>
                          <td className="px-4 py-2.5 text-slate-600">
                            {Number(t.kuota).toLocaleString('id-ID')}
                            {Number(t.sisa_kuota) < Number(t.kuota) && (
                              <p className="text-[11px] text-slate-400">
                                sisa {Number(t.sisa_kuota).toLocaleString('id-ID')}
                              </p>
                            )}
                          </td>
                          <td className="px-4 py-2.5 text-slate-600">
                            {t.jam_masuk_mulai
                              ? `${t.jam_masuk_mulai}${t.jam_masuk_selesai ? `–${t.jam_masuk_selesai}` : ''}`
                              : <span className="text-slate-400">—</span>}
                          </td>
                          <td className="px-4 py-2.5">
                            {sesi.length === 0 ? (
                              <span className="text-xs font-semibold text-rose-600">Belum dipilih</span>
                            ) : (
                              <span className="text-slate-600">
                                {bundle ? `${sesi.length} sesi (bundle)` : eventSessions.find((s) => s.id === sesi[0])?.label || '—'}
                              </span>
                            )}
                          </td>
                          <td className={`sticky right-0 px-4 py-2.5 ${belumSesi ? 'bg-rose-50' : 'bg-white'}`}>
                            <div className="flex items-center justify-end gap-1">
                              <Button size="sm" variant="secondary" onClick={() => bukaModalTiket(t)}>
                                <Pencil size={13} /> Edit
                              </Button>
                              <Button
                                size="sm"
                                variant="ghost"
                                className="text-rose-600"
                                title="Hapus dari daftar"
                                onClick={() => {
                                  const addon = getAddonForTicket(tiket, t._key)
                                  setTiket((list) => list.filter((row) =>
                                    String(row._key) !== String(t._key) && (!addon || String(row._key) !== String(addon._key)),
                                  ))
                                }}
                              >
                                <Trash2 size={15} />
                              </Button>
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
            )}

            <p className="text-xs text-slate-400">
              Klik <span className="font-semibold text-slate-600">Edit</span> untuk mengubah detail tiket.
              Perubahan baru tersimpan ke daftar setelah ditekan Simpan pada jendela edit.
            </p>
          </div>
        </Card>
      )}

      {/* ── Modal edit tiket ── */}
      <Modal
        open={!!draft}
        onClose={batalDraft}
        title={`Edit Tiket — ${draft?.nama_tiket || 'Baru'}`}
        size="lg"
        footer={
          <>
            <Button variant="secondary" onClick={batalDraft}>Batal</Button>
            <Button onClick={simpanDraft}>Simpan</Button>
          </>
        }
      >
        {draft && (
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-6">
              <div className="sm:col-span-3">
                <label className="label text-xs">Nama Tiket</label>
                <Input
                  value={draft.nama_tiket}
                  onChange={(e) => ubahDraft('nama_tiket', e.target.value)}
                  placeholder="Reguler / VIP"
                />
              </div>
              <div className="sm:col-span-3">
                <label className="label text-xs">Harga (Rp)</label>
                <Input type="number" value={draft.harga} onChange={(e) => ubahDraft('harga', Number(e.target.value))} />
              </div>
              <div className="sm:col-span-3">
                <label className="label text-xs">Kuota</label>
                <Input type="number" value={draft.kuota} onChange={(e) => ubahDraft('kuota', Number(e.target.value))} />
              </div>
              <div className="sm:col-span-3">
                <label className="label text-xs">Maks/Order</label>
                <Input type="number" value={draft.max_per_order} onChange={(e) => ubahDraft('max_per_order', Number(e.target.value))} />
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="label text-xs">Jam Masuk Mulai</label>
                <Input type="time" value={draft.jam_masuk_mulai || ''} onChange={(e) => ubahDraft('jam_masuk_mulai', e.target.value)} />
              </div>
              <div>
                <label className="label text-xs">Jam Masuk Selesai</label>
                <Input type="time" value={draft.jam_masuk_selesai || ''} onChange={(e) => ubahDraft('jam_masuk_selesai', e.target.value)} />
              </div>
            </div>
            <p className="text-xs text-slate-400">
              Opsional — di gerbang, jam ini jadi jam masuk (gelombang) khusus kategori ini.
              Kosongkan jika kategori ini boleh masuk kapan saja.
            </p>

            <div>
              <label className="label text-xs">Gambar Tiket (opsional)</label>
              <ImagePicker
                value={draft.gambar_url}
                onChange={(url) => ubahDraft('gambar_url', url)}
                folder="tickets"
                label="Unggah Gambar Tiket"
                previewClassName="h-16 w-28"
              />
            </div>

            <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
              <input
                type="checkbox"
                className="mt-0.5 h-4 w-4 shrink-0 rounded border-slate-300"
                checked={!!draft.addon_enabled}
                onChange={(e) => {
                  const enabled = e.target.checked
                  setDraft((current) => current ? {
                    ...current,
                    addon_enabled: enabled,
                    addon_name: enabled ? (current.addon_name || 'Peserta tambahan') : current.addon_name,
                    addon_quota: enabled ? (Number(current.addon_quota) || Math.max(1, Number(current.kuota) || 1)) : current.addon_quota,
                    addon_max_per_main: enabled ? (Number(current.addon_max_per_main) || 2) : current.addon_max_per_main,
                  } : current)
                }}
              />
              <span>
                <span className="block text-sm font-semibold text-slate-800">Sediakan addon peserta tambahan</span>
                <span className="mt-0.5 block text-xs text-slate-500">
                  Pembeli bisa membeli peserta tambahan saat checkout atau setelah pesanan utama lunas. Setiap peserta mendapat nama dan QR sendiri.
                </span>
              </span>
            </label>

            {draft.addon_enabled && (
              <div className="space-y-3 rounded-xl border border-brand-200 bg-brand-50/40 p-4">
                <div>
                  <label className="label text-xs">Jenis / nama addon</label>
                  <Input value={draft.addon_name || ''} onChange={(e) => ubahDraft('addon_name', e.target.value)} placeholder="Contoh: Peserta tambahan" />
                </div>
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="label text-xs">Harga per peserta (Rp)</label>
                    <Input type="number" min="0" value={draft.addon_price ?? 0} onChange={(e) => ubahDraft('addon_price', Number(e.target.value))} />
                  </div>
                  <div>
                    <label className="label text-xs">Kuota peserta addon</label>
                    <Input type="number" min="1" value={draft.addon_quota ?? 1} onChange={(e) => ubahDraft('addon_quota', Number(e.target.value))} />
                  </div>
                </div>
                <div>
                  <label className="label text-xs">Maks peserta tambahan per tiket utama</label>
                  <Input type="number" min="1" value={draft.addon_max_per_main ?? 2} onChange={(e) => ubahDraft('addon_max_per_main', Number(e.target.value))} />
                  <p className="mt-1 text-xs text-slate-500">Contoh: isi 2 berarti satu tiket utama bisa membeli sampai 2 peserta tambahan.</p>
                </div>
              </div>
            )}

            {eventSessions.length > 0 && (
              <div>
                <label className="label text-xs">Berlaku untuk Sesi</label>
                <div className="flex flex-wrap gap-2">
                  {eventSessions.map((s) => {
                    const checked = ticketSessionIds(draft).includes(s.id)
                    return (
                      <label
                        key={s.id}
                        className={cn(
                          'flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-semibold transition',
                          checked
                            ? 'border-brand-500 bg-brand-50 text-brand-700'
                            : 'border-slate-200 text-slate-600 hover:border-brand-300',
                        )}
                      >
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={() => toggleDraftSession(s.id)}
                          className="h-3.5 w-3.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                        />
                        {s.label}
                      </label>
                    )
                  })}
                </div>
                <p className="mt-1.5 text-xs text-slate-500">
                  {isBundleTicket(draft)
                    ? `Bundle ${ticketSessionIds(draft).length} sesi (berlaku di beberapa hari).`
                    : 'Pilih lebih dari satu sesi untuk menjadikannya tiket bundle.'}
                </p>
                {ticketSessionIds(draft).length === 0 && (
                  <p className="mt-1 text-xs font-semibold text-rose-600">
                    Wajib pilih minimal 1 sesi — tanpa sesi, QR tiket ini tidak bisa dipakai check-in.
                  </p>
                )}
              </div>
            )}

            {eventSessions.length === 0 && (
              <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-700">
                Belum ada sesi/hari untuk event ini. Tambahkan minimal 1 sesi di tab &quot;Sesi&quot; dulu,
                lalu pilih sesi tersebut di sini.
              </p>
            )}
          </div>
        )}
      </Modal>

      {tab === 'form' && (
        <Card className="p-6">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="font-bold text-slate-900">Formulir Data Pembeli</h2>
              <p className="text-sm text-slate-500">Pilih data yang wajib/opsional diisi pembeli.</p>
            </div>
            <Button variant="secondary" size="sm" onClick={() => setFields((l) => [...l, { _key: `new-${Date.now()}`, id: null, event_id: null, label: 'Field Baru', tipe: 'teks', wajib: false, urutan: l.length + 1, ticket_keys: null }])}>
              <Plus size={15} /> Tambah Field
            </Button>
          </div>
          <div className="space-y-2">
            {fields.map((f) => (
              <div key={f._key} className="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 p-3">
                <GripVertical size={16} className="text-slate-300" />
                <Input value={f.label} onChange={(e) => setFields((l) => l.map((x) => (x._key === f._key ? { ...x, label: e.target.value } : x)))} className="max-w-xs" />
                <Select value={f.tipe} onChange={(e) => setFields((l) => l.map((x) => (x._key === f._key ? { ...x, tipe: e.target.value } : x)))} className="max-w-[150px]">
                  <option value="teks">Teks</option>
                  <option value="email">Email</option>
                  <option value="nomor">Nomor</option>
                  <option value="sosial">Sosial</option>
                </Select>
                <TicketScopePicker field={f} tickets={tiket} onChange={(keys) =>
                  setFields((list) => list.map((item) => item._key === f._key ? { ...item, ticket_keys: keys } : item))} />
                <label className="flex items-center gap-2 text-sm text-slate-600">
                  <input type="checkbox" checked={f.wajib} onChange={(e) => setFields((l) => l.map((x) => (x._key === f._key ? { ...x, wajib: e.target.checked } : x)))} className="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500" />
                  Wajib
                </label>
                <Button variant="ghost" size="icon" className="ml-auto text-rose-600" onClick={() => setFields((l) => l.filter((x) => x._key !== f._key))}>
                  <Trash2 size={16} />
                </Button>
              </div>
            ))}
          </div>
        </Card>
      )}

      {tab === 'gate' && (
        <Card className="p-6">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="font-bold text-slate-900">Pintu Masuk (Gate)</h2>
              <p className="text-sm text-slate-500">Siapkan gate untuk proses check-in di lokasi.</p>
            </div>
            <Button variant="secondary" size="sm" onClick={() => setGates((l) => [...l, { id: Date.now(), nama_gate: 'Gate Baru', status: 'aktif' }])}>
              <Plus size={15} /> Tambah Gate
            </Button>
          </div>
          <div className="space-y-2">
            {gates.map((g) => (
              <div key={g.id} className="flex items-center gap-3 rounded-xl border border-slate-200 p-3">
                <Input value={g.nama_gate} onChange={(e) => setGates((l) => l.map((x) => (x.id === g.id ? { ...x, nama_gate: e.target.value } : x)))} />
                <button
                  onClick={() => setGates((l) => l.map((x) => (x.id === g.id ? { ...x, status: x.status === 'aktif' ? 'nonaktif' : 'aktif' } : x)))}
                >
                  <Badge color={g.status === 'aktif' ? 'green' : 'slate'}>{g.status}</Badge>
                </button>
                <Button variant="ghost" size="icon" className="text-rose-600" onClick={() => setGates((l) => l.filter((x) => x.id !== g.id))}>
                  <Trash2 size={16} />
                </Button>
              </div>
            ))}
          </div>
        </Card>
      )}

      {tab === 'seat' && (
        <Card className="p-6">
          <div className="mb-4 flex items-center gap-2">
            <Info size={17} className="text-brand-600" />
            <h2 className="font-bold text-slate-900">Denah Lokasi & Tempat Duduk</h2>
          </div>
          <div className="grid gap-6 lg:grid-cols-2">
            <div className="space-y-4">
              <Field label="Nama Denah">
                <Input value={denah.nama} onChange={(e) => setDenah({ ...denah, nama: e.target.value })} className="max-w-sm" />
              </Field>
              <Field label="Gambar Denah (opsional)" hint="Format PNG/JPG maks 2MB. Tampil di halaman publik event.">
                <div className="space-y-2">
                  <Input
                    value={denah.gambar_url}
                    onChange={(e) => setDenah({ ...denah, gambar_url: e.target.value })}
                    placeholder="Tempel URL gambar atau unggah file"
                  />
                  <div className="flex items-center gap-3">
                    <ImagePicker
                      value={denah.gambar_url}
                      onChange={(url) => setDenah((d) => ({ ...d, gambar_url: url }))}
                      folder="seat-plans"
                      label="Unggah Gambar"
                    />
                    {denah.gambar_url && (
                      <Button variant="ghost" size="sm" className="text-rose-600" onClick={() => setDenah((d) => ({ ...d, gambar_url: '' }))}>
                        Hapus Gambar
                      </Button>
                    )}
                  </div>
                </div>
              </Field>
              <div className="overflow-hidden rounded-2xl border border-slate-200">
                {denah.gambar_url ? (
                  <img key={denah.gambar_url} src={denah.gambar_url} alt="Pratinjau denah" className="h-40 w-full object-cover" onError={(ev) => { ev.currentTarget.style.display = 'none' }} />
                ) : (
                  <div className="grid h-40 place-items-center text-sm text-slate-400">Belum ada gambar denah</div>
                )}
              </div>
            </div>

            <div>
              <p className="mb-3 text-sm text-slate-500">Pratinjau denah kursi. Kursi dapat diatur kode, baris, dan kategorinya.</p>
              <div className="overflow-x-auto rounded-xl bg-slate-50 p-4">
                {['A', 'B', 'C'].map((row, ri) => (
                  <div key={row} className="mb-2 flex items-center gap-3">
                    <span className="w-6 text-sm font-bold text-slate-400">{row}</span>
                    <div className="flex gap-1.5">
                      {Array.from({ length: ri === 0 ? 8 : 12 }, (_, i) => (
                        <span key={i} className={cn('grid h-7 w-7 place-items-center rounded-md text-[10px] font-semibold', i % 4 === 0 ? 'bg-slate-300 text-slate-500' : 'bg-emerald-100 text-emerald-700 ring-1 ring-emerald-300')}>
                          {i + 1}
                        </span>
                      ))}
                    </div>
                  </div>
                ))}
              </div>
            </div>
          </div>
        </Card>
      )}

      {tab === 'staff' && (
        <Card className="p-6">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="font-bold text-slate-900">Staff & Petugas</h2>
              <p className="text-sm text-slate-500">Tambahkan petugas dan kaitkan ke gate.</p>
            </div>
            <Button variant="secondary" size="sm" onClick={() => setStaffs((l) => [...l, { id: Date.now(), nama: '', email: '', peran: 'Scanner', gate_id: 1 }])}>
              <Plus size={15} /> Tambah Staff
            </Button>
          </div>
          <div className="space-y-2">
            {staffs.map((s) => (
              <div key={s.id} className="grid gap-3 rounded-xl border border-slate-200 p-3 sm:grid-cols-12">
                <Input className="sm:col-span-3" value={s.nama} placeholder="Nama" onChange={(e) => setStaffs((l) => l.map((x) => (x.id === s.id ? { ...x, nama: e.target.value } : x)))} />
                <Input className="sm:col-span-4" value={s.email} placeholder="Email" onChange={(e) => setStaffs((l) => l.map((x) => (x.id === s.id ? { ...x, email: e.target.value } : x)))} />
                <Input className="sm:col-span-2" value={s.peran} onChange={(e) => setStaffs((l) => l.map((x) => (x.id === s.id ? { ...x, peran: e.target.value } : x)))} />
                <Select className="sm:col-span-2" value={s.gate_id} onChange={(e) => setStaffs((l) => l.map((x) => (x.id === s.id ? { ...x, gate_id: Number(e.target.value) } : x)))}>
                  {gates.map((g) => <option key={g.id} value={g.id}>{g.nama_gate}</option>)}
                </Select>
                <div className="flex items-center justify-end sm:col-span-1">
                  <Button variant="ghost" size="icon" className="text-rose-600" onClick={() => setStaffs((l) => l.filter((x) => x.id !== s.id))}>
                    <Trash2 size={16} />
                  </Button>
                </div>
              </div>
            ))}
          </div>
        </Card>
      )}
    </div>
  )
}
