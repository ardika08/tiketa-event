import { useAuth } from '../../context/AuthContext'
import { Card } from '../../components/ui'

export default function StaffProfile() {
  const { user } = useAuth()
  return (
    <div className="mx-auto max-w-2xl space-y-5">
      <div><p className="text-sm font-semibold text-indigo-700">Akun</p><h1 className="mt-1 text-2xl font-bold">Profil petugas</h1><p className="mt-1 text-sm text-slate-600">Informasi akun yang digunakan untuk mencatat check-in.</p></div>
      <Card className="divide-y divide-slate-100 p-5">
        <div className="pb-4"><p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Nama</p><p className="mt-1 font-semibold">{user?.nama || user?.name || '—'}</p></div>
        <div className="py-4"><p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Email login</p><p className="mt-1 font-semibold">{user?.email || '—'}</p></div>
        <div className="pt-4"><p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Peran</p><p className="mt-1 font-semibold">Petugas check-in</p></div>
      </Card>
    </div>
  )
}
