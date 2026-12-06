import test from 'node:test'
import assert from 'node:assert/strict'
import { labelCakupanSesi, slugCakupanSesi, rowsLaporanKehadiran } from '../src/lib/attendanceExport.js'

const slugify = (t) => t.toLowerCase().replace(/[^a-z0-9\s-]/g, '').trim().replace(/\s+/g, '-')

test('label cakupan sesi kosong berarti semua sesi', () => {
  assert.equal(labelCakupanSesi(null), 'Semua sesi')
  assert.equal(labelCakupanSesi(undefined), 'Semua sesi')
})

test('label cakupan sesi menggabungkan label dan nama sesi', () => {
  assert.equal(
    labelCakupanSesi({ label: 'Day 1 Expo B', nama_session: 'Mommils Family Fest Expo B' }),
    'Day 1 Expo B — Mommils Family Fest Expo B',
  )
  // Nama sesi kosong tidak menyisakan pemisah menggantung.
  assert.equal(labelCakupanSesi({ label: 'Day 1', nama_session: '' }), 'Day 1')
})

test('slug nama berkas mengikuti sesi terpilih', () => {
  assert.equal(slugCakupanSesi(null, slugify), 'semua-sesi')
  assert.equal(
    slugCakupanSesi({ id: 4, label: 'Day 1 Expo B', nama_session: 'Mommils Family Fest Expo B' }, slugify),
    'day-1-expo-b-mommils-family-fest-expo-b',
  )
  // Sesi tanpa label valid tetap menghasilkan slug yang bisa dipakai.
  assert.equal(slugCakupanSesi({ id: 9, label: '', nama_session: '' }, slugify), 'sesi-9')
})

test('baris laporan memuat filter sesi yang dipilih, bukan hanya di layar', () => {
  const rows = rowsLaporanKehadiran({
    namaEvent: 'Mommils Family Fest 2026',
    cakupanSesi: 'Day 1 Expo B — Mommils Family Fest Expo B',
    kategori: [{ nama_tiket: 'Single Prenatal Yoga', total_pass: 10, total_hadir: 4, persentase: 40 }],
    checkins: [
      {
        nama_pemegang: 'Sari', kode_qr: 'ABC123', nama_tiket: 'Single Prenatal Yoga',
        session: { label: 'Day 1 Expo B' }, gate: { nama_gate: 'Gate A' },
        staff: { nama: 'Rina' }, checked_in_at: '2026-12-05T08:10:00+07:00', status: 'berhasil',
      },
    ],
    formatWaktu: (v) => `WAKTU(${v})`,
  })

  assert.equal(rows[0][0], 'Riwayat Kehadiran — Mommils Family Fest 2026')
  assert.equal(rows[1][0], 'Filter sesi: Day 1 Expo B — Mommils Family Fest Expo B')
  assert.equal(rows[2][0], 'Jumlah baris: 1')

  const headerKategori = rows[5]
  assert.deepEqual(headerKategori, ['Kategori', 'Total Tiket', 'Sudah Hadir', 'Belum Hadir', 'Kehadiran (%)'])
  assert.deepEqual(rows[6], ['Single Prenatal Yoga', 10, 4, 6, 40])
  // Total baris wajib angka, bukan string — Excel harus bisa menjumlahkannya.
  assert.deepEqual(rows[7], ['TOTAL', 10, 4, 6, 40])

  const headerCheckin = rows[9]
  assert.deepEqual(headerCheckin, [
    'Nama Pemegang', 'Kode QR', 'Kategori', 'Sesi', 'Gate', 'Petugas', 'Waktu Check-in', 'Status', 'Catatan',
  ])
  assert.deepEqual(rows[10], [
    'Sari', 'ABC123', 'Single Prenatal Yoga', 'Day 1 Expo B', 'Gate A', 'Rina',
    'WAKTU(2026-12-05T08:10:00+07:00)', 'berhasil', '',
  ])
})

test('laporan tetap utuh saat belum ada check-in dan kategori kosong', () => {
  const rows = rowsLaporanKehadiran({
    namaEvent: '', cakupanSesi: 'Semua sesi', kategori: [], checkins: [], formatWaktu: (v) => v,
  })

  assert.equal(rows[0][0], 'Riwayat Kehadiran — event')
  const total = rows.find((r) => r[0] === 'TOTAL')
  assert.deepEqual(total, ['TOTAL', 0, 0, 0, 0])
  // Header check-in tetap ada supaya berkas tidak terbaca sebagai rusak.
  assert.equal(rows.at(-1)[0], 'Nama Pemegang')
  assert.equal(rows.length, 9)
})

test('persentase total dihitung dari angka kategori, bukan dari label persen', () => {
  const rows = rowsLaporanKehadiran({
    namaEvent: 'E', cakupanSesi: 'Semua sesi',
    kategori: [
      { nama_tiket: 'A', total_pass: 3, total_hadir: 1, persentase: 33 },
      { nama_tiket: 'B', total_pass: 5, total_hadir: 4, persentase: 80 },
    ],
    checkins: [], formatWaktu: (v) => v,
  })

  // 5 dari 8 = 63% (bukan rata-rata 33 & 80 = 57%).
  const total = rows.find((r) => r[0] === 'TOTAL')
  assert.deepEqual(total, ['TOTAL', 8, 5, 3, 63])
})

test('nilai null tidak menjadi teks "null" di berkas', () => {
  const rows = rowsLaporanKehadiran({
    namaEvent: 'E', cakupanSesi: 'Semua sesi',
    kategori: [{ nama_tiket: 'A', total_pass: null, total_hadir: null, persentase: null }],
    checkins: [{ nama_pemegang: 'Budi', kode_qr: 'X', nama_tiket: null, session: null, gate: null, staff: null, checked_in_at: null, status: 'berhasil', catatan: null }],
    formatWaktu: (v) => v,
  })

  assert.deepEqual(rows[6], ['A', 0, 0, 0, 0])
  assert.deepEqual(rows[10], ['Budi', 'X', '', '', '', '', '', 'berhasil', ''])
})

test('detail Excel urut dari scan pertama tanpa mengubah urutan data panel', () => {
  const checkins = Object.freeze([
    { id: 4, kode_qr: 'TERAKHIR', checked_in_at: '2026-12-06T09:17:00+07:00' },
    { id: 3, kode_qr: 'KETIGA', checked_in_at: '2026-12-06T09:10:30+07:00' },
    { id: 2, kode_qr: 'KEDUA', checked_in_at: '2026-12-06T02:10:30Z' },
    { id: 1, kode_qr: 'PERTAMA', checked_in_at: '2026-12-06T09:10:10+07:00' },
    { id: 5, kode_qr: 'TANPA-WAKTU', checked_in_at: null },
  ])
  const rows = rowsLaporanKehadiran({
    namaEvent: 'E', cakupanSesi: 'Day 2', cakupanTiket: 'Visitor', checkins, formatWaktu: () => 'WIB',
  })
  const detail = rows.slice(rows.findIndex((r) => r[0] === 'Nama Pemegang') + 1)
  assert.deepEqual(detail.map((r) => r[1]), ['PERTAMA', 'KEDUA', 'KETIGA', 'TERAKHIR', 'TANPA-WAKTU'])
})
