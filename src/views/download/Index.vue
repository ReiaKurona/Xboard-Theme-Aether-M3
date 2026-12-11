<script setup lang="ts">
import { wasmFetch } from '../../api/transport'
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { marked } from 'marked'
import DOMPurify from 'dompurify'
import { formatBytes } from '../../stores/user'
import { importEncryptionKey, decryptApiPayload } from '../../utils/crypto'
import { DOWNLOAD_SESSION_KEY, setDownloadSession } from '../../utils/downloadSession'
import DownloadOverlay from '../../components/download/DownloadOverlay.vue'
import MediaPlayerModal from '../../components/download/MediaPlayerModal.vue'
import DownloadAuthModal from '../../components/download/DownloadAuthModal.vue'
import SwWarningModal from '../../components/download/SwWarningModal.vue'
import '@material/web/button/filled-button.js'
import '@material/web/button/filled-tonal-button.js'
import '@material/web/button/outlined-button.js'
import '@material/web/progress/circular-progress.js'

const settings = (window as any).settings || {}
const baseUrl = computed(() => (settings.download_center_url || '').trim().replace(/\/+$/, ''))

const token = ref(localStorage.getItem(DOWNLOAD_SESSION_KEY) || '')
const isAuthOpen = ref(false)

const resources = ref<any[]>([])
const currentParentId = ref(0)
const pathHistory = ref<{ id: number; name: string }[]>([])
const currentFolderMd = ref('')
const viewMode = ref<'card' | 'list'>('card')
const loading = ref(false)
const fetchError = ref('')

const downloadPhase = ref<'idle' | 'preparing' | 'receiving' | 'decrypting' | 'saving' | 'complete'>('idle')
const downloadBusy = computed(() => downloadPhase.value !== 'idle' && downloadPhase.value !== 'complete')
const downloadOverlayOpen = ref(false)
const downloadStatus = ref('')
const downloadPercent = ref(0)
const totalChunksCount = ref(0)
const downloadedChunksCount = ref(0)
const decryptedChunksCount = ref(0)
let previewObjectUrl: string | undefined
let unmounted = false

// 媒体播放器状态
const mediaModal = ref({ open: false, type: '', url: '', name: '', resource: null as any })

// 🌟 极端情况 SW 告警弹窗状态
const isSwWarningOpen = ref(false)
const pendingPreviewResource = ref<any>(null)
const isSwRegistered = ref(false)

// 注册 Service Worker
const registerServiceWorker = async () => {
  if (!('serviceWorker' in navigator)) {
    isSwRegistered.value = false
    return
  }

  try {
    const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' })
    isSwRegistered.value = true
    console.log('✅ Service Worker 成功挂载全站根域，管辖作用域:', registration.scope)
  } catch (err: any) {
    isSwRegistered.value = false
    console.warn('⚠️ Service Worker 根路径注册失败:', err)
  }
}

const handleSessionExpired = (msg?: string) => {
  setDownloadSession('')
  token.value = ''
  resources.value = []
  currentFolderMd.value = ''
  isAuthOpen.value = true
  fetchError.value = msg || '下载中心凭证已过期，请重新连接'
}

const handleManualLogout = () => {
  setDownloadSession('')
  token.value = ''
  resources.value = []
  currentFolderMd.value = ''
  fetchError.value = ''
  isAuthOpen.value = true
}

const fetchWithAuth = async (endpoint: string, options: RequestInit = {}) => {
  const res = await wasmFetch(`${baseUrl.value}${endpoint}`, {
    ...options,
    headers: {
      ...(options.headers || {}),
      Authorization: `Bearer ${token.value}`
    }
  })

  if (res.status === 401) {
    handleSessionExpired('下载中心会话已过期，请重新输入密码验证')
    throw new Error('会话过期')
  }

  return res
}

const onAuthSuccess = (newToken: string) => {
  setDownloadSession(newToken)
  token.value = newToken
  isAuthOpen.value = false
  fetchError.value = ''
  fetchResources()
}

