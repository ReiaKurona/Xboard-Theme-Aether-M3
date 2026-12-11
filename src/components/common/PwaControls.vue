<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { prepareOfflineConsole } from '../../pwa/cache'

interface InstallPromptEvent extends Event {
  prompt(): Promise<unknown>
}

const isOnline = ref(navigator.onLine)
const isInstalled = ref(window.matchMedia('(display-mode: standalone)').matches ||
  Boolean((navigator as Navigator & { standalone?: boolean }).standalone))
const state = ref<'preparing' | 'ready' | 'unavailable'>('preparing')
const showHelp = ref(false)
let installPrompt: InstallPromptEvent | undefined

function capturePrompt(event: Event) {
  event.preventDefault()
  installPrompt = event as InstallPromptEvent
}

function updateInstalled() {
  installPrompt = undefined
  isInstalled.value = true
}

async function refresh() {
  isOnline.value = navigator.onLine
  if (!isOnline.value) return
  try {
    await prepareOfflineConsole()
    state.value = 'ready'
  } catch {
    state.value = 'unavailable'
  }
}

async function install() {
  if (installPrompt) {
    const prompt = installPrompt
    installPrompt = undefined
    try {
      await prompt.prompt()
    } catch {
      showHelp.value = true
    }
  } else {
    showHelp.value = !showHelp.value
  }
}

onMounted(() => {
  window.addEventListener('beforeinstallprompt', capturePrompt)
  window.addEventListener('appinstalled', updateInstalled)
  window.addEventListener('online', refresh)
  window.addEventListener('offline', refresh)
  void refresh()
})

onUnmounted(() => {
  window.removeEventListener('beforeinstallprompt', capturePrompt)
  window.removeEventListener('appinstalled', updateInstalled)
  window.removeEventListener('online', refresh)
  window.removeEventListener('offline', refresh)
})
</script>

<template>
  <div v-if="state === 'ready' || !isOnline || showHelp" class="mb-4 text-xs">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
      <template v-if="!isOnline">
        <span class="install-status"><span class="material-symbols-outlined" aria-hidden="true">offline_bolt</span>当前离线</span>
        <a v-if="state === 'ready'" href="/?offline=1" class="install-action">打开离线控制台</a>
      </template>
      <template v-else-if="state === 'ready'">
        <span class="install-status"><span class="material-symbols-outlined" aria-hidden="true">offline_pin</span>离线界面已缓存</span>
        <button v-if="!isInstalled" type="button" class="install-action" @click="install">安装控制台 App</button>
      </template>
    </div>
    <p v-if="showHelp" class="mt-2 opacity-70">在浏览器菜单中选择安装应用。iPhone 和 iPad 可在 Safari 的分享菜单中选择“添加到主屏幕”。</p>
  </div>
</template>

<style scoped>
.install-status, .install-action {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-height: 32px;
  border-radius: 999px;
  padding-inline: 10px;
}
.install-status { color: var(--md-sys-color-on-surface-variant); }
.install-status .material-symbols-outlined { font-size: 16px; }
.install-action { color: var(--md-sys-color-on-secondary-container); background: var(--md-sys-color-secondary-container); font-weight: 650; }
.install-action:hover { background: color-mix(in srgb, var(--md-sys-color-primary) 11%, var(--md-sys-color-secondary-container)); }
</style>
