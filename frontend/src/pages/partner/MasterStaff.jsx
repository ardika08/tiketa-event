import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Plus, UserCog, Mail, DoorOpen, Trash2, Users, AlertCircle } from 'lucide-react'
import {
  Button, Card, PageHeader, StatusBadge, Modal, Field, Input, Select, EmptyState,
} from '../../components/ui'
import { partnerApi } from '../../lib/api'
import { useApi } from '../../lib/useApi'

// Peran yang umum di pintu masuk. Bebas diganti nanti kalau vendor punya
// istilah sendiri — ini hanya isi awal dropdown.
const PERAN = ['Scanner', 'Koordinator', 'Usher', 'Ticketing']

const EMPTY_FORM = {
  nama: '',
  email: '',
  peran: 'Scanner',
  gate_id: '',
  status: 'aktif',
  session_ids: [],
  buat_akun: true,
  password: '',
}

export default function MasterStaff() {
  const { data, loading, reload } = useApi(() => partnerApi.staffs(), [])
  const { data: gatesData } = useApi(() => partnerApi.gates(), [])

  const { data: sessionData, loading: loadingSessions, error: sessionError, reload: reloadSessions } = useApi(() => partnerApi.staffSessionOptions(), [])

  const staffs = data?.data || []
  const gates = gatesData?.data || []

  const [modalOpen, setModalOpen] = useState(false)
  const [modalMode, setModalMode] = useState('create') // 'create' | 'edit'
  const [editingId, setEditingId] = useState(null)
  const [form, setForm] = useState(EMPTY_FORM)
  const [saving, setSaving] = useState(false)
  const [formError, setFormError] = useState('')

  const [deleteTarget, setDeleteTarget] = useState(null)
  const [deleting, setDeleting] = useState(false)

  const setField = (key, value) => setForm((prev) => ({ ...prev, [key]: value }))
  const closeModal = () => {
    setModalOpen(false)
    setForm((prev) => ({ ...prev, password: '' }))
    setFormError('')
  }

  const openCreate = () => {
    setModalMode('create')
    setEditingId(null)
    // Kalau gate-nya cuma satu (kasus umum: 1 gerbang), langsung dipilihkan.
    setForm({ ...EMPTY_FORM, gate_id: gates.length === 1 ? String(gates[0].id) : '' })
    setFormError('')
    setModalOpen(true)
  }

  const openEdit = (s) => {
    setModalMode('edit')
    setEditingId(s.id)
    setForm({
      nama: s.nama || '',
      email: s.email || '',
      peran: s.peran || 'Scanner',
      gate_id: s.gate_id ? String(s.gate_id) : '',
      status: s.status || 'aktif',
      session_ids: (s.sessions || []).map((sesi) => sesi.id),
    })
    setFormError('')
    setModalOpen(true)
  }

  const eventGate = gates.find((gate) => String(gate.id) === form.gate_id)?.event_id
  const eventOptions = (sessionData?.data || []).filter((event) => event.sessions.length
    && (!eventGate || event.id === eventGate || event.sessions.some((sesi) => form.session_ids.includes(sesi.id))))

  const toggleSession = (id, checked) => setForm((prev) => ({
    ...prev,
    session_ids: checked ? [...prev.session_ids, id] : prev.session_ids.filter((value) => value !== id),
  }))

  const handleSubmit = async (e) => {
    e?.preventDefault()
    setFormError('')

    if (!form.nama.trim()) {
      setFormError('Nama staff wajib diisi.')
      return
    }

    if (modalMode === 'create' && form.buat_akun && !form.gate_id) {
      setFormError('Pilih gate untuk membatasi akses petugas sebelum membuat akun login.')
      return
    }
    if (modalMode === 'create' && form.buat_akun && !form.email.trim()) {
      setFormError('Email wajib diisi untuk membuat akun login.')
      return
    }
    if (modalMode === 'create' && form.buat_akun && form.password.length < 8) {
      setFormError('Kata sandi sementara minimal 8 karakter.')
      return
    }

    const payload = {
      nama: form.nama.trim(),
      email: form.email.trim() || null,
      peran: form.peran || null,
      gate_id: form.gate_id ? Number(form.gate_id) : null,
      ...(sessionData ? { session_ids: form.session_ids } : {}),
      ...(modalMode === 'create' ? { buat_akun: form.buat_akun, password: form.buat_akun ? form.password : null } : {}),
    }

    setSaving(true)
    try {
      if (modalMode === 'create') {
        await partnerApi.createStaff(payload)
      } else {
        await partnerApi.updateStaff(editingId, { ...payload, status: form.status })
      }
      setModalOpen(false)
      setForm(EMPTY_FORM)
      reload()
    } catch (err) {
      // ApiError membawa .errors dan .message langsung (lihat lib/api.js),
      // bukan err.response.data seperti axios biasa.
      const pesanField = err.errors ? Object.values(err.errors)[0]?.[0] : null
      setFormError(pesanField || err.message || 'Gagal menyimpan staff.')
    } finally {
      setSaving(false)
    }
  }

  const handleDelete = async () => {
    if (!deleteTarget) return
    setDeleting(true)
    try {
      await partnerApi.deleteStaff(deleteTarget.id)
      setDeleteTarget(null)
      reload()
    } catch (err) {
      alert(err.message || 'Gagal menghapus staff.')
    } finally {
      setDeleting(false)
    }
  }

  const jumlahAktif = staffs.filter((s) => s.status === 'aktif').length

  return (
    <div>
      <PageHeader
        title="Staff"
        description="Petugas yang bertugas di pintu masuk acara."
        action={<Button onClick={openCreate}><Plus size={16} /> Tambah staff</Button>}
      />

      {!loading && staffs.length > 0 && (
        <p className="mb-4 text-xs text-slate-500">
          {staffs.length} staff · {jumlahAktif} aktif · {staffs.length - jumlahAktif} nonaktif
        </p>
      )}

      {loading ? (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {[1, 2, 3].map((i) => <div key={i} className="h-48 animate-pulse rounded-2xl bg-slate-100" />)}
        </div>
      ) : staffs.length === 0 ? (
        <Card>
          <EmptyState
            icon={Users}
            title="Belum ada staff"
            description="Tambahkan petugas yang bertugas di pintu masuk, lalu tugaskan ke gate."
            action={<Button onClick={openCreate}><Plus size={16} /> Tambah staff</Button>}
          />
        </Card>
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {staffs.map((s) => (
            <Card key={s.id} className="p-5">
              <div className="flex items-start justify-between gap-2">
                <div className="flex min-w-0 items-center gap-3">
                  <span className="grid h-12 w-12 shrink-0 place-items-center rounded-full bg-brand-600 text-lg font-bold text-white">
                    {(s.nama || '?').charAt(0).toUpperCase()}
                  </span>
                  <div className="min-w-0">
                    <p className="truncate font-bold text-slate-900">{s.nama}</p>
                    <p className="truncate text-xs text-slate-500">{s.peran || 'Scanner'}</p>
                  </div>
                </div>
                <StatusBadge status={s.status} />
              </div>

              <div className="mt-4 space-y-2 text-sm text-slate-600">
                <p className="flex items-center gap-2 truncate">
                  <Mail size={14} className="shrink-0 text-slate-400" />
                  {s.email || <span className="text-slate-400">Email belum diisi</span>}
                </p>
                <p className="flex items-center gap-2 truncate">
                  <DoorOpen size={14} className="shrink-0 text-slate-400" />
                  {s.gate?.nama_gate || <span className="text-slate-400">Belum ditugaskan</span>}
                </p>
              </div>

              <div className="mt-4 flex items-center gap-2">
                <Button variant="secondary" size="sm" className="flex-1" onClick={() => openEdit(s)}>
                  <UserCog size={14} /> Kelola
                </Button>
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => setDeleteTarget(s)}
                  aria-label={`Hapus ${s.nama}`}
                >
                  <Trash2 size={14} className="text-rose-500" />
                </Button>
              </div>
            </Card>
          ))}
        </div>
      )}

      <Modal
        open={modalOpen}
        onClose={closeModal}
        title={modalMode === 'create' ? 'Tambah staff' : 'Kelola staff'}
        footer={
          <>
            <Button variant="secondary" onClick={closeModal} disabled={saving}>Batal</Button>
            <Button onClick={handleSubmit} disabled={saving}>
              {saving ? 'Menyimpan…' : 'Simpan'}
            </Button>
          </>
        }
      >
        <form onSubmit={handleSubmit} className="space-y-4">
          {formError && (
            <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
              <AlertCircle size={16} className="mt-0.5 shrink-0" />
              <span>{formError}</span>
            </div>
          )}

          <Field label="Nama" required>
            <Input
              value={form.nama}
              onChange={(e) => setField('nama', e.target.value)}
              placeholder="Nama petugas"
              autoFocus
            />
          </Field>

          <Field label="Email" hint={modalMode === 'create' && form.buat_akun ? 'Email ini menjadi nama pengguna untuk portal petugas.' : 'Email untuk kontak dan catatan tugas.'}>
            <Input type="email" value={form.email} onChange={(e) => setField('email', e.target.value)} placeholder="nama@contoh.com" autoComplete="off" />
          </Field>

          {modalMode === 'create' && (
            <div className="space-y-3 rounded-xl border border-slate-200 p-4">
              <label className="flex items-start gap-3 text-sm">
                <input type="checkbox" checked={form.buat_akun} onChange={(e) => setField('buat_akun', e.target.checked)} className="mt-1" />
                <span><strong>Buat akun login portal staff</strong><span className="mt-1 block text-xs text-slate-500">Petugas mendapat akun sendiri; catatan check-in dapat ditelusuri ke petugas yang login.</span></span>
              </label>
              {form.buat_akun && <Field label="Kata sandi sementara" required hint="Minimal 8 karakter. Sampaikan langsung kepada petugas, bukan melalui grup. Tidak dapat dilihat lagi setelah disimpan.">
                <Input type="password" value={form.password} onChange={(e) => setField('password', e.target.value)} autoComplete="new-password" minLength={8} />
              </Field>}
            </div>
          )}

          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Peran">
              <Select value={form.peran} onChange={(e) => setField('peran', e.target.value)}>
                {PERAN.map((p) => <option key={p} value={p}>{p}</option>)}
              </Select>
            </Field>

            <Field label="Gate">
              <Select value={form.gate_id} onChange={(e) => setField('gate_id', e.target.value)}>
                <option value="">Belum ditugaskan</option>
                {gates.map((g) => <option key={g.id} value={g.id}>{g.nama_gate}</option>)}
              </Select>
            </Field>
          </div>

          <fieldset className="min-w-0 rounded-xl border border-slate-200 p-3">
            <legend className="px-1 text-sm font-semibold">Sesi Penugasan</legend>
            <p className="mb-2 text-xs text-slate-600">Pilih satu atau beberapa sesi. Saat pembatasan sesi aktif, petugas hanya bisa check-in untuk sesi yang ditugaskan.</p>
            {loadingSessions && <p className="text-sm text-slate-600">Memuat sesi…</p>}
            {sessionError && <div className="text-sm text-red-700" role="alert">Sesi gagal dimuat. <button type="button" onClick={reloadSessions} className="underline">Coba lagi</button></div>}
            {sessionData && !eventOptions.length && <p className="text-sm text-slate-600">Belum ada sesi untuk gate ini.</p>}
            <div className="max-h-48 space-y-3 overflow-y-auto">
              {eventOptions.map((event) => (
                <div key={event.id}>
                  <p className="break-words text-xs font-semibold text-slate-600">{event.nama_event}</p>
                  {event.sessions.map((sesi) => {
                    const checked = form.session_ids.includes(sesi.id)
                    const bedaGate = Boolean(eventGate && event.id !== eventGate)
                    if (bedaGate && !checked) return null
                    return <label key={sesi.id} className="flex min-h-9 cursor-pointer items-center gap-2 text-sm">
                      <input type="checkbox" checked={checked} onChange={(e) => toggleSession(sesi.id, e.target.checked)} className="shrink-0 accent-brand-600" />
                      <span className="min-w-0 break-words">{sesi.label || sesi.nama_session}{sesi.label && sesi.nama_session && sesi.label !== sesi.nama_session ? ` — ${sesi.nama_session}` : ''}{bedaGate ? ' (hapus pilihan: beda event gate)' : ''}</span>
                    </label>
                  })}
                </div>
              ))}
            </div>
          </fieldset>

          {modalMode === 'edit' && (
            <Field label="Status">
              <Select value={form.status} onChange={(e) => setField('status', e.target.value)}>
                <option value="aktif">Aktif</option>
                <option value="nonaktif">Nonaktif</option>
              </Select>
            </Field>
          )}

          {gates.length === 0 && (
            <p className="text-xs text-amber-700">
              Belum ada gate.{' '}
              <Link to="/partner/master/gate" className="underline">Tambahkan gate</Link>{' '}
              dulu supaya staff bisa ditugaskan.
            </p>
          )}
        </form>
      </Modal>

      <Modal
        open={!!deleteTarget}
        onClose={() => setDeleteTarget(null)}
        title="Hapus staff?"
        size="sm"
        footer={
          <>
            <Button variant="secondary" onClick={() => setDeleteTarget(null)} disabled={deleting}>Batal</Button>
            <Button onClick={handleDelete} disabled={deleting}>
              {deleting ? 'Menghapus…' : 'Hapus'}
            </Button>
          </>
        }
      >
        <p className="text-sm text-slate-600">
          <strong>{deleteTarget?.nama}</strong> akan dihapus dari daftar staff.
          Riwayat check-in yang sudah tercatat tidak berubah.
        </p>
      </Modal>
    </div>
  )
}
