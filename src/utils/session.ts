export const AUTH_KEY = 'auth_data'
const OFFLINE_SESSION_KEY = 'aether_offline_session'
const SNAPSHOT_KEY = 'aether_offline_dashboard'

export interface DashboardSnapshot {
  savedAt: number
  siteTitle: string
  planName: string
  expiresAt: number | null
  usedBytes: number
  totalBytes: number
}

export function setSession(auth: string, configToken?: string, isAdmin = false) {
  clearOfflineSnapshot()
  if (configToken) localStorage.setItem('sub_token', configToken)
  else localStorage.removeItem('sub_token')
  localStorage.setItem('is_admin', isAdmin ? '1' : '0')
  localStorage.setItem(AUTH_KEY, auth)
}

export function clearSession() {
  clearOfflineSnapshot()
  localStorage.removeItem(AUTH_KEY)
  localStorage.removeItem('sub_token')
  localStorage.removeItem('is_admin')
}

function clearOfflineSnapshot() {
  localStorage.removeItem(OFFLINE_SESSION_KEY)
  localStorage.removeItem(SNAPSHOT_KEY)
}

export function saveDashboardSnapshot(auth: string, snapshot: DashboardSnapshot) {
  if (!auth || localStorage.getItem(AUTH_KEY) !== auth || !globalThis.crypto?.randomUUID) return
  try {
    const id = localStorage.getItem(OFFLINE_SESSION_KEY) || crypto.randomUUID()
    localStorage.setItem(OFFLINE_SESSION_KEY, id)
    localStorage.setItem(SNAPSHOT_KEY, JSON.stringify({ id, snapshot }))
  } catch {
    // The online console is still available when browser storage is full.
  }
}

export function readDashboardSnapshot(): DashboardSnapshot | null {
  try {
    const auth = localStorage.getItem(AUTH_KEY)
    const id = localStorage.getItem(OFFLINE_SESSION_KEY)
    const entry = JSON.parse(localStorage.getItem(SNAPSHOT_KEY) || 'null')
    return auth && id && entry?.id === id ? entry.snapshot : null
  } catch {
    return null
  }
}