const fetchResources = async () => {
  if (!token.value) {
    isAuthOpen.value = true
    return
  }

  loading.value = true
  fetchError.value = ''
  try {
    const res = await fetchWithAuth(`/api/admin/resources?parentId=${currentParentId.value}`)
    const data = await res.json()
    if (data.success) {
      resources.value = data.resources || []
      currentFolderMd.value = data.folder_md || ''
    } else {
      throw new Error(data.message || '获取资源失败')
    }
  } catch (err: any) {
    if (err.message !== '会话过期') {
      fetchError.value = err.message || '无法连接到下载服务'
    }
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  if (!baseUrl.value) return
  registerServiceWorker()
  fetchResources()
})

const enterFolder = (id: number, name: string) => {
  pathHistory.value.push({ id, name })
  currentParentId.value = id
  fetchResources()
}

const navigateTo = (id: number, _name: string, index: number = -1) => {
  currentParentId.value = id
  pathHistory.value = index === -1 ? [] : pathHistory.value.slice(0, index + 1)
  fetchResources()
}

const folders = computed(() => resources.value.filter((r) => r.type === 'folder'))
const filesByTag = computed(() => {
  const groups: Record<string, any[]> = {}
  const files = resources.value.filter((r) => r.type === 'file')
  files.forEach((res) => {
    const tags = res.tags ? res.tags.split(',').map((t: string) => t.trim()).filter(Boolean) : []
    if (tags.length === 0) tags.push('未分类资源')
    tags.forEach((tag: string) => {
      if (!groups[tag]) groups[tag] = []
      groups[tag].push(res)
    })
  })
  return groups
})

const isMedia = (name: string) => /\.(mp4|mkv|webm|mp3|wav|flac|aac|ogg|jpg|jpeg|png|gif|webp|opus)$/i.test(name)
const getMediaType = (name: string) => {
  if (/\.(mp4|mkv|webm)$/i.test(name)) return 'video'
  if (/\.(mp3|wav|flac|aac|ogg|opus)$/i.test(name)) return 'audio'
  return 'image'
}
const getMediaIcon = (name: string) => {
  if (/\.(mp4|mkv|webm)$/i.test(name)) return 'movie'
  if (/\.(mp3|wav|flac|aac|ogg|opus)$/i.test(name)) return 'audio_file'
  if (/\.(jpg|jpeg|png|gif|webp)$/i.test(name)) return 'image'
  if (/\.(zip|7z|rar|gz|tar)$/i.test(name)) return 'folder_zip'
  if (/\.(apk|exe|dmg|msi)$/i.test(name)) return 'apps'
  return 'description'
}

