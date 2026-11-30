import test from 'node:test'
import assert from 'node:assert/strict'
import { initialQrLoadState, initialTicketLoadState, qrLoadReducer, ticketLoadReducer } from '../src/lib/ticketLoadState.js'

test('ticket page starts in loading state, not the no-ticket empty state', () => {
  assert.equal(initialTicketLoadState.status, 'loading')
})

test('empty state is reached only after a successful lookup with no order', () => {
  assert.deepEqual(ticketLoadReducer(initialTicketLoadState, { type: 'resolved', order: null }), {
    status: 'empty',
  })
})

test('a failed lookup shows an error and retry returns to loading', () => {
  const failed = ticketLoadReducer(initialTicketLoadState, { type: 'failed' })
  assert.deepEqual(failed, { status: 'error' })
  assert.deepEqual(ticketLoadReducer(failed, { type: 'started' }), { status: 'loading' })
})

test('a successful lookup with an order enters the ready state', () => {
  assert.deepEqual(ticketLoadReducer(initialTicketLoadState, {
    type: 'resolved',
    order: { kode_order: 'NTX-TEST' },
  }), { status: 'ready' })
})

test('a successful QR render clears the QR loading state', () => {
  assert.deepEqual(qrLoadReducer(initialQrLoadState, { type: 'rendered' }), { status: 'ready', attempt: 0 })
})

test('a failed QR render exposes a retryable error state', () => {
  const failed = qrLoadReducer(initialQrLoadState, { type: 'failed' })
  assert.deepEqual(failed, { status: 'error', attempt: 0 })
  assert.deepEqual(qrLoadReducer(failed, { type: 'retry' }), { status: 'loading', attempt: 1 })
})
