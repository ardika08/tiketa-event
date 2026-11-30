export const initialTicketLoadState = { status: 'loading' }
export const initialQrLoadState = { status: 'loading', attempt: 0 }

export function ticketLoadReducer(_state, action) {
  switch (action.type) {
    case 'started':
      return { status: 'loading' }
    case 'resolved':
      return { status: action.order ? 'ready' : 'empty' }
    case 'failed':
      return { status: 'error' }
    default:
      return _state
  }
}

export function qrLoadReducer(state, action) {
  switch (action.type) {
    case 'started':
      return { ...state, status: 'loading' }
    case 'rendered':
      return { ...state, status: 'ready' }
    case 'failed':
      return { ...state, status: 'error' }
    case 'retry':
      return { status: 'loading', attempt: state.attempt + 1 }
    default:
      return state
  }
}