const executeDownloadPipeline = async (resource: any, isPreview: boolean = false) => {
  if (downloadBusy.value) return

  downloadPhase.value = 'preparing'
  downloadOverlayOpen.value = false
  const abort = new AbortController()
  let writable: FileSystemWritableFileStream | undefined
  let workers: Promise<void>[] = []
  try {
    const res = await fetchWithAuth(`/api/resources/${resource.id}/download`, { signal: abort.signal })
    const rawData = await res.json()
    const data = rawData.e2ee ? await decryptApiPayload(rawData, token.value) : rawData

    if (!data.success) throw new Error(data.message)
    if (data.isLink || !data.is_encrypted) {
      const url = data.downloadUrl || data.downloadUrls?.[0]
      if (!url) throw new Error('未获取到下载地址')
      if (isPreview) openPreview(resource, url)
      else window.open(url, '_blank', 'noopener,noreferrer')
      return
    }

    const pickFile = (window as Window & {
      showSaveFilePicker?: (options: { suggestedName: string }) => Promise<FileSystemFileHandle>
    }).showSaveFilePicker
    if (!isPreview && pickFile) {
      try {
        const fileHandle = await pickFile.call(window, { suggestedName: data.file_name || resource.name })
        writable = await fileHandle.createWritable()
      } catch (error) {
        if (error instanceof Error && error.name === 'AbortError') return
      }
    }

    const urls = data.downloadUrls
    if (!Array.isArray(urls) || urls.length === 0 || urls.some(url => typeof url !== 'string' || !url)) {
      throw new Error('下载清单缺少文件分块')
    }
    const declaredChunks = Number(data.total_chunks)
    if (declaredChunks > 0 && declaredChunks !== urls.length) throw new Error('下载清单的分块数量不一致')
    const chunkCount = urls.length
    const chunkSize = 10 * 1024 * 1024
    const fileBytes = Number(resource.file_size)
    const totalEncryptedBytes = Number.isFinite(fileBytes) && fileBytes > 0 ? fileBytes + chunkCount * 28 : 0
    const key = await importEncryptionKey(data.encrypt_key)
    const fallbackChunks: ArrayBuffer[] = writable ? [] : new Array(chunkCount)
    const concurrency = Math.min(6, navigator.hardwareConcurrency || 4, chunkCount)
    let receivedBytes = 0
    let nextChunkIndex = 0

    downloadPercent.value = 0
    downloadedChunksCount.value = 0
    decryptedChunksCount.value = 0
    totalChunksCount.value = chunkCount
    downloadStatus.value = isPreview ? '正在下载并解密预览' : '正在下载并解密'
    downloadPhase.value = 'receiving'
    downloadOverlayOpen.value = true

    const downloadWorker = async () => {
      while (nextChunkIndex < chunkCount && !abort.signal.aborted) {
        const i = nextChunkIndex++
        const chunkRes = await wasmFetch(urls[i], {
          referrerPolicy: 'no-referrer',
          cache: 'no-store',
          signal: abort.signal,
        })
        if (!chunkRes.ok || !chunkRes.body) throw new Error(`分块 ${i + 1} 下载失败（HTTP ${chunkRes.status}）`)
        const reader = chunkRes.body.getReader()
        const chunks: Uint8Array[] = []
        let loaded = 0

        while (true) {
          const { done, value } = await reader.read()
          if (done) break
          chunks.push(value)
          loaded += value.length
          receivedBytes += value.length
          if (totalEncryptedBytes) {
            downloadPercent.value = Math.max(downloadPercent.value, Math.min(94, Math.floor(receivedBytes / totalEncryptedBytes * 94)))
          }
        }
        if (loaded < 28) throw new Error(`分块 ${i + 1} 内容不完整`)
        downloadedChunksCount.value++
        if (downloadedChunksCount.value === chunkCount) {
          downloadPhase.value = 'decrypting'
          downloadStatus.value = '正在解密文件'
        } else {
          downloadPercent.value = Math.max(downloadPercent.value, Math.floor(downloadedChunksCount.value / chunkCount * 94))
        }

        const combinedBuffer = new Uint8Array(loaded)
        let offsetArr = 0
        for (const c of chunks) {
          combinedBuffer.set(c, offsetArr)
          offsetArr += c.length
        }
        const iv = combinedBuffer.slice(0, 12)
        const cipherBuffer = combinedBuffer.slice(12)
        const decryptedBuffer = await window.crypto.subtle.decrypt({ name: 'AES-GCM', iv }, key, cipherBuffer)
        abort.signal.throwIfAborted()
        decryptedChunksCount.value++
        if (decryptedChunksCount.value === chunkCount) {
          downloadPhase.value = 'saving'
          downloadStatus.value = isPreview ? '正在打开预览' : writable ? '正在写入文件' : '正在准备保存'
        }

        if (writable) {
          await writable.write({ type: 'write', position: i * chunkSize, data: decryptedBuffer })
        } else {
          fallbackChunks[i] = decryptedBuffer
        }
      }
    }

    workers = Array.from({ length: concurrency }, downloadWorker)
    await Promise.all(workers)

    if (writable) {
      await writable.close()
      writable = undefined
      downloadStatus.value = '文件已保存'
    } else {
      const mimeType = isPreview ? 'video/mp4' : 'application/octet-stream'
      const finalBlob = new Blob(fallbackChunks, { type: mimeType })
      const url = URL.createObjectURL(finalBlob)
      if (isPreview) {
        openPreview(resource, url)
        return
      }
      const link = document.createElement('a')
      link.href = url
      link.download = data.file_name || resource.name
      document.body.append(link)
      link.click()
      link.remove()
      window.setTimeout(() => URL.revokeObjectURL(url), 60000)
      downloadStatus.value = '已交给浏览器下载'
    }
    downloadPercent.value = 100
    downloadPhase.value = 'complete'
  } catch (error) {
    abort.abort()
    if (writable) await writable.abort().catch(() => {})
    await Promise.allSettled(workers)
    downloadOverlayOpen.value = false
    const message = error instanceof Error ? error.message : '下载失败，请重试'
    if (message !== '会话过期') alert(message)
  } finally {
    if (downloadPhase.value !== 'complete') {
      downloadPhase.value = 'idle'
      downloadOverlayOpen.value = false
    }
  }
}

