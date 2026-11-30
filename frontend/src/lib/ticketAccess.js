export const TICKET_ACCESS_BASE_URL = 'https://tiket.diamcreative.com/tiket/saya?kode='

export function buildTicketAccessLink(orderCode) {
  return `${TICKET_ACCESS_BASE_URL}${encodeURIComponent(orderCode || '')}`
}
