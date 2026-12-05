import test from 'node:test'
import assert from 'node:assert/strict'
import { defaultCheckinSessionId, persistedCheckinScheduleMatches, scheduleRowsFromReload } from '../src/lib/checkinSchedule.js'

test('schedule editor defaults to the session currently selected by the scanner', () => {
  const sessions = [{ id: 11 }, { id: 22 }]
  assert.equal(defaultCheckinSessionId(22, sessions), 22)
  assert.equal(defaultCheckinSessionId(99, sessions), 11)
})

test('save confirmation reads schedule rows from the useApi snapshot wrapper', () => {
  const row = { session_id: 11, ticket_type_id: 5, checkin_mulai: '2026-12-05T08:00', checkin_selesai: '2026-12-05T09:30' }
  assert.deepEqual(scheduleRowsFromReload({ eventId: 1, response: { jadwal_checkin: [row] } }), [row])
  assert.deepEqual(scheduleRowsFromReload({ jadwal_checkin: [row] }), [row])
  assert.equal(scheduleRowsFromReload({ eventId: 1, response: null }), null)
  assert.equal(scheduleRowsFromReload(null), null)
  // Inti bug: bungkus useApi TIDAK punya jadwal_checkin di level atas.
  assert.equal(persistedCheckinScheduleMatches(
    { eventId: 1, response: { jadwal_checkin: [row] } }.jadwal_checkin,
    { sessionId: 11, ticketTypeId: 5, start: '2026-12-05T08:00', end: '2026-12-05T09:30' },
  ), false)
  assert.equal(persistedCheckinScheduleMatches(
    scheduleRowsFromReload({ eventId: 1, response: { jadwal_checkin: [row] } }),
    { sessionId: 11, ticketTypeId: 5, start: '2026-12-05T08:00', end: '2026-12-05T09:30' },
  ), true)
})

test('save confirmation requires exact session, ticket, and manual window from the refreshed API response', () => {
  const rows = [
    { session_id: 11, ticket_type_id: 5, checkin_mulai: '2026-12-05T08:00', checkin_selesai: '2026-12-05T09:30' },
    { session_id: 22, ticket_type_id: 5, checkin_mulai: null, checkin_selesai: null },
  ]
  assert.equal(persistedCheckinScheduleMatches(rows, {
    sessionId: 11, ticketTypeId: 5, start: '2026-12-05T08:00', end: '2026-12-05T09:30',
  }), true)
  assert.equal(persistedCheckinScheduleMatches(rows, {
    sessionId: 22, ticketTypeId: 5, start: '2026-12-05T08:00', end: '2026-12-05T09:30',
  }), false)
  assert.equal(persistedCheckinScheduleMatches(rows, {
    sessionId: 22, ticketTypeId: 5, start: null, end: null,
  }), true)
})