function openPreview(resource: any, url: string) {
  if (unmounted) {
    if (url.startsWith('blob:')) URL.revokeObjectURL(url)
    return
  }
  if (previewObjectUrl) URL.revokeObjectURL(previewObjectUrl)
  previewObjectUrl = url.startsWith('blob:') ? url : undefined
  mediaModal.value = { open: true, type: getMediaType(resource.name), url, name: resource.name, resource }
}

function closePreview() {
  mediaModal.value.open = false
  if (previewObjectUrl) URL.revokeObjectURL(previewObjectUrl)
  previewObjectUrl = undefined
}

onUnmounted(() => {
  unmounted = true
  closePreview()
})

// 🌟 串流媒体预览调度：带 SW 失败弹窗与内存自愈降级
const handleMediaPreview = async (resource: any) => {
  try {
    const res = await fetchWithAuth(`/api/resources/${resource.id}/download`)
    const rawData = await res.json()
    const data = rawData.e2ee ? await decryptApiPayload(rawData, token.value) : rawData

    if (!data.success) throw new Error(data.message)

    if (data.isLink || !data.is_encrypted) {
      openPreview(resource, data.downloadUrl || data.downloadUrls[0])
      return
    }

    // 检查 Service Worker 是否就绪可用
    // 异步确认 Service Worker 控制器完全就绪
    let sw = navigator.serviceWorker?.controller
    if (!sw && 'serviceWorker' in navigator) {
      try {
        const reg = (await Promise.race([
          navigator.serviceWorker.ready,
          new Promise((_, reject) => setTimeout(() => reject('timeout'), 1200))
        ])) as ServiceWorkerRegistration
        sw = navigator.serviceWorker.controller || reg?.active || null
      } catch {}
    }

    if (!sw) {
      // 只有在彻底不可用时才弹窗提示并准备内存降级
      pendingPreviewResource.value = resource
      isSwWarningOpen.value = true
      return
    }

    const streamId = `vid_${Date.now()}`
    const manifest = {
      file_size: resource.file_size,
      chunk_size: 10 * 1024 * 1024,
      urls: data.downloadUrls,
      encrypt_key: data.encrypt_key,
      mime_type: 'video/mp4'
    }

    const channel = new MessageChannel()
    channel.port1.onmessage = (event) => {
      if (event.data.success) {
        // 🌟 虚拟流地址直接对齐全站根作用域
        openPreview(resource, `/e2ee-stream/${streamId}`)
      }
    }
    sw.postMessage({ type: 'REGISTER_STREAM', id: streamId, manifest }, [channel.port2])
  } catch (e: any) {
    if (e.message !== '会话过期') {
      alert(e.message || '预览调度异常')
    }
  }
}

// 弹窗中选择继续播放：直接走内存解密模式
const handleContinueMemoryPlay = () => {
  isSwWarningOpen.value = false
  if (pendingPreviewResource.value) {
    executeDownloadPipeline(pendingPreviewResource.value, true)
  }
}

// 弹窗中选择直接下载
const handleDirectDownloadFromWarning = () => {
  isSwWarningOpen.value = false
  if (pendingPreviewResource.value) {
    executeDownloadPipeline(pendingPreviewResource.value, false)
  }
}

const renderedFolderMd = computed(() => {
  if (!currentFolderMd.value) return ''
  return DOMPurify.sanitize(marked.parse(currentFolderMd.value) as string)
})
</script>

