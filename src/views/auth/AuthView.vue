<script setup lang="ts">
import { computed, ref, defineAsyncComponent, onMounted, watch } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { KeyRound, Moon, ShieldUser, Sun, UserRound, UserRoundPlus } from 'lucide-vue-next'
import { api } from '../../api/client'
import { AuthOperation } from '../../api/authOperations'
import { getTransportIssue, transportMessages } from '../../api/transportErrors'
import { useConfigStore } from '../../stores/config'
import { setSession } from '../../utils/session'
import '../../auth.css'
import '@material/web/progress/circular-progress.js'

// 异步加载三张表单卡片
const LoginCard = defineAsyncComponent(() => import('../../components/auth/LoginCard.vue'))
const RegisterCard = defineAsyncComponent(() => import('../../components/auth/RegisterCard.vue'))
const ForgetCard = defineAsyncComponent(() => import('../../components/auth/ForgetCard.vue'))

const router = useRouter()
const route = useRoute()
const configStore = useConfigStore()

const emailVerification = typeof route.query.verify === 'string' ? route.query.verify : ''
const isVerifyingEmail = ref(Boolean(emailVerification))
const currentTab = ref<'login' | 'register' | 'forget'>(route.query.code ? 'register' : 'login')
const isDark = ref(localStorage.getItem('theme') === 'dark' || (!localStorage.getItem('theme') && window.matchMedia('(prefers-color-scheme: dark)').matches))
watch(isDark, dark => document.documentElement.classList.toggle('dark', dark), { immediate: true })
const logoFailed = ref(false)
watch(() => configStore.siteLogo, () => { logoFailed.value = false })
const formTitle = computed(() => isVerifyingEmail.value ? '验证登录链接' : {
  login: '登录账户', register: '创建账户', forget: '重置密码',
}[currentTab.value])
const linkError = ref('')
const loginError = computed(() => {
  if (linkError.value) return linkError.value
  if (route.query.session_error === 'rejected') return '登录已过期，请重新登录。'
  const issue = getTransportIssue(route.query.session_error)
  return configStore.communicationError || (issue ? transportMessages[issue] : '')
})

// ⚡ 关键：页面脚本加载阶段立即发起请求，不必干等 onMounted
configStore.fetchConfig()

onMounted(async () => {
  if (emailVerification) {
    try {
      const res: any = await api.get(AuthOperation.RedeemSignInLink, { query: { verify: emailVerification } })
      if (!res?.auth_data) throw new Error('登录链接已失效')
      setSession(res.auth_data, res.token, res.is_admin)
      await onAuthSuccess()
    } catch (error) {
      const issue = getTransportIssue(error)
      linkError.value = issue ? transportMessages[issue] : '此登录链接已失效，请重新登录。'
    } finally {
      isVerifyingEmail.value = false
    }
  }
})

const toggleTheme = () => {
  isDark.value = !isDark.value
  localStorage.setItem('theme', isDark.value ? 'dark' : 'light')
}

const onAuthSuccess = () => {
  const redirect = route.query.redirect
  const isInternal = typeof redirect === 'string' && /^\/(?![\\/])/.test(redirect)
  return router.replace(isInternal ? redirect : '/dashboard')
}
</script>

<template>
  <main class="access-page">
    <div class="access-content">
      <header class="access-header">
        <a :href="configStore.siteUrl" class="access-brand">
          <span class="access-mark">
            <img v-if="!logoFailed" :src="configStore.siteLogo" alt="" width="30" height="30" @error="logoFailed = true" />
            <UserRound v-else :size="20" aria-hidden="true" />
          </span>
          <span>{{ configStore.siteTitle }}</span>
        </a>
        <button type="button" class="access-theme" :aria-label="isDark ? '切换到浅色模式' : '切换到深色模式'" @click="toggleTheme">
          <component :is="isDark ? Sun : Moon" :size="20" aria-hidden="true" />
        </button>
      </header>

      <section class="access-card" aria-labelledby="access-title">
        <div class="access-intro">
          <div class="access-emblem" aria-hidden="true">
            <component :is="currentTab === 'forget' ? KeyRound : currentTab === 'register' ? UserRoundPlus : ShieldUser" />
          </div>
          <h1 id="access-title">{{ formTitle }}</h1>
          <p v-if="configStore.siteDescription" class="access-description">{{ configStore.siteDescription }}</p>
        </div>

        <div class="access-form-pane">
          <div v-if="!isVerifyingEmail && currentTab !== 'forget'" class="access-switch" :data-register="currentTab === 'register'" role="group" aria-label="账户操作">
            <span class="access-selection" aria-hidden="true"></span>
            <button type="button" :aria-pressed="currentTab === 'login'" @click="currentTab = 'login'">登录</button>
            <button type="button" :aria-pressed="currentTab === 'register'" @click="currentTab = 'register'">注册</button>
          </div>

          <p v-if="loginError" class="access-feedback access-error" role="alert">{{ loginError }}</p>

          <div v-if="isVerifyingEmail" class="access-wait" role="status">
            <md-circular-progress indeterminate></md-circular-progress>
            <span>正在验证登录链接</span>
          </div>
          <Transition v-else mode="out-in" name="access-form">
            <div :key="currentTab" class="min-w-0">
              <Suspense>
                <component
                  :is="currentTab === 'login' ? LoginCard : currentTab === 'register' ? RegisterCard : ForgetCard"
                  @switch-tab="currentTab = $event"
                  @login-success="onAuthSuccess"
                  @register-success="onAuthSuccess"
                />
                <template #fallback>
                  <div class="access-wait" role="status" aria-label="正在载入表单"><md-circular-progress indeterminate></md-circular-progress></div>
                </template>
              </Suspense>
            </div>
          </Transition>
        </div>
      </section>
    </div>
  </main>
</template>
