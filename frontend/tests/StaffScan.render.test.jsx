import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, test, vi } from 'vitest'
import StaffScan from '../src/pages/staff/StaffScan'
import { staffApi } from '../src/lib/api'

vi.mock('../src/lib/api', () => ({
  staffApi: { events: vi.fn(), sessions: vi.fn(), scan: vi.fn() },
}))

afterEach(cleanup)

test('menampilkan Day 2 tetapi memakai sesi bawaan untuk memindai tiket lama', async () => {
  staffApi.events.mockResolvedValue({ data: [{ id: 1, nama_event: 'Event' }] })
  staffApi.sessions.mockResolvedValue({
    sesi_aktif_id: 20, sesi_bawaan_id: 10, scan_tersedia: true,
    data: [{ id: 10, label: 'Sesi tanpa jadwal' }, { id: 20, label: 'Day 2' }],
  })
  staffApi.scan.mockResolvedValue({ status: 'valid' })

  render(<StaffScan />)
  await screen.findByText('Day 2')
  fireEvent.change(screen.getByLabelText('Kode QR tiket'), { target: { value: 'QR-TEST' } })
  fireEvent.click(screen.getByRole('button', { name: 'Periksa tiket' }))

  await waitFor(() => expect(staffApi.scan).toHaveBeenCalledWith({
    event_id: 1, session_id: 10, kode_qr: 'QR-TEST',
  }))
})
