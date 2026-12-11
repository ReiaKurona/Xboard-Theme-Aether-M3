export const DOWNLOAD_SESSION_KEY = 'reiadown_token'
export const DOWNLOAD_SESSION_CHANGE = 'download-session-change'

export function setDownloadSession(token: string) {
  if (token) localStorage.setItem(DOWNLOAD_SESSION_KEY, token)
  else localStorage.removeItem(DOWNLOAD_SESSION_KEY)
  window.dispatchEvent(new Event(DOWNLOAD_SESSION_CHANGE))
}
