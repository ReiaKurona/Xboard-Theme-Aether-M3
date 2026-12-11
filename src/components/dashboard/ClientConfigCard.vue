<script setup lang="ts">
import { ref, computed } from 'vue'
import { useUserStore } from '../../stores/user'
import { useConfigStore } from '../../stores/config'
import '@material/web/dialog/dialog.js'
import '@material/web/button/filled-button.js'
import '@material/web/button/text-button.js'

const userStore = useUserStore()
const configStore = useConfigStore()
const isQrModalOpen = ref(false)
const copied = ref(false)
const qrImage = ref('')
const qrError = ref('')

const subscribeUrl = computed(() => userStore.subscribeInfo?.subscribe_url || '')
const siteTitle = computed(() => configStore.siteTitle)

const openQr = async () => {
  const url = subscribeUrl.value
  if (!url) return
  qrImage.value = ''
  qrError.value = ''
  isQrModalOpen.value = true
  try {
    const { toDataURL } = await import('qrcode')
    qrImage.value = await toDataURL(url, { width: 240 })
  } catch {
    qrError.value = '暂时无法生成二维码，可以直接复制配置链接。'
  }
}

// 复制纯链接
const copyUrl = async () => {
  if (!subscribeUrl.value) return
  await navigator.clipboard.writeText(subscribeUrl.value)
  copied.value = true
  setTimeout(() => (copied.value = false), 2000)
}

// 🌟 覆盖全主流现代客户端 Scheme 协议拉起
const importClient = (client: string) => {
  const url = subscribeUrl.value
  if (!url) return
  const title = encodeURIComponent(siteTitle.value)
  const encodedUrl = encodeURIComponent(url)
  let targetLink = ''

  switch (client) {
    case 'shadowrocket':
      targetLink = `shadowrocket://add/sub://${btoa(url)}?title=${title}`
      break
    case 'singbox':
      targetLink = `sing-box://import-remote-profile?url=${encodedUrl}#${title}`
      break
    case 'surge':
      targetLink = `surge:///install-config?url=${encodedUrl}`
      break
    case 'quantumultx':
      targetLink = `quantumult-x:///add-resource?remote-resource=${encodeURIComponent(JSON.stringify({ server_remote: [`${url}, tag=${siteTitle.value}`] }))}`
      break
    case 'surfboard':
      targetLink = `surfboard:///install-config?url=${encodedUrl}`
      break
  }

  if (targetLink) {
    window.location.href = targetLink
  }
}

// 客户端列表配置 (图 3 专属胶囊色系)
const clientList = [
  { id: 'copy', label: '复制配置链接', icon: 'content_copy', bg: 'bg-emerald-600 hover:bg-emerald-500 text-white', action: copyUrl },
  { id: 'qr', label: '二维码', icon: 'qr_code', bg: 'bg-cyan-600 hover:bg-cyan-500 text-white', action: openQr },
  { id: 'shadowrocket', label: 'Shadowrocket', icon: 'rocket_launch', bg: 'bg-blue-700 hover:bg-blue-600 text-white', desc: '小火箭一键导入', action: () => importClient('shadowrocket') },
  { id: 'singbox', label: 'Sing-box', icon: 'deployed_code', bg: 'bg-amber-600 hover:bg-amber-500 text-white', desc: '通用配置一键拉取', action: () => importClient('singbox') },
  { id: 'surge', label: 'Surge', icon: 'graphic_eq', bg: 'bg-indigo-700 hover:bg-indigo-600 text-white', action: () => importClient('surge') },
  { id: 'quantumultx', label: 'Quantumult X', icon: 'all_inclusive', bg: 'bg-purple-800 hover:bg-purple-700 text-white', action: () => importClient('quantumultx') },
  { id: 'surfboard', label: 'Surfboard', icon: 'surfing', bg: 'bg-orange-800 hover:bg-orange-700 text-white', action: () => importClient('surfboard') }
]
</script>

<!-- eslint-disable vue/no-deprecated-slot-attribute -->
<template>
  <div class="m3-surface h-full p-6 sm:p-7 rounded-[32px] bg-[var(--md-sys-color-surface-container)] shadow-sm flex flex-col justify-between select-none">
    <div>
      <h3 class="m3-card-title mt-0.5 mb-2">客户端 App</h3>
      <p class="text-xs opacity-60 mb-5 leading-normal">
        {{ subscribeUrl ? '选择已安装的客户端导入配置，也可以复制链接或扫码。' : '套餐生效后即可获取配置链接。' }}
      </p>

      <!-- 🌟 对齐图 3：现代多客户端快捷胶囊阵列 -->
      <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 mb-4">
        <button
          v-for="c in clientList"
          :key="c.id"
          :disabled="!subscribeUrl"
          @click="c.action"
          class="py-2.5 px-3 rounded-full text-xs font-bold transition-all active:scale-95 flex items-center justify-center gap-1.5 shadow-sm cursor-pointer disabled:cursor-default disabled:opacity-40"
          :class="c.bg"
        >
          <span class="material-symbols-outlined text-sm shrink-0">{{ c.icon }}</span>
          <span class="truncate">{{ c.id === 'copy' && copied ? '已复制' : c.label }}</span>
        </button>
      </div>
    </div>

    <!-- 底部状态概览 (去除白线) -->
    <div class="pt-4 border-t border-black/5 dark:border-white/5 flex justify-between items-center text-xs opacity-60">
      <RouterLink to="/servers" class="underline">查看服务器状态</RouterLink>
      <span>设备限制：{{ userStore.subscribeInfo?.device_limit || '不限' }} 台</span>
    </div>

    <!-- 🌟 原生 MD3 扫码订阅二维码弹窗 -->
    <md-dialog :open="isQrModalOpen" @closed="isQrModalOpen = false" class="md3-qr-dialog max-w-sm w-full">
      <div slot="headline" class="font-black text-lg flex items-center gap-2 text-[var(--md-sys-color-on-surface)]">
        <span class="material-symbols-outlined text-cyan-500">qr_code_2</span>
        扫码快速导入
      </div>
      <div slot="content" class="flex flex-col items-center justify-center py-3 gap-3 text-xs text-[var(--md-sys-color-on-surface)]">
        <div v-if="qrImage" class="p-4 rounded-3xl bg-white shadow-md">
          <img
            :src="qrImage"
            class="w-48 h-48 object-contain"
            alt="配置链接二维码"
          />
        </div>
        <p class="opacity-60 text-center max-w-xs">
          {{ qrError || (qrImage ? '在客户端中选择“扫码添加”导入配置。' : '正在生成二维码…') }}
        </p>
      </div>
      <div slot="actions">
        <md-text-button @click="isQrModalOpen = false">完成</md-text-button>
        <md-filled-button @click="copyUrl">
          <span class="material-symbols-outlined text-sm" slot="icon">content_copy</span>
          {{ copied ? '已复制' : '复制链接' }}
        </md-filled-button>
      </div>
    </md-dialog>
  </div>
</template>

<style scoped>
.md3-qr-dialog {
  --md-dialog-container-color: var(--md-sys-color-surface-container-high);
  --md-dialog-headline-color: var(--md-sys-color-on-surface);
  --md-dialog-supporting-text-color: var(--md-sys-color-on-surface);
}
</style>
