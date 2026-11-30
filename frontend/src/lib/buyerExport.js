// Kolom tambahan untuk ekspor Data Pembeli.
//
// Sumbernya `form_export` dari API: server sudah menyaring hanya field formulir
// yang terdaftar untuk event + jenis tiket yang dibeli pembeli.
//
// Satu field = satu kolom, apa pun jenis tiketnya. Jadi "Nama Anak" tetap satu
// kolom walau diisi lewat beberapa jenis tiket; kalau jawabannya berbeda antar
// tiket, nilainya digabung dengan koma. Urutan kolom mengikuti urutan field di
// formulir, bukan urutan baris, supaya arti kolom tidak berubah antar unduhan.

const label = (value) => value === null || value === undefined ? '' : String(value).trim()

// Status yang tidak boleh masuk berkas ekspor Data Pembeli.
//
// `kadaluarsa` = order pending yang lewat batas bayar lalu ditutup sistem:
// kuota dilepas, tiket tidak pernah terbit, uang tidak pernah masuk. Baris
// seperti itu bukan pembeli, jadi hanya menambah baris kosong di Excel dan
// bikin rekap partner salah hitung. Pesanan `dibatalkan` sengaja TIDAK ikut
// dibuang: pembatalan biasanya tindakan partner sendiri (refund/permintaan
// pembeli) dan jejaknya masih perlu terlihat.
//
// Order `pending` yang batas bayarnya sudah lewat tetapi belum diproses
// penjadwal tetap ikut: statusnya masih bisa berubah jadi lunas lewat
// rekonsiliasi gateway, jadi belum tentu kadaluarsa.
const STATUS_DIKECUALIKAN = new Set(['kadaluarsa'])

/**
 * Saring pembeli yang boleh diekspor.
 *
 * Dipakai bersama `appendBuyerCouponColumn`/`appendBuyerFormColumns`, dan
 * WAJIB memakai daftar yang sama dengan baris tabel Excel — kolom voucher dan
 * kolom formulir dicocokkan per indeks baris, jadi kalau daftarnya beda,
 * nilainya bergeser ke pembeli lain.
 */
export function exportableBuyers(buyers) {
  const daftar = Array.isArray(buyers) ? buyers : []
  return daftar.filter((buyer) => !STATUS_DIKECUALIKAN.has(label(buyer?.status).toLowerCase()))
}

/** Sisipkan kode voucher di samping kode pesanan agar pemakai mudah dikenali. */
export function appendBuyerCouponColumn([headers, ...rows], buyers) {
  const orderCodeIndex = headers.findIndex((header) => label(header).toLowerCase() === 'kode pesanan')
  const index = orderCodeIndex === -1 ? headers.length : orderCodeIndex + 1

  return [
    [...headers.slice(0, index), 'Kode Voucher', ...headers.slice(index)],
    ...rows.map((row, rowIndex) => [
      ...row.slice(0, index),
      label(buyers[rowIndex]?.kode_voucher),
      ...row.slice(index),
    ]),
  ]
}

/** Satu kolom per label field; jawaban semua jenis tiket digabung. */
export function appendBuyerFormColumns([headers, ...rows], buyers) {
  const order = new Map()
  const answersByRow = buyers.map((buyer) => {
    const answers = new Map()
    for (const answer of Array.isArray(buyer.form_export) ? buyer.form_export : []) {
      const name = label(answer?.label)
      const value = label(answer?.value)
      if (!name || value === '') continue
      // Map menjaga urutan kemunculan pertama. Urutan field konsisten karena
      // server mengirimkannya berdasarkan `urutan` formulir.
      if (!order.has(name)) order.set(name, [])
      const values = order.get(name)
      if (!answers.has(name)) answers.set(name, [])
      const collected = answers.get(name)
      if (!collected.includes(value)) collected.push(value)
      if (!values.includes(value)) values.push(value)
    }
    return answers
  })

  const usedHeaders = new Set(headers.map((header) => String(header).toLowerCase()))
  const headings = new Map()
  for (const name of [...order.keys()]) {
    let unique = name
    for (let suffix = 2; usedHeaders.has(unique.toLowerCase()); suffix++) unique = `${name} (${suffix})`
    usedHeaders.add(unique.toLowerCase())
    headings.set(name, unique)
  }

  const keys = [...order.keys()]
  return [
    [...headers, ...keys.map((key) => headings.get(key))],
    ...rows.map((row, index) => [...row, ...keys.map((key) => answersByRow[index]?.get(key)?.join(', ') ?? '')]),
  ]
}