<!-- eslint-disable vue/no-deprecated-slot-attribute -->
<template>
  <p v-if="!baseUrl" class="m3-surface p-8 rounded-[32px] bg-[var(--md-sys-color-surface-container)]">
    客户端下载暂未开放。
  </p>
  <div v-else class="download-page flex flex-col gap-6 w-full max-w-7xl mx-auto">
    <!-- 面包屑导航与工具条 -->
    <div class="download-stage" :class="{ 'download-stage--root': pathHistory.length === 0 }">
      <div class="download-path flex items-center gap-1.5 overflow-x-auto scrollbar-none text-xs font-bold">
        <button
          @click="navigateTo(0, '首页')"
          class="download-root flex items-center gap-2 px-3 py-1.5 rounded-full cursor-pointer"
        >
          <span class="material-symbols-outlined text-base">home</span>
          <span>根目录</span>
        </button>

        <template v-for="(nav, index) in pathHistory" :key="index">
          <span class="opacity-40">/</span>
          <button
            @click="navigateTo(nav.id, nav.name, index)"
            class="px-3 py-1.5 rounded-full bg-[var(--md-sys-color-surface-container-high)] hover:opacity-100 opacity-80 cursor-pointer truncate max-w-[120px]"
          >
            {{ nav.name }}
          </button>
        </template>
      </div>

      <div class="download-tools flex items-center gap-2.5">
        <button
          v-if="downloadBusy && downloadPhase !== 'preparing' && !downloadOverlayOpen"
          type="button"
          class="rounded-full px-3 py-1.5 text-xs font-bold bg-[var(--md-sys-color-primary-container)] text-[var(--md-sys-color-on-primary-container)]"
          @click="downloadOverlayOpen = true"
        >
          下载进度
        </button>
        <button
          v-if="token"
          @click="handleManualLogout"
          class="px-3 py-1.5 rounded-full text-xs font-bold text-red-500 bg-red-500/10 hover:bg-red-500/20 active:scale-95 transition-all flex items-center gap-1 cursor-pointer"
          title="注销当前下载中心凭证并重新验证"
        >
          <span class="material-symbols-outlined text-sm">lock_reset</span>
          <span>重置/注销凭证</span>
        </button>
        <button
          v-else
          @click="isAuthOpen = true"
          class="px-3.5 py-1.5 rounded-full text-xs font-bold text-[var(--md-sys-color-on-primary)] bg-[var(--md-sys-color-primary)] active:scale-95 transition-all flex items-center gap-1 cursor-pointer shadow-sm"
        >
          <span class="material-symbols-outlined text-sm">vpn_key</span>
          <span>连接凭证</span>
        </button>

        <div class="download-segments flex">
          <button
            @click="viewMode = 'card'"
            class="w-8 h-8 rounded-full flex items-center justify-center transition-all cursor-pointer"
            :class="viewMode === 'card' ? 'bg-[var(--md-sys-color-primary)] text-[var(--md-sys-color-on-primary)] shadow' : 'opacity-60'"
          >
            <span class="material-symbols-outlined text-lg">grid_view</span>
          </button>
          <button
            @click="viewMode = 'list'"
            class="w-8 h-8 rounded-full flex items-center justify-center transition-all cursor-pointer"
            :class="viewMode === 'list' ? 'bg-[var(--md-sys-color-primary)] text-[var(--md-sys-color-on-primary)] shadow' : 'opacity-60'"
          >
            <span class="material-symbols-outlined text-lg">view_list</span>
          </button>
        </div>
      </div>
    </div>

    <!-- 目录 Markdown 描述卡片 -->
    <div
      v-if="renderedFolderMd"
      class="m3-surface download-description p-6 md:p-8 rounded-[32px] bg-[var(--md-sys-color-surface-container)] border border-black/5 dark:border-transparent text-sm leading-relaxed prose dark:prose-invert max-w-none"
      v-html="renderedFolderMd"
    ></div>

    <div v-if="loading && resources.length === 0" class="py-24 flex justify-center">
      <md-circular-progress indeterminate></md-circular-progress>
    </div>

    <div
      v-else-if="!token || fetchError"
      class="m3-surface p-8 md:p-14 rounded-[32px] bg-[var(--md-sys-color-surface-container)] border border-black/5 dark:border-transparent flex flex-col items-center justify-center text-center gap-3 shadow-sm"
    >
      <div class="w-16 h-16 rounded-full bg-amber-500/15 text-amber-500 flex items-center justify-center mb-1">
        <span class="material-symbols-outlined text-3xl">lock_clock</span>
      </div>
      <h3 class="m3-card-title">下载中心会话未连接或已过期</h3>
      <p class="text-xs opacity-60 max-w-sm leading-relaxed">
        {{ fetchError || '由于安全策略，下载中心会话已超时失效。请重新连接以派发端到端解密材料。' }}
      </p>

      <md-filled-button @click="isAuthOpen = true" class="mt-2">
        <span class="material-symbols-outlined text-sm" slot="icon">vpn_key</span>
        重新连接下载中心
      </md-filled-button>
    </div>

    <div v-else-if="resources.length === 0" class="py-20 flex flex-col items-center justify-center opacity-40 text-sm gap-2">
      <span class="material-symbols-outlined text-5xl">folder_off</span>
      <span>此目录下暂无任何资源文件</span>
    </div>

    <div v-else class="flex flex-col gap-8">
      <!-- 文件夹集合 -->
      <div v-if="folders.length > 0" class="flex flex-col gap-3">
        <span class="download-section-label text-xs font-black tracking-wider uppercase text-[var(--md-sys-color-primary)] flex items-center gap-1.5 px-1">
          <span class="material-symbols-outlined text-base">folder</span>
          目录集合 ({{ folders.length }})
        </span>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
          <div
            v-for="f in folders"
            :key="f.id"
            @click="enterFolder(f.id, f.name)"
            class="m3-surface p-4 rounded-3xl bg-[var(--md-sys-color-surface-container)] hover:bg-[var(--md-sys-color-surface-container-high)] cursor-pointer transition-all active:scale-[0.98] shadow-sm flex items-center justify-between group"
          >
            <div class="flex items-center gap-3 truncate mr-2">
              <div class="w-10 h-10 rounded-2xl bg-[var(--md-sys-color-primary-container)] text-[var(--md-sys-color-on-primary-container)] flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined text-2xl">folder</span>
              </div>
              <span class="font-extrabold text-sm truncate text-[var(--md-sys-color-on-surface)]">{{ f.name }}</span>
            </div>
            <span class="material-symbols-outlined text-lg opacity-40 group-hover:opacity-100 group-hover:translate-x-1 transition-all">
              arrow_forward_ios
            </span>
          </div>
        </div>
      </div>

      <!-- 文件集合 (按标签分组) -->
      <div v-for="(files, tag) in filesByTag" :key="tag" class="flex flex-col gap-3">
        <span class="download-section-label text-xs font-black tracking-wider uppercase text-[var(--md-sys-color-primary)] flex items-center gap-1.5 px-1">
          <span class="material-symbols-outlined text-base">sell</span>
          {{ tag }} ({{ files.length }})
        </span>

        <div
          class="gap-4"
          :class="viewMode === 'card' ? 'grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4' : 'm3-list flex flex-col'"
        >
          <div
            v-for="res in files"
            :key="res.id"
            class="m3-surface download-file p-5 rounded-3xl bg-[var(--md-sys-color-surface-container)] hover:bg-[var(--md-sys-color-surface-container-high)] transition-all shadow-sm flex justify-between gap-4"
            :class="viewMode === 'card' ? 'flex-col' : 'flex-row items-center'"
          >
            <div class="flex items-start gap-3.5 truncate">
              <div class="download-file-icon w-11 h-11 rounded-2xl bg-[var(--md-sys-color-surface-container-highest)] text-[var(--md-sys-color-primary)] flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined text-2xl">{{ getMediaIcon(res.name) }}</span>
              </div>

              <div class="flex flex-col truncate">
                <h4 class="download-file-name font-bold text-sm truncate text-[var(--md-sys-color-on-surface)]" :title="res.name">{{ res.name }}</h4>
                <div class="flex items-center gap-2 mt-1">
                  <span v-if="res.is_encrypted" class="px-2 py-0.2 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-500 flex items-center gap-1">
                    <span class="material-symbols-outlined text-xs">lock</span> E2EE 加密
                  </span>
                  <span class="text-[11px] opacity-50 font-mono">{{ formatBytes(res.file_size) }}</span>
                </div>
              </div>
            </div>

            <div class="download-file-actions flex items-center gap-2 shrink-0 self-end sm:self-auto">
              <button
                v-if="isMedia(res.name)"
                @click="handleMediaPreview(res)"
                class="px-3.5 py-1.5 rounded-full text-xs font-bold text-[var(--md-sys-color-primary)] bg-[var(--md-sys-color-primary-container)] hover:opacity-90 active:scale-95 transition-all flex items-center gap-1 cursor-pointer"
              >
                <span class="material-symbols-outlined text-sm">play_circle</span>
                <span>在线预览</span>
              </button>

              <button
                :disabled="downloadBusy"
                @click="executeDownloadPipeline(res, false)"
                class="px-3.5 py-1.5 rounded-full text-xs font-bold text-[var(--md-sys-color-on-primary)] bg-[var(--md-sys-color-primary)] hover:opacity-90 active:scale-95 transition-all flex items-center gap-1 cursor-pointer shadow-sm"
              >
                <span class="material-symbols-outlined text-sm">download</span>
                <span>安全下载</span>
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- 并发分块下载进度 Overlay -->
    <DownloadOverlay
      v-if="downloadOverlayOpen"
      :indeterminate="downloadPhase === 'decrypting' || downloadPhase === 'saving'"
      :complete="downloadPhase === 'complete'"
      :status="downloadStatus"
      :percent="downloadPercent"
      :downloaded-chunks="downloadedChunksCount"
      :decrypted-chunks="decryptedChunksCount"
      :total-chunks="totalChunksCount"
      @close="downloadOverlayOpen = false"
    />

    <!-- 挂载媒体播放器 Modal -->
    <MediaPlayerModal
      v-if="mediaModal.open"
      :type="mediaModal.type"
      :url="mediaModal.url"
      :resource="mediaModal.resource"
      :base-url="baseUrl"
      :current-folder-resources="resources"
      @close="closePreview"
      @download="executeDownloadPipeline(mediaModal.resource, false)"
    />

    <!-- 下载中心登录授权弹窗 -->
    <DownloadAuthModal
      :open="isAuthOpen"
      :base-url="baseUrl"
      @close="isAuthOpen = false"
      @authenticated="onAuthSuccess"
    />

    <!-- 🌟 挂载极端情况 SW 无法注册降级提醒弹窗 -->
    <SwWarningModal
      :open="isSwWarningOpen"
      @close="isSwWarningOpen = false"
      @continue="handleContinueMemoryPlay"
      @download="handleDirectDownloadFromWarning"
    />
  </div>
