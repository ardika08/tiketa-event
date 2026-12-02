import { NavLink, Outlet, useNavigate } from 'react-router-dom'
import { ClipboardList, LayoutDashboard, LogOut, ScanLine, TicketCheck, UserRound } from 'lucide-react'
import { useAuth } from '../context/AuthContext'

const links = [
  { to: '/staff', label: 'Ringkasan', icon: LayoutDashboard, end: true },
  { to: '/staff/scan', label: 'Scan tiket', icon: ScanLine },
  { to: '/staff/riwayat', label: 'Riwayat check-in', icon: ClipboardList },
  { to: '/staff/profil', label: 'Profil', icon: UserRound },
]

export default function StaffLayout() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const exit = async () => { await logout(); navigate('/staff/masuk', { replace: true }) }

  return (
    <div className="min-h-screen bg-slate-50 text-slate-900">
      <header className="border-b border-slate-200 bg-white">
        <div className="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-3 sm:px-6">
          <div className="flex items-center gap-3">
            <span className="grid h-10 w-10 place-items-center rounded-xl bg-indigo-700 text-white"><TicketCheck size={21} /></span>
            <div><p className="font-bold">Nontix <span className="font-medium text-slate-500">· Petugas</span></p><p className="text-xs text-slate-500">Portal kehadiran</p></div>
          </div>
          <div className="flex items-center gap-3">
            <div className="hidden text-right sm:block"><p className="text-sm font-semibold">{user?.nama || 'Petugas'}</p><p className="text-xs text-slate-500">Akun petugas</p></div>
            <button type="button" onClick={exit} className="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100" aria-label="Keluar"><LogOut size={16} /><span className="hidden sm:inline">Keluar</span></button>
          </div>
        </div>
      </header>
      <nav aria-label="Menu petugas" className="border-b border-slate-200 bg-white">
        <div className="mx-auto flex max-w-7xl gap-2 overflow-x-auto px-4 sm:px-6">
          {links.map(({ to, label, icon: Icon, end }) => <NavLink key={to} to={to} end={end} className={({ isActive }) => `inline-flex shrink-0 items-center gap-2 border-b-2 px-3 py-3 text-sm font-semibold ${isActive ? 'border-indigo-700 text-indigo-800' : 'border-transparent text-slate-600 hover:text-slate-900'}`}><Icon size={17} />{label}</NavLink>)}
        </div>
      </nav>
      <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8"><Outlet /></main>
    </div>
  )
}
