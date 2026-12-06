import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, expect, test, vi } from 'vitest'
import Attendance from '../src/pages/partner/Attendance'
import { partnerApi } from '../src/lib/api'
import { downloadXlsx } from '../src/lib/csv'

vi.mock('../src/lib/api', () => ({ partnerApi: { events: vi.fn(), attendance: vi.fn() } }))
vi.mock('../src/lib/csv', () => ({ downloadXlsx: vi.fn(), namaFileXlsx: (name) => `${name}.xlsx` }))
afterEach(cleanup)

test('Excel mengikuti sesi dan jenis tiket, termasuk tiket yang belum hadir', async () => {
  partnerApi.events.mockResolvedValue({ data: [{ id: 1, nama_event: 'Family Fest' }] })
  partnerApi.attendance.mockResolvedValue({
    sessions: [{ id: 1, label: 'Day 1' }, { id: 2, label: 'Day 2' }],
    kategori: [
      { id: 10, nama_tiket: 'Visitor', session_ids: [2], per_sesi: { 1: { total_pass: 2, total_hadir: 1 }, 2: { total_pass: 3, total_hadir: 1 } } },
      { id: 20, nama_tiket: 'Workshop', session_ids: [2] },
      { id: 30, nama_tiket: 'Khusus Day 1', session_ids: [1] },
    ],
    checkins: [
      { id: 1, event_session_id: 1, ticket_type_id: 10, nama_tiket: 'Visitor', nama_pemegang: 'Bukan Sesi', kode_qr: 'QR1' },
      { id: 2, event_session_id: 2, ticket_type_id: 10, nama_tiket: 'Visitor', nama_pemegang: 'Peserta Tepat', kode_qr: 'QR2' },
      { id: 3, event_session_id: 2, ticket_type_id: null, nama_pemegang: 'Tidak Teridentifikasi', kode_qr: 'QR3' },
    ],
  })
  render(<Attendance />)
  fireEvent.click(await screen.findByRole('button', { name: 'Day 2' }))
  const select = screen.getByRole('combobox', { name: 'Jenis tiket untuk Excel' })
  expect(within(select).queryByRole('option', { name: 'Khusus Day 1' })).toBeNull()
  fireEvent.change(select, { target: { value: '10' } })
  const unduh = screen.getByRole('button', { name: 'Unduh Laporan (Excel)' })
  fireEvent.click(unduh)
  await waitFor(() => expect(downloadXlsx).toHaveBeenCalledTimes(1))
  const [name, rows] = downloadXlsx.mock.calls[0]
  expect(name).toBe('kehadiran-family-fest-day-2-visitor.xlsx')
  expect(rows).toContainEqual(['Filter jenis tiket: Visitor'])
  expect(rows).toContainEqual(['TOTAL', 3, 1, 2, 33])
  expect(rows.filter(row => row.length === 9).slice(1).map(row => row.slice(0, 3))).toEqual([['Peserta Tepat', 'QR2', 'Visitor']])

  fireEvent.change(select, { target: { value: '20' } })
  fireEvent.click(unduh)
  await waitFor(() => expect(downloadXlsx).toHaveBeenCalledTimes(2))
  expect(downloadXlsx.mock.calls[1][1]).toContainEqual(['TOTAL', 0, 0, 0, 0])
  fireEvent.click(screen.getByRole('button', { name: 'Day 1' }))
  expect(select.value).toBe('all')
})