</template>

<style scoped>
.download-stage {
  position: relative;
  isolation: isolate;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  min-width: 0;
  padding: 12px;
  border-radius: var(--page-radius);
  background: var(--md-sys-color-surface-container);
}

.download-stage--root {
  display: grid;
  align-content: center;
  justify-content: start;
  gap: clamp(16px, 3vw, 34px);
  min-height: clamp(220px, 42vw, 420px);
  padding: clamp(20px, 5vw, 64px);
  border-radius: var(--page-radius) var(--page-radius) 16px 16px;
  background: var(--md-sys-color-primary-container);
  color: var(--md-sys-color-on-primary-container);
  overflow: clip;
}

.download-stage--root::before,
.download-stage--root::after {
  content: '';
  position: absolute;
  z-index: -1;
  pointer-events: none;
  inset: 50% 9% auto auto;
  width: min(28vw, 260px);
  aspect-ratio: 1;
  border-radius: 46% 54% 48% 52%;
  translate: 0 -50%;
  background: var(--md-sys-color-primary);
  clip-path: var(--m3-flower);
  rotate: -12deg;
}

.download-stage--root::before {
  inset-inline-end: 5%;
  background: var(--md-sys-color-secondary-container);
  clip-path: none;
  border-radius: 60% 40% 52% 48%;
  rotate: 25deg;
}

