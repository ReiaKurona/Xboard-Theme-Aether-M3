import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { api } from '../api/client'
import { AuthOperation } from '../api/authOperations'
import { getTransportIssue, transportMessages } from '../api/transportErrors'

export interface SiteConfig {
  tos_url: string | null
  is_email_verify: number
  is_invite_force: number
  email_whitelist_suffix: string[] | 0
  is_captcha: number
  captcha_type: 'turnstile' | 'recaptcha' | 'recaptcha-v3'
  recaptcha_site_key: string | null
  recaptcha_v3_site_key: string | null
  turnstile_site_key: string | null
  app_description: string // 站点描述 (例如你站点的 "New ME!")
  app_url: string         // 站点域名 URL
  logo: string | null     // Logo 图片地址
}

const CACHE_KEY = 'site_signin_options'

function readCachedConfig(): SiteConfig | null {
  try {
    return JSON.parse(localStorage.getItem(CACHE_KEY) || 'null')
  } catch {
    return null
  }
}

export const useConfigStore = defineStore('config', () => {
  // 1. 初始化时先读本地持久化缓存，实现 0ms 首屏秒开
  const config = ref<SiteConfig | null>(readCachedConfig())
  const loading = ref(false)
  const communicationError = ref('')
  let pendingConfig: Promise<SiteConfig | undefined> | undefined

  // 站点 Logo（接口没有配置时，回退到 Blade 注入的 settings.logo）
  const defaultLogo = `${(window as any).settings?.assets_path || '.'}/app-icon-192.png`
  const siteLogo = computed(() => {
    return config.value?.logo || (window as any).settings?.logo || defaultLogo
  })

  // 优先显示站点配置的名称。
  const siteTitle = computed(() => {
    return (window as any).settings?.title || '控制台'
  })

  // 站点描述（即接口返回的 app_description）
  const siteDescription = computed(() => {
    return config.value?.app_description || (window as any).settings?.description || ''
  })

  // 站点主页链接
  const siteUrl = computed(() => {
    return config.value?.app_url || (window as any).routerBase || '/'
  })

  function fetchConfig() {
    if (pendingConfig) return pendingConfig
    loading.value = true
    communicationError.value = ''
    pendingConfig = api.get(AuthOperation.GuestSettings)
      .then((result: SiteConfig) => {
        config.value = result
        try { localStorage.setItem(CACHE_KEY, JSON.stringify(result)) } catch {}
        return result
      })
      .catch(error => {
        const issue = getTransportIssue(error)
        if (issue) communicationError.value = transportMessages[issue]
        return undefined
      })
      .finally(() => {
        loading.value = false
        pendingConfig = undefined
      })
    return pendingConfig
  }

  return {
    config,
    loading,
    communicationError,
    siteLogo,
    siteTitle,
    siteDescription,
    siteUrl,
    fetchConfig
  }
})
