import { describe, expect, it, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'

// Bug nyata yang test ini kunci: `scheduleRowsFromReload` dipakai di dalam
// `save()` tetapi import-nya lupa ditambahkan. `npm run build` lolos (bundler
// tidak mengeksekusi komponen), dan `node --test` lolos (helper diuji
// terpisah), jadi baru pecah di browser: "scheduleRowsFromReload is not
// defined" tepat saat tombol Simpan ditekan, dan jadwal TIDAK pernah tersimpan.
//
// Karena itu test ini merender komponen sungguhan dan menekan tombol Simpan —
// satu-satunya cara menangkap ReferenceError di jalur event handler.
const updateCheckinSchedule = vi.fn()

vi.mock('../src/lib/api', () => ({
  partnerApi: {
    updateCheckinSchedule: (...args) => updateCheckinSchedule(...args),
  },
}))

const { default: CheckinSchedule } = await import('../src/components/CheckinSchedule.jsx')

const sessions = [
  { id: 4, label: 'Day 1 Expo B', nama_session: 'Mommils Family Fest Expo B', tanggal_mulai: '2026-12-05T08:00:00+07:00', tanggal_selesai: '2026-12-05T20:00:00+07:00' },
]

const schedules = [
  { session_id: 4, ticket_type_id: 7, nama_tiket: 'Babycrawling Competition', checkin_mulai: null, checkin_selesai: null },
]

const rowAfterSave = {
  session_id: 4,
  ticket_type_id: 7,
  nama_tiket: 'Babycrawling Competition',
  checkin_mulai: '2026-12-05T09:00',
  checkin_selesai: '2026-12-05T10:30',
}

function renderEditor(reload) {
  render(
    <CheckinSchedule
      eventId={1}
      sessions={sessions}
      schedules={schedules}
      reload={reload}
      activeSessionId={4}
    />,
  )
}

describe('CheckinSchedule', () => {
  beforeEach(() => {
    updateCheckinSchedule.mockReset()
    updateCheckinSchedule.mockResolvedValue({ message: 'Jadwal check-in tersimpan.' })
  })

  it('menyimpan jadwal manual lalu mengonfirmasi dari hasil reload', async () => {
    // reload() adalah useApi: mengembalikan pembungkus { eventId, response }.
    const reload = vi.fn().mockResolvedValue({
      eventId: 1,
      response: { jadwal_checkin: [rowAfterSave], kategori: [], data: [] },
    })
    renderEditor(reload)

    fireEvent.change(screen.getByLabelText('Aturan check-in'), { target: { value: 'manual' } })
    fireEvent.change(screen.getByLabelText('Buka Check-in (WIB)'), { target: { value: '2026-12-05T09:00' } })
    fireEvent.change(screen.getByLabelText('Tutup Check-in (WIB)'), { target: { value: '2026-12-05T10:30' } })
    fireEvent.click(screen.getByRole('button', { name: 'Simpan jadwal' }))

    await waitFor(() => {
      expect(screen.getByRole('status')).toHaveProperty('textContent',
        expect.stringContaining('Jadwal tersimpan'))
    })

    expect(updateCheckinSchedule).toHaveBeenCalledWith(1, {
      session_id: 4,
      ticket_type_id: 7,
      checkin_mulai: '2026-12-05T09:00',
      checkin_selesai: '2026-12-05T10:30',
    })
    expect(reload).toHaveBeenCalled()
  })

  it('tidak mengklaim sukses kalau hasil reload tidak cocok', async () => {
    const reload = vi.fn().mockResolvedValue({
      eventId: 1,
      response: { jadwal_checkin: [{ ...rowAfterSave, checkin_selesai: '2026-12-05T11:00' }], kategori: [], data: [] },
    })
    renderEditor(reload)

    fireEvent.change(screen.getByLabelText('Aturan check-in'), { target: { value: 'manual' } })
    fireEvent.change(screen.getByLabelText('Buka Check-in (WIB)'), { target: { value: '2026-12-05T09:00' } })
    fireEvent.change(screen.getByLabelText('Tutup Check-in (WIB)'), { target: { value: '2026-12-05T10:30' } })
    fireEvent.click(screen.getByRole('button', { name: 'Simpan jadwal' }))

    await waitFor(() => {
      expect(screen.getByRole('alert').textContent).toContain('belum terkonfirmasi')
    })
  })
})
