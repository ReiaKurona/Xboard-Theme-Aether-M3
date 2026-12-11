import wasmUrl from '../wasm-bindings/transport_bg.wasm?url'
import { getTransportIssue, transportMessages } from './transportErrors'

type Bindings = typeof import('../wasm-bindings/transport.js')
let ready: Promise<Bindings> | undefined

export function loadTransport() {
  ready ??= import('../wasm-bindings/transport.js').then(async bindings => {
    const response = await fetch(wasmUrl)
    if (response.headers.get('cf-mitigated') === 'challenge') {
      throw Object.assign(new Error(transportMessages.blocked), { transportCode: 'blocked' })
    }
    if (!response.ok) throw new Error(`WASM HTTP ${response.status}`)

    const mime = response.headers.get('content-type')?.split(';')[0]?.trim().toLowerCase()
    const module = mime === 'application/wasm' ? response : await response.arrayBuffer()
    await bindings.default({ module_or_path: module })
    return bindings
  }).catch(error => {
    ready = undefined
    if (getTransportIssue(error)) throw error
    throw Object.assign(new Error(transportMessages.wasm_unavailable), {
      transportCode: 'wasm_unavailable',
      cause: error,
    })
  })
  return ready
}

export async function wasmFetch(url: string | URL, options: RequestInit = {}) {
  const transport = await loadTransport()
  return transport.fetch_request(url.toString(), options)
}

export async function wasmSocket(url: string) {
  const transport = await loadTransport()
  const socket = transport.open_socket(url)
  return {
    socket,
    send: (message: string) => transport.send_socket_text(socket, message),
    close: () => transport.close_socket(socket),
  }
}
