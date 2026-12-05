export function defaultCheckinSessionId(activeSessionId, sessions) {
  const activeExists = sessions.some((session) => String(session.id) === String(activeSessionId))
  return activeExists ? activeSessionId : (sessions[0]?.id ?? '')
}

/**
 * `reload()` dari useApi mengembalikan snapshot pembungkus ({ eventId, response }),
 * bukan respons API langsung. Terima dua bentuk supaya konfirmasi tidak pernah
 * gagal hanya karena salah baca bungkusnya.
 */
export function scheduleRowsFromReload(refreshed) {
  if (!refreshed) return null
  if (Array.isArray(refreshed.jadwal_checkin)) return refreshed.jadwal_checkin
  if (Array.isArray(refreshed.response?.jadwal_checkin)) return refreshed.response.jadwal_checkin
  return null
}

export function persistedCheckinScheduleMatches(rows, { sessionId, ticketTypeId, start, end }) {
  const row = rows?.find((item) =>
    String(item.session_id) === String(sessionId)
    && String(item.ticket_type_id) === String(ticketTypeId),
  )
  if (!row) return false
  return (row.checkin_mulai ?? null) === (start || null)
    && (row.checkin_selesai ?? null) === (end || null)
}
