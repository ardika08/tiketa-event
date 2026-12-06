import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, expect, test, vi } from 'vitest'
import Attendance from '../src/pages/partner/Attendance'
import { partnerApi } from '../src/lib/api'
import { downloadXlsx } from '../src/lib/csv'

vi.mock('../src/lib/api', () => ({ partnerApi: { events: vi.fn(), attendance: vi.fn() } }))
vi.mock('../src/lib/csv', () => ({ downloadXlsx: vi.fn(), namaFileXlsx: (name) => `${name}.xlsx` }))
afterEach(() => { cleanup(); vi.resetAllMocks() })

test('Excel mengikuti sesi dan jenis tiket, termasuk tiket yang belum hadir', async () => {
  partnerApi.events.mockResolvedValue({ data: [{ id: 1, nama_event: 'Family Fest' }] })
  partnerApi.attendance.mockResolvedValue({
    sessions: [{ id: 1, label: 'Day 1', total_pass: 12, total_hadir: 2 }, { id: 2, label: 'Day 2', total_pass: 20, total_hadir: 8 }],
    kategori: [
      { id: 10, nama_tiket: 'Visitor', session_ids: [2], total_pass: 5, total_hadir: 2, per_sesi: { 1: { total_pass: 2, total_hadir: 1 }, 2: { total_pass: 3, total_hadir: 1 } } },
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
  const day2 = await screen.findByRole('button', { name: 'Day 2' })
  const select = screen.getByRole('combobox', { name: 'Filter jenis tiket' })
  expect(screen.getByText('10 dari 32 tiket sudah masuk')).toBeTruthy()
  fireEvent.change(select, { target: { value: '10' } })
  expect(screen.getByText('2 dari 5 tiket sudah masuk')).toBeTruthy()
  fireEvent.click(day2)
  expect(screen.getByText('8 dari 20 tiket sudah masuk').parentElement.textContent).toContain('40%')
  expect(within(select).queryByRole('option', { name: 'Khusus Day 1' })).toBeNull()
  fireEvent.change(select, { target: { value: '10' } })
  expect(screen.getByText('1 dari 3 tiket sudah masuk').parentElement.textContent).toContain('33%')
  expect(screen.getByText('Sudah Hadir', { selector: 'p' }).parentElement.textContent).toBe('Sudah Hadir1')
  expect(screen.getByText('Total Tiket', { selector: 'p' }).parentElement.textContent).toBe('Total Tiket3')
  const unduh = screen.getByRole('button', { name: 'Unduh Laporan (Excel)' })
  fireEvent.click(unduh)
  await waitFor(() => expect(downloadXlsx).toHaveBeenCalledTimes(1))
  const [name, rows] = downloadXlsx.mock.calls[0]
  expect(name).toBe('kehadiran-family-fest-day-2-visitor.xlsx')
  expect(rows).toContainEqual(['Filter jenis tiket: Visitor'])
  expect(rows).toContainEqual(['TOTAL', 3, 1, 2, 33])
  expect(rows.filter(row => row.length === 9).slice(1).map(row => row.slice(0, 3))).toEqual([['Peserta Tepat', 'QR2', 'Visitor']])

  fireEvent.change(select, { target: { value: '20' } })
  expect(screen.getByText('0 dari 0 tiket sudah masuk').parentElement.textContent).toContain('0%')
  const toolbar = screen.getByPlaceholderText('Cari nama atau kode tiket...').parentElement.parentElement
  expect(within(toolbar).getByText('8 hadir')).toBeTruthy()
  expect(screen.getByText('Peserta Tepat')).toBeTruthy()
  fireEvent.click(unduh)
  await waitFor(() => expect(downloadXlsx).toHaveBeenCalledTimes(2))
  expect(downloadXlsx.mock.calls[1][1]).toContainEqual(['TOTAL', 0, 0, 0, 0])
  fireEvent.change(select, { target: { value: 'all' } })
  expect(screen.getByText('8 dari 20 tiket sudah masuk')).toBeTruthy()
  fireEvent.change(select, { target: { value: '10' } })
  fireEvent.click(screen.getByRole('button', { name: 'Day 1' }))
  expect(select.value).toBe('all')
  expect(screen.getByText('2 dari 12 tiket sudah masuk')).toBeTruthy()
})

test('respons lambat dari event lama tidak menimpa laporan dan Excel event terpilih', async () => {
  partnerApi.events.mockResolvedValue({ data: [{ id: 1, nama_event: 'Event Lama' }, { id: 2, nama_event: 'Event Baru' }] })
  let resolveLama
  const lama = new Promise(resolve => { resolveLama = resolve })
  partnerApi.attendance.mockImplementation(({ event_id }) => event_id === 1 ? lama : Promise.resolve({
    sessions: [{ id: 2, label: 'Sesi Baru' }],
    kategori: [{ id: 2, nama_tiket: 'Tiket Baru', session_ids: [2] }],
  }))

  render(<Attendance />)
  await waitFor(() => expect(partnerApi.attendance).toHaveBeenCalledWith({ event_id: 1 }))
  fireEvent.change(screen.getByRole('option', { name: 'Event Baru' }).parentElement, { target: { value: '2' } })
  fireEvent.click(await screen.findByRole('button', { name: 'Sesi Baru' }))
  const select = screen.getByRole('combobox', { name: 'Filter jenis tiket' })
  fireEvent.change(select, { target: { value: '2' } })

  await act(async () => resolveLama({ sessions: [{ id: 1, label: 'Sesi Lama' }] }))

  expect(screen.getByRole('button', { name: 'Sesi Baru' })).toBeTruthy()
  expect(select.value).toBe('2')
  const unduh = screen.getByRole('button', { name: 'Unduh Laporan (Excel)' })
  expect(unduh.disabled).toBe(false)
  fireEvent.click(unduh)
  expect(downloadXlsx.mock.calls[0][0]).toBe('kehadiran-event-baru-sesi-baru-tiket-baru.xlsx')
})
