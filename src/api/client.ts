import { AUTH_KEY, clearSession } from '../utils/session'
import { loadTransport } from './transport'
import { AuthOperation } from './authOperations'
import type { OperationId } from './operations'

interface Options {
  query?: Record<string, unknown>
  timeout?: number
  skipSessionRedirect?: boolean
}

type Transport = Awaited<ReturnType<typeof loadTransport>>
type SendPanelRequest = (
  transport: Transport, server: string, auth: string, language: string, signal: AbortSignal,
) => ReturnType<Transport['panel_request']>

const base = new URL((window as Window & { routerBase?: string }).routerBase || '/', location.origin)

export async function requestPanel(
  send: SendPanelRequest,
  options: Options & { authenticated: boolean; forbiddenExpiresSession?: boolean },
) {
  const auth = options.authenticated ? localStorage.getItem(AUTH_KEY) : null
  const language = localStorage.getItem('lang') || 'zh-CN'
  const controller = new AbortController()
  const timer = options.timeout ? window.setTimeout(() => controller.abort(), options.timeout) : undefined

  try {
    const transport = await loadTransport()
    const response = await send(transport, base.href, auth ?? '', language, controller.signal)

    let status: number
    let fromGateway: boolean
    let data: any
    try {
      status = response.status
      fromGateway = response.fromGateway
      data = response.data
    } finally {
      response.free()
    }

    const sessionExpired = fromGateway && (status === 401 || (status === 403 && options.forbiddenExpiresSession))
    if (sessionExpired && auth && auth === localStorage.getItem(AUTH_KEY)) {
      if (!options.skipSessionRedirect) {
        clearSession()
        location.hash = '#/login'
      }
      throw Object.assign(new Error(data?.message || '登录已过期，请重新登录'), { status, sessionExpired })
    }
    if (status === 422 && data?.errors) {
      const first = Object.values(data.errors)[0]
      const message = Array.isArray(first) ? first[0] : first
      throw Object.assign(new Error(typeof message === 'string' ? message : data?.message || '请检查输入'), { status })
    }
    if (status !== 304 && (status < 200 || status >= 300 || data?.status === 'fail')) {
      throw Object.assign(new Error(data?.message || '请求失败'), { status })
    }

    return data
  } finally {
    window.clearTimeout(timer)
  }
}

async function request(operation: OperationId, body: Record<string, unknown> = {}, options: Options = {}) {
  const data = await requestPanel(
    (transport, server, auth, language, signal) =>
      transport.panel_request(server, operation, { query: options.query ?? {}, body }, auth, language, signal),
    { ...options, authenticated: operation >= 100, forbiddenExpiresSession: operation === AuthOperation.Account },
  )
  if (data?.type !== undefined) return data
  return data?.status === 'success' ? data.data : data?.data ?? data
}

export const api = {
  get(operation: OperationId, options?: Options) {
    return request(operation, {}, options)
  },
  post(operation: OperationId, body?: Record<string, unknown>, options?: Options) {
    return request(operation, body, options)
  },
}
