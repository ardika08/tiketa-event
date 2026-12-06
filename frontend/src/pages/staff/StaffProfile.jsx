import { Card } from '../../components/ui'
import { staffApi } from '../../lib/api'
import { useApi } from '../../lib/useApi'

export default function StaffProfile() {
  const { data, loading, error, reload } = useApi(() => staffApi.profile(), [])
  const profil = data?.data

  return (
    <div className="mx-auto max-w-2xl space-y-5">
      <div><p className="text-sm font-semibold text-indigo-700">Akun</p><h1 className="mt-1 text-2xl font-bold">Profil petugas</h1><p className="mt-1 text-sm text-slate-600">Informasi akun dan penugasan dari penyelenggara.</p></div>
      {loading && <p role="status" className="text-sm text-slate-600">Memuat profil…</p>}
      {error && <p role="alert" className="text-sm text-red-700">Profil gagal dimuat. <button type="button" className="underline" onClick={reload}>Coba lagi</button></p>}
      {profil && (
        <Card className="p-5">
          <dl className="divide-y divide-slate-100">
            {[
              ['Nama', profil.nama], ['Email login', profil.email_login],
              ['Peran', profil.peran], ['Gate', profil.gate?.nama_gate],
            ].map(([label, value]) => (
              <div key={label} className="py-3 first:pt-0">
                <dt className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</dt>
                <dd className="mt-1 break-words font-semibold">{value || '—'}</dd>
              </div>
            ))}
            <div className="pt-3">
              <dt className="text-xs font-semibold uppercase tracking-wide text-slate-500">Sesi Penugasan</dt>
              <dd className="mt-1">
                {profil.sessions?.length ? (
                  <ul className="space-y-2">{profil.sessions.map((sesi) => (
                    <li key={sesi.id} className="break-words"><p className="font-semibold">{sesi.label || sesi.nama_session}</p><p className="text-sm text-slate-600">{sesi.event?.nama_event}</p></li>
                  ))}</ul>
                ) : <p className="text-sm text-slate-600">Belum ada sesi penugasan. Hubungi penyelenggara untuk penugasan sesi.</p>}
              </dd>
            </div>
          </dl>
        </Card>
      )}
    </div>
  )
}