.download-path {
  min-width: 0;
  max-width: 100%;
  overflow-y: hidden;
  scrollbar-width: none;
}
.download-stage--root .download-path { overflow: visible; }

.download-path > button {
  flex-shrink: 0;
  min-height: 40px;
  background: var(--md-sys-color-surface-container-highest);
  color: var(--md-sys-color-on-surface);
}

.download-stage--root .download-root {
  justify-content: start;
  gap: .22em;
  max-width: 100%;
  padding: 0;
  background: transparent;
  color: inherit;
  font: 820 clamp(2.5rem, 6vw, 6.25rem)/1.08 var(--md-ref-typeface-brand);
  letter-spacing: -.035em;
}

.download-stage--root .download-root .material-symbols-outlined {
  order: 1;
  padding: .4em;
  border-radius: 50%;
  color: var(--md-sys-color-on-primary);
  background: var(--md-sys-color-primary);
  font-size: .36em;
}
.download-stage--root .download-root::after {
  position: absolute;
  inset: 50% calc(9% + min(14vw, 130px)) auto auto;
  width: min(10vw, 92px);
  aspect-ratio: 1;
  translate: 50% -50%;
  pointer-events: none;
  background: var(--md-sys-color-on-primary);
  clip-path: polygon(43% 8%, 57% 8%, 57% 48%, 74% 31%, 84% 41%, 50% 76%, 16% 41%, 26% 31%, 43% 48%, 43% 8%,
    15% 8%, 15% 84%, 85% 84%, 85% 95%, 15% 95%, 15% 8%);
  content: '';
}

