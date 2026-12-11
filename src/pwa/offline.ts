import { AUTH_KEY, clearSession, readDashboardSnapshot } from '../utils/session'
import './offline.css'

function renderSnapshot() {
  const snapshot = readDashboardSnapshot()
  const hasSnapshot = Boolean(snapshot)
  document.querySelector<HTMLElement>('#snapshot')!.hidden = !hasSnapshot
  document.querySelector<HTMLElement>('#empty')!.hidden = hasSnapshot
  document.querySelector<HTMLElement>('#sign-out')!.hidden = !localStorage.getItem(AUTH_KEY)
  document.querySelector('#site-title')!.textContent = snapshot?.siteTitle || ''
  document.querySelector('#plan-name')!.textContent = snapshot?.planName || '暂无生效套餐'
  document.querySelector('#usage')!.textContent = snapshot?.planName
    ? `${formatUsage(snapshot.usedBytes)} / ${formatUsage(snapshot.totalBytes)}`
    : '—'
  document.querySelector('#expiry')!.textContent = snapshot?.expiresAt
    ? new Date(snapshot.expiresAt * 1000).toLocaleDateString()
    : snapshot?.planName ? '无固定到期日' : '—'
  document.querySelector('#saved-at')!.textContent = snapshot
    ? `同步于 ${new Date(snapshot.savedAt).toLocaleString()}`
    : ''
}

function formatUsage(bytes: number) {
  const unit = bytes >= 1024 ** 3 ? 'GB' : 'MB'
  const scale = unit === 'GB' ? 1024 ** 3 : 1024 ** 2
  return `${(bytes / scale).toLocaleString('zh-CN', { maximumFractionDigits: 2 })} ${unit}`
}

document.querySelector('#sign-out')!.addEventListener('click', () => {
  clearSession()
  renderSnapshot()
})
window.addEventListener('storage', renderSnapshot)
renderSnapshot()
