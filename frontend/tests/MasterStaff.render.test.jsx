import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, expect, test, vi } from 'vitest'
import MasterStaff from '../src/pages/partner/MasterStaff'
import { partnerApi } from '../src/lib/api'

vi.mock('../src/lib/api', () => ({ partnerApi: {
  staffs: vi.fn(), gates: vi.fn(), staffSessionOptions: vi.fn(), updateStaff: vi.fn(),
} }))
afterEach(cleanup)

test('Kelola staff memuat penugasan tersimpan dan mengirim dua sesi yang dipilih', async () => {
  const sesi = [{ id: 8, label: 'Day 1' }, { id: 9, label: 'Day 2' }]
  partnerApi.staffs.mockResolvedValue({ data: [{ id: 4, nama: 'Petugas A', status: 'aktif', gate_id: 1, sessions: [sesi[0]] }] })
  partnerApi.gates.mockResolvedValue({ data: [{ id: 1, event_id: 3, nama_gate: 'Gate Utama' }] })
  partnerApi.staffSessionOptions.mockResolvedValue({ data: [
    { id: 3, nama_event: 'Family Fest', sessions: sesi },
    { id: 4, nama_event: 'Event Lain', sessions: [{ id: 10, label: 'Sesi lain' }] },
  ] })
  partnerApi.updateStaff.mockResolvedValue({})
  render(<MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}><MasterStaff /></MemoryRouter>)
  fireEvent.click(await screen.findByRole('button', { name: 'Kelola' }))
  expect((await screen.findByRole('checkbox', { name: 'Day 1' })).checked).toBe(true)
  expect(screen.queryByRole('checkbox', { name: 'Sesi lain' })).toBeNull()
  fireEvent.click(screen.getByRole('checkbox', { name: 'Day 2' }))
  fireEvent.click(screen.getByRole('button', { name: 'Simpan' }))
  await waitFor(() => expect(partnerApi.updateStaff).toHaveBeenCalledWith(4, expect.objectContaining({ session_ids: [8, 9] })))
})
