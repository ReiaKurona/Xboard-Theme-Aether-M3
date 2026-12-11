<script setup lang="ts">
import { ref } from 'vue'
import { Eye, EyeOff, LockKeyhole, Mail } from 'lucide-vue-next'
import { api } from '../../api/client'
import { AuthOperation } from '../../api/authOperations'
import { getTransportIssue, transportMessages } from '../../api/transportErrors'
import { setSession } from '../../utils/session'
import '@material/web/textfield/outlined-text-field.js'
import '@material/web/button/filled-button.js'
import '@material/web/button/text-button.js'
import '@material/web/progress/circular-progress.js'

const emit = defineEmits(['switch-tab', 'login-success'])

// 登录模式：密码登录 | 邮件免密链接登录 (3.7)
const loginMode = ref<'password' | 'mailLink'>('password')
const email = ref('')
const password = ref('')
const loading = ref(false)
const errorMsg = ref('')
const mailSent = ref(false)
const showPassword = ref(false)

function switchMode() {
  loginMode.value = loginMode.value === 'password' ? 'mailLink' : 'password'
  mailSent.value = false
  errorMsg.value = ''
  showPassword.value = false
}

const onEmailInput = (e: Event) => { email.value = (e.target as HTMLInputElement).value }
const onPasswordInput = (e: Event) => { password.value = (e.target as HTMLInputElement).value }

const handleLogin = async () => {
  if (loading.value) return
  if (!email.value) {
    errorMsg.value = '请输入邮箱'
    return
  }

  // 3.7 邮件免密链接登录流程
  if (loginMode.value === 'mailLink') {
    loading.value = true
    errorMsg.value = ''
    try {
      await api.post(AuthOperation.SendSignInLink, {
        email: email.value,
        redirect: '/dashboard'
      })
      mailSent.value = true
    } catch (error) {
      const issue = getTransportIssue(error)
      errorMsg.value = issue ? transportMessages[issue] : '暂时无法发送登录链接，请稍后重试。'
    } finally {
      loading.value = false
    }
    return
  }

  // 3.4 标准密码登录
  if (!password.value || password.value.length < 8) {
    errorMsg.value = '密码不能少于 8 位'
    return
  }

  loading.value = true
  errorMsg.value = ''
  try {
    const res: any = await api.post(AuthOperation.SignIn, {
      email: email.value,
      password: password.value
    })
    if (!res?.auth_data) throw new Error('暂时无法登录，请重试。')
    setSession(res.auth_data, res.token, res.is_admin)
    emit('login-success')
  } catch (error) {
    const issue = getTransportIssue(error)
    const status = (error as { status?: number })?.status
    if (issue) errorMsg.value = transportMessages[issue]
    else if (status === 429) errorMsg.value = '操作过于频繁，请稍后再试。'
    else if (status && status < 500) errorMsg.value = '登录未成功，请检查邮箱和密码。'
    else errorMsg.value = '暂时无法登录，请稍后重试。'
  } finally {
    loading.value = false
  }
}
</script>

<!-- eslint-disable vue/no-deprecated-slot-attribute -->
<template>
  <form class="access-form" :aria-busy="loading" @submit.prevent="handleLogin">
    <p v-if="errorMsg" class="access-feedback access-error" role="alert">{{ errorMsg }}</p>

    <!-- 邮件免密发送成功提示 -->
    <div v-if="mailSent" class="access-feedback access-success" role="status">
      <strong>请查看邮箱</strong>
      <p>打开邮件中的登录链接即可继续。</p>
    </div>

    <md-outlined-text-field
      label="邮箱地址"
      type="email"
      name="email"
      autocomplete="username"
      :value="email"
      @input="onEmailInput"
      class="w-full"
      required
    >
      <Mail slot="leading-icon" :size="20" aria-hidden="true" />
    </md-outlined-text-field>

    <md-outlined-text-field
      v-if="loginMode === 'password'"
      label="密码"
      :type="showPassword ? 'text' : 'password'"
      name="password"
      autocomplete="current-password"
      :value="password"
      @input="onPasswordInput"
      class="w-full"
      required
    >
      <LockKeyhole slot="leading-icon" :size="20" aria-hidden="true" />
      <button slot="trailing-icon" type="button" class="access-visibility" :aria-label="showPassword ? '隐藏密码' : '显示密码'" @click="showPassword = !showPassword">
        <component :is="showPassword ? EyeOff : Eye" :size="19" aria-hidden="true" />
      </button>
    </md-outlined-text-field>

    <div class="access-mode-actions">
      <md-text-button type="button" :disabled="loading" @click="switchMode">
        {{ loginMode === 'password' ? '使用邮件免密登录' : '改用密码登录' }}
      </md-text-button>

      <md-text-button v-if="loginMode === 'password'" type="button" :disabled="loading" @click="emit('switch-tab', 'forget')">
        忘记密码？
      </md-text-button>
    </div>

    <md-filled-button type="submit" class="access-submit" :disabled="loading">
      <md-circular-progress v-if="loading" indeterminate slot="icon" style="--md-circular-progress-size: 20px;"></md-circular-progress>
      <span>{{ loading ? '请稍候…' : loginMode === 'password' ? '登录' : '发送登录链接' }}</span>
    </md-filled-button>
  </form>
</template>
