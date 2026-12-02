import { useState } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { ArrowRight, ScanLine } from 'lucide-react'
import { Button, Field, Input } from '../../components/ui'
import { useAuth } from '../../context/AuthContext'

export default function StaffLogin() {
  const { user, login } = useAuth()
  const navigate = useNavigate()
  const [form, setForm] = useState({ email: '', password: '' })
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)

  if (user?.peran === 'staff') return <Navigate to="/staff" replace />

  const submit = async (event) => {
    event.preventDefault()
    setError('')
    setLoading(true)
    try {
      const signedIn = await login('staff', form)
      if (signedIn.peran !== 'staff') throw new Error('Akun ini bukan akun petugas.')
      navigate('/staff', { replace: true })
    } catch (err) {
      setError(err?.message || 'Tidak dapat masuk. Periksa email dan kata sandi.')
    } finally {
      setLoading(false)
    }
  }

  return (
    <main className="grid min-h-screen place-items-center bg-slate-950 px-4 py-10">
      <section className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-7 shadow-xl sm:p-9">
        <div className="mb-6 grid h-12 w-12 place-items-center rounded-xl bg-indigo-50 text-indigo-700"><ScanLine size={24} /></div>
        <p className="text-sm font-semibold uppercase tracking-wider text-indigo-700">Portal Petugas</p>
        <h1 className="mt-2 text-2xl font-bold text-slate-900">Masuk untuk check-in</h1>
        <p className="mt-2 text-sm text-slate-600">Gunakan akun petugas yang diberikan penyelenggara.</p>
        <form onSubmit={submit} className="mt-7 space-y-4">
          <Field label="Email">
            <Input autoComplete="username" type="email" required value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} placeholder="petugas@email.com" />
          </Field>
          <Field label="Kata sandi">
            <Input autoComplete="current-password" type="password" required value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} placeholder="Kata sandi" />
          </Field>
          {error && <p role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{error}</p>}
          <Button className="w-full" size="lg" type="submit" disabled={loading}>{loading ? 'Memeriksa…' : 'Masuk'} <ArrowRight size={18} /></Button>
        </form>
        <p className="mt-6 text-xs leading-relaxed text-slate-500">Akun petugas hanya dapat membuka fitur kehadiran yang ditugaskan. Jika akses bermasalah, hubungi penyelenggara.</p>
      </section>
    </main>
  )
}
