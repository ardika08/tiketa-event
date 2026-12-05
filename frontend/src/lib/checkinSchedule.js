export function defaultCheckinSessionId(activeSessionId, sessions) {
  const activeExists = sessions.some((session) => String(session.id) === String(activeSessionId))
  return activeExists ? activeSessionId : (sessions[0]?.id ?? '')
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
