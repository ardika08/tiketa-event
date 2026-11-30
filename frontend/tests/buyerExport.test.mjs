import test from 'node:test'
import assert from 'node:assert/strict'
import { appendBuyerCouponColumn, appendBuyerFormColumns, exportableBuyers } from '../src/lib/buyerExport.js'

test('voucher code column identifies buyers and stays blank when not used', () => {
  const rows = [['Kode Pesanan', 'Nama Pembeli'], ['NTX-A1', 'Budi'], ['NTX-A2', 'Siti']]
  const buyers = [{ kode_voucher: 'HEMAT100' }, { kode_voucher: null }]
  assert.deepEqual(appendBuyerCouponColumn(rows, buyers), [
    ['Kode Pesanan', 'Kode Voucher', 'Nama Pembeli'],
    ['NTX-A1', 'HEMAT100', 'Budi'],
    ['NTX-A2', '', 'Siti'],
  ])
})

test('one column per field name, answers from every ticket type merged', () => {
  const buyers = [
    { ticket_names: { 1: 'Visitor Day 1', 2: 'Visitor Day 2', 3: 'Workshop' }, form_export: [
      { label: 'HPL', ticket_id: null, value: '20 Desember' },
      { label: 'Usia', ticket_id: 1, value: '29' },
      { label: 'Usia', ticket_id: 2, value: '31' },
      { label: 'Nama Anak', ticket_id: 3, value: 'Aisyah' },
    ] },
    { ticket_names: { 1: 'Visitor Day 1' }, form_export: [{ label: 'Usia', ticket_id: 1, value: '34' }] },
    {},
  ]
  assert.deepEqual(appendBuyerFormColumns([['Kode'], ['A'], ['B'], ['C']], buyers), [
    ['Kode', 'HPL', 'Usia', 'Nama Anak'],
    ['A', '20 Desember', '29, 31', 'Aisyah'],
    ['B', '', '34', ''],
    ['C', '', '', ''],
  ])
})

test('same answer from several tickets is not duplicated and gaps are skipped', () => {
  const buyers = [{ form_export: [
    { label: 'Usia', ticket_id: 1, value: '29' },
    { label: 'Usia', ticket_id: 2, value: '29' },
    { label: 'Usia', ticket_id: 3, value: '31' },
    { label: 'Nama Anak', ticket_id: 2, value: '' },
  ] }]
  assert.deepEqual(appendBuyerFormColumns([['Kode'], ['A']], buyers), [
    ['Kode', 'Usia'],
    ['A', '29, 31'],
  ])
})

test('column names follow the form field and never duplicate an existing header', () => {
  const buyers = [{ form_export: [{ label: 'Instagram', ticket_id: null, value: '@baru' }, { label: 'HPL', ticket_id: 4, value: 'A' }] }]
  const [headers, row] = appendBuyerFormColumns([['Kode', 'Instagram'], ['X', '@profil']], buyers)
  assert.deepEqual(headers, ['Kode', 'Instagram', 'Instagram (2)', 'HPL'])
  assert.deepEqual(row, ['X', '@profil', '@baru', 'A'])
})

test('expired buyers are dropped, other statuses stay in export', () => {
  const buyers = [
    { kode_order: 'NTX-1', status: 'lunas' },
    { kode_order: 'NTX-2', status: 'kadaluarsa' },
    { kode_order: 'NTX-3', status: 'pending' },
    { kode_order: 'NTX-4', status: 'dibatalkan' },
    { kode_order: 'NTX-5', status: 'Kadaluarsa' },
  ]
  assert.deepEqual(exportableBuyers(buyers).map((b) => b.kode_order), ['NTX-1', 'NTX-3', 'NTX-4'])
})

test('filtered rows keep voucher and form columns aligned per buyer', () => {
  const buyers = [
    { kode_order: 'NTX-1', status: 'lunas', kode_voucher: 'HEMAT100', form_export: [{ label: 'Usia', value: '29' }] },
    { kode_order: 'NTX-2', status: 'kadaluarsa', kode_voucher: 'BASI', form_export: [{ label: 'Usia', value: '99' }] },
    { kode_order: 'NTX-3', status: 'lunas', kode_voucher: null, form_export: [{ label: 'Usia', value: '31' }] },
  ]
  const daftar = exportableBuyers(buyers)
  const rows = [
    ['Kode Pesanan', 'Status'],
    ...daftar.map((b) => [b.kode_order, b.status]),
  ]
  const withCoupon = appendBuyerCouponColumn(rows, daftar)
  assert.deepEqual(appendBuyerFormColumns(withCoupon, daftar), [
    ['Kode Pesanan', 'Kode Voucher', 'Status', 'Usia'],
    ['NTX-1', 'HEMAT100', 'lunas', '29'],
    ['NTX-3', '', 'lunas', '31'],
  ])
})

test('empty or missing buyer list exports nothing instead of throwing', () => {
  assert.deepEqual(exportableBuyers([]), [])
  assert.deepEqual(exportableBuyers(undefined), [])
  assert.deepEqual(exportableBuyers([{ status: 'kadaluarsa' }]), [])
  assert.deepEqual(exportableBuyers([{}, { status: null }]).length, 2)
})
