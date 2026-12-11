import { AuthOperation } from '../api/authOperations'
import { getTransportIssue, type TransportIssue } from '../api/transportErrors'
import { createRouter } from 'vue-router'
import { AUTH_KEY, clearSession, readDashboardSnapshot } from '../utils/session'
import { loadingBar } from '../utils/loadingBar'
import { createObfuscatedHashHistory } from '../utils/routeObfuscator'

const router = createRouter({
  history: createObfuscatedHashHistory(),
  routes: [
    {
      path: '/login',
      name: 'Login',
      component: () => import('../views/auth/AuthView.vue'),
    },
    {
      path: '/:pathMatch(.*)*',
      name: 'ConsoleEntry',
      // This route is replaced by the console routes after session validation.
      component: { render: () => null },
    },
  ],
})

let verifiedAuth: string | null = null
type SessionResult = 'valid' | 'rejected' | TransportIssue
let sessionCheck: { auth: string; result: Promise<SessionResult> } | undefined
let removeConsoleRoutes: (() => void) | undefined
let failureRedirect: SessionResult | undefined
const navigationIndicators = new WeakMap<object, () => void>()

function verifySession(auth: string) {
  if (sessionCheck?.auth === auth) return sessionCheck.result
  const result: Promise<SessionResult> = import('../api/client')
    .then(({ api }) => api.get(AuthOperation.Account, { timeout: 10000, skipSessionRedirect: true }))
    .then(info => typeof info?.email === 'string' ? 'valid' as const : 'gateway_error' as const)
    .catch(error => error?.sessionExpired ? 'rejected' as const : getTransportIssue(error) ?? 'unavailable')
  const check = { auth, result }
  sessionCheck = check
  void result.finally(() => {
    if (sessionCheck === check) sessionCheck = undefined
  })
  return result
}

router.beforeEach(async to => {
  navigationIndicators.set(to, loadingBar.start())
  const auth = localStorage.getItem(AUTH_KEY)
  if (auth !== verifiedAuth) {
    verifiedAuth = null
    removeConsoleRoutes?.()
    removeConsoleRoutes = undefined
  }

  if (!auth) {
    if (to.name === 'Login') return true
    return { name: 'Login', query: { redirect: to.fullPath } }
  }

  if (!verifiedAuth) {
    if (to.name === 'Login' && failureRedirect && to.query.session_error === failureRedirect) {
      failureRedirect = undefined
      return true
    }
    const result = navigator.onLine ? await verifySession(auth) : 'unavailable'
    if (localStorage.getItem(AUTH_KEY) !== auth) return to.fullPath

    if (result !== 'valid') {
      if (result === 'rejected') clearSession()
      if (result === 'unavailable' && readDashboardSnapshot() && navigator.serviceWorker?.controller) {
        window.location.replace('/?offline=1')
        return false
      }
      if (result !== 'rejected') failureRedirect = result
      return {
        name: 'Login',
        query: {
          ...(to.name === 'Login' ? to.query : { redirect: to.fullPath }),
          session_error: result,
        },
      }
    }

    const { consoleRoutes } = await import('./console')
    if (localStorage.getItem(AUTH_KEY) !== auth) return to.fullPath
    removeConsoleRoutes?.()
    removeConsoleRoutes = router.addRoute(consoleRoutes)
    verifiedAuth = auth
    return to.name === 'Login' ? '/dashboard' : to.fullPath
  }

  if (to.name === 'Login') return '/dashboard'
  if (to.name === 'ConsoleEntry') return '/dashboard'
  return true
})

router.afterEach(to => navigationIndicators.get(to)?.())
router.onError((_, to) => navigationIndicators.get(to)?.())

window.addEventListener('storage', event => {
  if (event.key === AUTH_KEY || event.key === null) window.location.reload()
})

export { router }