.download-tools { flex-wrap: wrap; min-width: 0; }
.download-tools > button, .download-file-actions > button {
  min-height: 44px;
  padding-inline: 14px;
  transition: background-color .19s, border-radius .31s var(--md-motion-press);
}
.download-tools > button:active, .download-file-actions > button:active { border-radius: 14px; }
.download-tools > button:first-child:not([title]) { box-shadow: none; }
.download-tools > button[title] {
  background: var(--md-sys-color-error-container);
  color: var(--md-sys-color-on-error-container);
}

.download-segments {
  padding: 2px;
  gap: 2px;
  border-radius: 26px;
  background: var(--md-sys-color-surface-container);
}
.download-segments > button { width: 44px; height: 44px; opacity: 1; }
.download-segments > button:first-child:not([class*='shadow']) { border-radius: 24px 8px 8px 24px; }
.download-segments > button:last-child:not([class*='shadow']) { border-radius: 8px 24px 24px 8px; }

.download-description { background: var(--md-sys-color-tertiary-container); color: var(--md-sys-color-on-tertiary-container); }
.download-description :deep(:is(h1, h2, h3, a, strong, code)) { color: inherit; }
.download-description :deep(:is(h1, h2)) { letter-spacing: -.035em; }

.download-section-label {
  font: 710 var(--m3-title-size)/1.2 var(--md-ref-typeface-brand);
  letter-spacing: -.02em;
  text-transform: none;
}

.download-file { min-width: 0; }
.download-file-name { font-size: .95rem; line-height: 1.25; }
.download-file-icon {
  border-radius: 16px 16px 16px 7px;
  background: var(--md-sys-color-tertiary-container);
  color: var(--md-sys-color-on-tertiary-container);
}
.download-file-actions { flex-wrap: wrap; }
.download-file-actions > button:disabled { opacity: .46; }

@media (max-width: 680px) {
  .download-stage--root {
    min-height: 190px;
    padding-block: 34px;
  }
  .download-stage--root::before, .download-stage--root::after {
    inset-block-start: 39%;
    inset-inline-end: 4%;
    width: 27vw;
    opacity: .68;
  }
  .download-stage--root::before { inset-inline-end: 1%; }
  .download-stage--root .download-root::after {
    inset-block-start: 39%;
    inset-inline-end: calc(4% + 13.5vw);
    opacity: .85;
  }
  .download-file:is(.flex-row) { flex-wrap: wrap; }
}

@media (prefers-reduced-motion: reduce) {
  .download-tools > button, .download-file-actions > button { transition: none; }
}
</style>
