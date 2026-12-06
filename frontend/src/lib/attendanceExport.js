// Baris ekspor "Riwayat Kehadiran" -> file .xlsx.
//
// Dipisah dari komponen supaya isi berkas bisa diuji tanpa merender React.
// Fungsi ini menerima daftar check-in dan rekap yang SUDAH tersaring sesuai
// cakupan ekspor, bukan menyaring sendiri.
//
// Filter sesi ikut ditulis di tiga tempat supaya berkas tidak pernah ambigu
// saat dibuka di Excel berbulan-bulan kemudian:
//   1. baris judul "Filter sesi: ..."
//   2. nama berkas (slug sesi)
//   3. kolom "Sesi" di tiap baris

const teks = (value) => (value === null || value === undefined ? '' : String(value))

const angka = (value) => (Number.isFinite(Number(value)) ? Number(value) : 0)

function timestampCheckin(value) {
  const timestamp = Date.parse(value)
  return Number.isFinite(timestamp) ? timestamp : Infinity
}

/**
 * Label cakupan sesi yang dipakai di layar dan di berkas.
 * @param {{id: number|string, label?: string, nama_session?: string}|null|undefined} sesi
 */
export function labelCakupanSesi(sesi) {
  if (!sesi) return 'Semua sesi'
  const label = teks(sesi.label).trim()
  const nama = teks(sesi.nama_session).trim()
  if (label && nama) return `${label} — ${nama}`
  return label || nama || 'Semua sesi'
}

/**
 * Potongan nama berkas untuk sesi terpilih.
 * `semua-sesi` dipakai saat tidak ada sesi tunggal yang dipilih.
 */
export function slugCakupanSesi(sesi, slugify) {
  if (!sesi) return 'semua-sesi'
  const dasar = `${teks(sesi.label)} ${teks(sesi.nama_session)}`.trim()
  const slug = slugify ? slugify(dasar) : dasar.toLowerCase().replace(/\s+/g, '-')
  return slug || `sesi-${teks(sesi.id) || 'tanpa-id'}`
}

/**
 * Susun seluruh baris berkas: judul, ringkasan kategori, lalu daftar check-in.
 *
 * @param {object} opsi
 * @param {string} opsi.namaEvent
 * @param {string} opsi.cakupanSesi label hasil `labelCakupanSesi`
 * @param {string} [opsi.cakupanTiket] nama jenis tiket terpilih
 * @param {Array} opsi.kategori kategori yang sudah di-scope ke sesi terpilih
 * @param {Array} opsi.checkins baris check-in yang sudah difilter
 * @param {(value: string, opts?: object) => string} opsi.formatWaktu
 * @returns {Array<Array<string|number>>}
 */
export function rowsLaporanKehadiran({ namaEvent, cakupanSesi, cakupanTiket, kategori = [], checkins = [], formatWaktu }) {
  const totalPass = kategori.reduce((s, k) => s + angka(k.total_pass), 0)
  const totalHadir = kategori.reduce((s, k) => s + angka(k.total_hadir), 0)
  // Urutkan salinan khusus Excel berdasarkan timestamp asli, bukan teks tampilan.
  const urutCheckin = [...checkins].sort((a, b) =>
    (timestampCheckin(a.checked_in_at) - timestampCheckin(b.checked_in_at)) || (angka(a.id) - angka(b.id)),
  )

  return [
    [`Riwayat Kehadiran — ${teks(namaEvent) || 'event'}`],
    [`Filter sesi: ${cakupanSesi}`],
    ...(cakupanTiket ? [[`Filter jenis tiket: ${cakupanTiket}`]] : []),
    [`Jumlah baris: ${checkins.length}`],
    [],
    [`Ringkasan per Kategori — ${cakupanSesi}`],
    ['Kategori', 'Total Tiket', 'Sudah Hadir', 'Belum Hadir', 'Kehadiran (%)'],
    ...kategori.map((k) => {
      const pass = angka(k.total_pass)
      const hadir = angka(k.total_hadir)
      return [
        teks(k.nama_tiket),
        pass,
        hadir,
        Math.max(0, pass - hadir),
        angka(k.persentase),
      ]
    }),
    [
      'TOTAL',
      totalPass,
      totalHadir,
      Math.max(0, totalPass - totalHadir),
      totalPass ? Math.round((totalHadir / totalPass) * 100) : 0,
    ],
    [],
    // Kolom "Kategori" ditambahkan karena rekap di atas dikelompokkan per
    // kategori; tanpa itu petugas harus menebak tiket mana milik baris mana.
    ['Nama Pemegang', 'Kode QR', 'Kategori', 'Sesi', 'Gate', 'Petugas', 'Waktu Check-in', 'Status', 'Catatan'],
    ...urutCheckin.map((c) => [
      teks(c.nama_pemegang),
      teks(c.kode_qr),
      teks(c.nama_tiket),
      teks(c.session?.label),
      teks(c.gate?.nama_gate),
      teks(c.staff?.nama),
      c.checked_in_at ? formatWaktu(c.checked_in_at) : '',
      teks(c.status),
      teks(c.catatan),
    ]),
  ]
}
