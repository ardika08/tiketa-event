import { cleanup, render, screen } from '@testing-library/react'
import { afterEach, expect, test, vi } from 'vitest'
import StaffProfile from '../src/pages/staff/StaffProfile'
import { staffApi } from '../src/lib/api'

vi.mock('../src/lib/api', () => ({ staffApi: { profile: vi.fn() } }))
afterEach(cleanup)

test('profil menampilkan identitas dan penugasan dari record staff', async () => {
  staffApi.profile.mockResolvedValue({ data: {
    nama: 'Nama Penugasan', email_login: 'petugas@example.test', peran: 'Koordinator',
    gate: { nama_gate: 'Gate Expo' },
    sessions: [{ id: 1, label: 'Day 1', event: { nama_event: 'Family Fest' } }, { id: 2, label: 'Day 2' }],
  } })
  render(<StaffProfile />)
  expect(await screen.findByText('Nama Penugasan')).toBeTruthy()
  for (const value of ['petugas@example.test', 'Koordinator', 'Gate Expo', 'Day 1', 'Day 2', 'Family Fest']) {
    expect(screen.getByText(value)).toBeTruthy()
  }
})
