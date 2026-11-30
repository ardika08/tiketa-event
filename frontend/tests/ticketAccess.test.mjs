import test from 'node:test'
import assert from 'node:assert/strict'
import { TICKET_ACCESS_BASE_URL, buildTicketAccessLink } from '../src/lib/ticketAccess.js'

test('QR fallback uses the requested ticket page URL base', () => {
  assert.equal(TICKET_ACCESS_BASE_URL, 'https://tiket.diamcreative.com/tiket/saya?kode=')
})

test('QR fallback link can append an encoded order code after the query equals sign', () => {
  assert.equal(buildTicketAccessLink('NTX-AB12'), 'https://tiket.diamcreative.com/tiket/saya?kode=NTX-AB12')
  assert.equal(buildTicketAccessLink('NTX/A B'), 'https://tiket.diamcreative.com/tiket/saya?kode=NTX%2FA%20B')
})
