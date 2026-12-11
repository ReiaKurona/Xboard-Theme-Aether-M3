<script setup lang="ts">
import { wasmFetch } from '../../api/transport'
import { ref, computed, onMounted, onBeforeUnmount, watch, nextTick } from 'vue'
import { importEncryptionKey, decryptApiPayload } from '../../utils/crypto'
import { DOWNLOAD_SESSION_CHANGE, DOWNLOAD_SESSION_KEY } from '../../utils/downloadSession'

defineProps<{
  currentTitle: string
  isHome: boolean
  isDark: boolean
}>()

const isExpanded = ref(false)
const expandedView = ref<'player' | 'lyrics' | 'playlist'>('player')
const detailsId = 'music-island-controls'
const playMode = ref<'random' | 'sequential' | 'loop'>('random')
const isAutoplayBlocked = ref(false)

export interface LyricLine {
  time: number
  text: string
}

export interface MusicTrack {
  id: number
  name: string
  title: string
  artist: string
  resource: any
  coverUrl: string
  lyrics: LyricLine[]
}

const playlist = ref<MusicTrack[]>([])
const currentIndex = ref(0)
const isPlaying = ref(false)
const currentTime = ref(0)
const duration = ref(0)
const isLoadingMusic = ref(false)
const musicError = ref('')
const isDeciphering = ref(false)
const isScraping = ref(false)
const currentLoadedTrackId = ref<number | null>(null)
const downloadCenterUrl = ((window as any).settings?.download_center_url || '').trim().replace(/\/+$/, '')
const downloadToken = ref(localStorage.getItem(DOWNLOAD_SESSION_KEY) || '')

const lyricsScrollRef = ref<HTMLDivElement | null>(null)

const useMemoryFallback = ref(sessionStorage.getItem('music_stream_fallback') === 'true')
const audioElement = ref<HTMLAudioElement | null>(null)
const islandRoot = ref<HTMLElement | null>(null)
const domeCanvas = ref<HTMLCanvasElement | null>(null)
const expandButton = ref<HTMLButtonElement | null>(null)
const collapseButton = ref<HTMLButtonElement | null>(null)
const expansion = ref(0)
const viewportOffset = ref(0)
const motionPreference = window.matchMedia('(prefers-reduced-motion: reduce)')
const failedCover = ref('')

let audioCtx: AudioContext | null = null
let analyser: AnalyserNode | null = null
let meterFrame = 0
let springFrame = 0
let springVelocity = 0
let lastSpringFrame = 0
let longPress: ReturnType<typeof setTimeout> | undefined
let musicScan: AbortController | undefined
let playback: AbortController | undefined
let preparedAudio: string | undefined
let viewportObserver: ResizeObserver | undefined

const currentTrack = computed(() => playlist.value[currentIndex.value] || null)
const playerAvailable = Boolean(downloadCenterUrl)
const playerStatus = computed(() => {
  if (isLoadingMusic.value) return '正在读取播放列表…'
  if (isDeciphering.value) return '正在准备音频…'
  if (musicError.value) return musicError.value
  if (!downloadToken.value) return '连接下载中心后即可播放音乐'
  if (!currentTrack.value) return '播放列表暂无音乐'
  return isAutoplayBlocked.value ? '点按播放以继续' : currentTrack.value.artist
})
const coverUrl = computed(() => {
  const url = currentTrack.value?.coverUrl
  return url && url !== failedCover.value ? url : ''
})
const islandEqBars = ref([.24, .24, .24, .24])

const formatTime = (secs: number) => {
  if (!Number.isFinite(secs) || secs < 0) return '0:00'
  const m = Math.floor(secs / 60)
  const s = Math.floor(secs % 60)
  return `${m}:${s < 10 ? '0' : ''}${s}`
}

const remainingTime = computed(() => {
  if (!duration.value) return '—'
  const rem = duration.value - currentTime.value
  return `-${formatTime(Math.max(0, rem))}`
})

const getAudioMimeType = (filename: string): string => {
  const ext = filename.split('.').pop()?.toLowerCase() || ''
  const map: Record<string, string> = { flac: 'audio/flac', mp3: 'audio/mpeg', wav: 'audio/wav', ogg: 'audio/ogg', m4a: 'audio/mp4', aac: 'audio/aac' ,opus: 'audio/opus'}
  return map[ext] || 'audio/mpeg'
}


// =========================================================
// 🌟 1. 扩充至 6 源并发无阻塞刮削引擎 (优先纯歌名，搜不到再加作者)
// =========================================================


const cleanString = (str: string) => {
  if (!str) return ''
  return str
    .replace(/[（(][^）)]*[）)]/g, '') // 剥离中文（）和英文()括号及内容 (如 (TV Size), （现场版）)
    .replace(/[【\[][^】\]]*[】\]]/g, '') // 剥离中文【】和英文[]中括号
    .replace(/feat\.?\s+.*/i, '')        // 剥离 feat 合作后缀
    .replace(/ft\.?\s+.*/i, '')          // 剥离 ft 后缀
    .replace(/[-_]/g, ' ')               // 连字符转空格
    .replace(/\s+/g, ' ')                // 合并多余连续空格
    .trim()
}

// 过滤掉无意义的歌手名
const cleanArtist = (artistStr: string) => {
  if (!artistStr) return ''
  // 切割多作者（支持逗号、斜杠、顿号、& 等常见分隔符）
  const firstArtist = artistStr.split(/[,/、&|]/)[0]
  const cleaned = cleanString(firstArtist)

  // 过滤无效作者名
  const invalidArtists = ['unknown', 'various artists', '群星', '未知', '未知艺术家', 'unknown artist']
  if (invalidArtists.includes(cleaned.toLowerCase())) {
    return ''
  }
  return cleaned
}

const parseLrcText = (lrcStr: string): LyricLine[] => {
  if (!lrcStr) return []
  const result: LyricLine[] = []
  for (const line of lrcStr.split(/\r?\n/)) {
    const match = line.match(/\[(\d{2}):(\d{2})(?:\.(\d{2,3}))?\](.*)/)
    if (match) {
      const min = parseInt(match[1], 10), sec = parseInt(match[2], 10), ms = match[3] ? parseInt(match[3].padEnd(3, '0').slice(0, 3), 10) : 0
      const text = match[4].trim()
      if (text) result.push({ time: min * 60 + sec + ms / 1000, text })
    }
  }
  return result.sort((a, b) => a.time - b.time)
}

const scrapeTrackMetadataAndLyrics = async (track: MusicTrack) => {
  if (track.coverUrl && track.lyrics.length > 0) return
  isScraping.value = true

  // 1. 提取最干净的检索词
  const titleOnly = cleanString(track.title)
  const artistOnly = cleanArtist(track.artist)
  
  // 🌟 主检索词：默认纯歌名
  const primaryQuery = titleOnly
  // 🌟 兜底检索词：搜不到时，拼接上主唱歌手
  const fallbackQuery = artistOnly ? `${titleOnly} ${artistOnly}`.trim() : ''

  // 辅助请求器：【默认只搜歌名】->【若失败且有作者，再尝试带作者】
  const fetchWithCascade = async (fetcher: (q: string) => Promise<boolean>) => {
    // 第一次尝试：纯歌名（成功率最高，不受脏歌手名干扰）
    let success = await fetcher(primaryQuery)
    
    // 第二次尝试：如果纯歌名没找到，且存在有效作者，才带上作者重新查
    if (!success && fallbackQuery && fallbackQuery !== primaryQuery) {
      success = await fetcher(fallbackQuery)
    }
    return success
  }

  try {
    // 🌟 源 1：LRCLIB 开放 API（逐行时间轴歌词）
    const lrcPromise = fetchWithCascade(async (q) => {
      try {
        const res = await wasmFetch(`https://lrclib.net/api/search?q=${encodeURIComponent(q)}`)
        const list = await res.json()
        if (Array.isArray(list) && list.length > 0) {
          const best = list[0]
          if (best.syncedLyrics && track.lyrics.length === 0) {
            track.lyrics = parseLrcText(best.syncedLyrics)
            return true
          } else if (best.plainLyrics && track.lyrics.length === 0) {
            track.lyrics = best.plainLyrics.split('\n').filter(Boolean).map((t: string, i: number) => ({ time: i * 4, text: t }))
            return true
          }
        }
      } catch (e) { /* 忽略单个源错误 */ }
      return false
    })

    // 🌟 源 2：Apple iTunes API（600x600 超清官方专辑封面）
    const itunesPromise = fetchWithCascade(async (q) => {
      try {
        const res = await wasmFetch(`https://itunes.apple.com/search?term=${encodeURIComponent(q)}&media=music&entity=song&country=JP&limit=1`)
        const data = await res.json()
        if (data.results && data.results.length > 0) {
          const item = data.results[0]
          if (item.artworkUrl100 && !track.coverUrl) {
            track.coverUrl = item.artworkUrl100.replace('100x100bb', '600x600bb')
            return true
          }
        }
      } catch (e) { /* 忽略错误 */ }
      return false
    })

    // 🌟 源 3：Deezer Open API (跨国备用高清封面)
    const deezerPromise = fetchWithCascade(async (q) => {
      try {
        const res = await wasmFetch(`https://api.deezer.com/search?q=${encodeURIComponent(q)}&limit=1`)
        const data = await res.json()
        if (data.data && data.data.length > 0 && !track.coverUrl) {
          track.coverUrl = data.data[0].album?.cover_xl || data.data[0].album?.cover_big || ''
          return true
        }
      } catch (e) { /* 忽略错误 */ }
      return false
    })

    // 🌟 源 4：Meting 公共镜像 (网易云/QQ 聚合兜底)
    const metingPromise = fetchWithCascade(async (q) => {
      try {
        const res = await wasmFetch(`https://api.injahow.cn/meting/?type=search&keyword=${encodeURIComponent(q)}`)
        const list = await res.json()
        if (Array.isArray(list) && list.length > 0) {
          const first = list[0]
          if (first?.pic && !track.coverUrl) track.coverUrl = first.pic
          if (first?.id && track.lyrics.length === 0) {
            const lrcRes = await wasmFetch(`https://api.injahow.cn/meting/?type=lrc&id=${first.id}`).then(r => r.json())
            if (lrcRes?.lyric) track.lyrics = parseLrcText(lrcRes.lyric)
          }
          return true
        }
      } catch (e) { /* 忽略错误 */ }
      return false
    })

    // 🌟 源 5：UOMG API (网易云直连备用)
    const uomgPromise = fetchWithCascade(async (q) => {
      try {
        const res = await wasmFetch(`https://api.uomg.com/api/search/netease?words=${encodeURIComponent(q)}`)
        const data = await res.json()
        if (data.code === 1 && data.data?.[0]?.picurl && !track.coverUrl) {
          track.coverUrl = data.data[0].picurl
          return true
        }
      } catch (e) { /* 忽略错误 */ }
      return false
    })

    await Promise.allSettled([lrcPromise, itunesPromise, deezerPromise, metingPromise, uomgPromise])

    // 终极防线：未匹配到时使用默认封面
    if (!track.coverUrl) {
      track.coverUrl = 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=400&h=400&fit=crop'
    }
  } finally {
    isScraping.value = false
  }
}

// =========================================================
// 🌟 2. 下载中心扫描与媒体获取
// =========================================================
const scanDownloadCenterMusic = async () => {
  const token = downloadToken.value
  if (!downloadCenterUrl || !token || musicScan) return

  const scan = new AbortController()
  musicScan = scan
  isLoadingMusic.value = true
  musicError.value = ''
  try {
    const resources = async (parentId: number) => {
      const result = await wasmFetch(`${downloadCenterUrl}/api/admin/resources?parentId=${parentId}`, {
        headers: { Authorization: `Bearer ${token}` }, signal: scan.signal,
      })
      if (!result.ok) throw new Error('无法读取播放列表')
      const data = await result.json()
      return Array.isArray(data.resources) ? data.resources : []
    }
    const allResources = await resources(0)

    const musicFolder = allResources.find((r) => r.type === 'folder' && (r.name.toLowerCase() === 'music' || r.name.includes('音乐')))
    const filesToParse = musicFolder ? await resources(musicFolder.id) : allResources
    if (scan.signal.aborted) return

    const audioFiles = filesToParse.filter((r) => r.type === 'file' && /\.(flac|mp3|wav|ogg|m4a|aac|opus)$/i.test(r.name))
    const previous = new Map(playlist.value.map(track => [track.id, track]))
    const current = currentTrack.value?.id

    playlist.value = audioFiles.map((f: any) => {
      const cleanName = f.name.replace(/\.[^/.]+$/, '')
      let artist = '未知歌手', title = cleanName
      if (cleanName.includes(' - ')) {
        const parts = cleanName.split(' - ')
        artist = parts[0].trim()
        title = parts.slice(1).join(' - ').trim()
      }
      const existing = previous.get(f.id)
      return { id: f.id, name: f.name, title, artist, resource: f, coverUrl: existing?.coverUrl || '', lyrics: existing?.lyrics || [] }
    })

    const retained = playlist.value.findIndex(track => track.id === current)
    currentIndex.value = retained >= 0 ? retained : Math.floor(Math.random() * playlist.value.length)
    if (retained < 0) {
      resetPlayback()
      if (currentTrack.value) void playMusic()
    }
  } catch {
    if (!scan.signal.aborted) musicError.value = '读取播放列表失败，请重试'
  } finally {
    if (musicScan === scan) {
      musicScan = undefined
      isLoadingMusic.value = false
    }
  }
}

function refreshDownloadSession() {
  const token = localStorage.getItem(DOWNLOAD_SESSION_KEY) || ''
  if (token === downloadToken.value) return
  musicScan?.abort()
  musicScan = undefined
  isLoadingMusic.value = false
  resetPlayback()
  playlist.value = []
  currentIndex.value = 0
  downloadToken.value = token
  void scanDownloadCenterMusic()
}

const prepareTrackAudioSource = async (track: MusicTrack, signal: AbortSignal): Promise<string> => {
  const baseUrl = downloadCenterUrl
  const token = downloadToken.value

  const res = await wasmFetch(`${baseUrl}/api/resources/${track.id}/download`, { headers: { Authorization: `Bearer ${token}` }, signal })
  if (!res.ok) throw new Error(`HTTP ${res.status}`)

  const rawData = await res.json()
  const data = rawData.e2ee ? await decryptApiPayload(rawData, token) : rawData
  if (!data.success) throw new Error(data.message)

  if (data.isLink || !data.is_encrypted) return data.downloadUrl || data.downloadUrls[0]

  const mimeType = getAudioMimeType(track.name)
  const swController = navigator.serviceWorker?.controller

  // 尝试走 SW 虚拟串流
  if (!useMemoryFallback.value && swController) {
    try {
      const streamId = `music_${track.id}_${Date.now()}`
      const manifest = { file_size: track.resource.file_size, chunk_size: 10 * 1024 * 1024, urls: data.downloadUrls, encrypt_key: data.encrypt_key, mime_type: mimeType }
      const channel = new MessageChannel()
      const registered = await new Promise<boolean>((resolve) => {
        const timer = setTimeout(() => resolve(false), 1500)
        channel.port1.onmessage = (event) => { clearTimeout(timer); resolve(event.data?.success === true) }
        swController.postMessage({ type: 'REGISTER_STREAM', id: streamId, manifest }, [channel.port2])
      })
      if (registered) return `/e2ee-stream/${streamId}`
    } catch (e) {}
  }

  // 内存解密回退
  sessionStorage.setItem('music_stream_fallback', 'true')
  useMemoryFallback.value = true

  const key = await importEncryptionKey(data.encrypt_key)
  const decryptedParts: Uint8Array[] = []
  for (const u of data.downloadUrls) {
    signal.throwIfAborted()
    const encBuf = await (await wasmFetch(u, { signal })).arrayBuffer()
    const dec = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: new Uint8Array(encBuf.slice(0, 12)) }, key, encBuf.slice(12))
    decryptedParts.push(new Uint8Array(dec))
  }

  const combined = new Uint8Array(decryptedParts.reduce((acc, b) => acc + b.length, 0))
  let offset = 0
  for (const b of decryptedParts) { combined.set(b, offset); offset += b.length }

  return URL.createObjectURL(new Blob([combined.buffer], { type: mimeType }))
}

const toggleFallbackMode = () => {
  if (useMemoryFallback.value) { sessionStorage.removeItem('music_stream_fallback'); useMemoryFallback.value = false }
  else { sessionStorage.setItem('music_stream_fallback', 'true'); useMemoryFallback.value = true }
}

const cyclePlayMode = () => {
  if (playMode.value === 'random') playMode.value = 'sequential'
  else if (playMode.value === 'sequential') playMode.value = 'loop'
  else playMode.value = 'random'
}
const playModeIcon = computed(() => ({ 'random': 'shuffle', 'sequential': 'repeat', 'loop': 'repeat_one' }[playMode.value]))

const playModeTooltip = computed(() => {
  switch (playMode.value) {
    case 'random': return '随机播放'
    case 'sequential': return '顺序播放'
    case 'loop': return '单曲循环'
    default: return '播放模式'
  }
})

const updateSystemMediaSession = () => {
  if (!('mediaSession' in navigator) || !currentTrack.value) return
  const artwork = coverUrl.value ? [{ src: coverUrl.value }] : []
  navigator.mediaSession.metadata = new MediaMetadata({
    title: currentTrack.value.title, artist: currentTrack.value.artist, album: '音乐',
    artwork,
  })
  navigator.mediaSession.setActionHandler('play', playMusic)
  navigator.mediaSession.setActionHandler('pause', pauseMusic)
  navigator.mediaSession.setActionHandler('previoustrack', prevTrack)
  navigator.mediaSession.setActionHandler('nexttrack', () => nextTrack(false))
}

const initAudioContext = () => {
  if (audioCtx || !audioElement.value) return
  try {
    const AudioContextClass = window.AudioContext || (window as any).webkitAudioContext
    audioCtx = new AudioContextClass()
    analyser = audioCtx.createAnalyser()
    analyser.fftSize = 128
    analyser.smoothingTimeConstant = 0.85
    const audioSourceNode = audioCtx.createMediaElementSource(audioElement.value)
    audioSourceNode.connect(analyser)
    analyser.connect(audioCtx.destination)
  } catch (e) {}
}

function drawSpectrumDome(data: Uint8Array) {
  const canvas = domeCanvas.value
  const context = canvas?.getContext('2d')
  if (!canvas || !context) return
  const width = canvas.clientWidth
  const height = canvas.clientHeight
  if (!width || !height) return
  if (canvas.width !== width) canvas.width = width
  if (canvas.height !== height) canvas.height = height
  context.clearRect(0, 0, width, height)
  const centerX = width / 2
  const centerY = height + 24
  const radius = Math.min(width * .46, height * .76)
  const glow = context.createRadialGradient(centerX, centerY, radius * .28, centerX, centerY, radius + 56)
  glow.addColorStop(0, 'rgb(56 189 248 / 10%)')
  glow.addColorStop(.76, 'rgb(166 103 241 / 12%)')
  glow.addColorStop(1, 'rgb(166 103 241 / 0%)')
  context.fillStyle = glow
  context.fillRect(0, 0, width, height)
  context.lineWidth = 3.3
  context.lineCap = 'round'
  for (let index = 0; index <= 48; index++) {
    const angle = Math.PI + index * Math.PI / 48
    const level = data[Math.floor(index * (data.length - 1) * .77 / 48)] / 255
    const endRadius = radius + level ** 1.2 * 72
    const x = Math.cos(angle), y = Math.sin(angle)
    context.strokeStyle = `hsla(${196 + index * 1.8}, 86%, 67%, ${level * .35})`
    context.beginPath()
    context.moveTo(centerX + x * radius, centerY + y * radius)
    context.lineTo(centerX + x * endRadius, centerY + y * endRadius)
    context.stroke()
  }
}

watch(isPlaying, playing => {
  cancelAnimationFrame(meterFrame)
  islandEqBars.value = [.24, .24, .24, .24]
  if (!playing || !analyser || motionPreference.matches) return

  const meter = analyser
  const data = new Uint8Array(meter.frequencyBinCount)
  let lastUpdate = 0
  const sample = (time: number) => {
    meterFrame = requestAnimationFrame(sample)
    if (motionPreference.matches || time - lastUpdate < 33) return
    lastUpdate = time
    meter.getByteFrequencyData(data)
    if (document.visibilityState !== 'hidden') drawSpectrumDome(data)
    islandEqBars.value = [2, 5, 9, 14].map((band, index) => {
      const next = Math.max(.24, data[band] / 255)
      return islandEqBars.value[index] + (next - islandEqBars.value[index]) * .38
    })
  }
  meterFrame = requestAnimationFrame(sample)
})

const activeLyricIndex = computed(() => {
  if (!currentTrack.value?.lyrics?.length) return -1
  const t = currentTime.value
  const list = currentTrack.value.lyrics
  for (let i = list.length - 1; i >= 0; i--) if (t >= list[i].time) return i
  return 0
})

watch(activeLyricIndex, (newIdx) => {
  if (expandedView.value === 'lyrics' && lyricsScrollRef.value && newIdx >= 0) {
    nextTick(() => {
      const activeEl = lyricsScrollRef.value?.querySelector(`.lyric-line-${newIdx}`) as HTMLElement
      if (activeEl) activeEl.scrollIntoView({ behavior: 'smooth', block: 'center' })
    })
  }
})

// =========================================================
// 🌟 3. 极度强壮的播放控制引擎 (异常拦截自动降级、超时自动切歌)
// =========================================================
function releaseAudioSource() {
  const audio = audioElement.value
  if (audio?.hasAttribute('src')) {
    audio.pause()
    audio.removeAttribute('src')
    audio.load()
  }
  if (preparedAudio?.startsWith('blob:')) URL.revokeObjectURL(preparedAudio)
  preparedAudio = undefined
  currentLoadedTrackId.value = null
  currentTime.value = duration.value = 0
  isPlaying.value = false
}

function resetPlayback() {
  playback?.abort()
  playback = undefined
  isDeciphering.value = isAutoplayBlocked.value = false
  musicError.value = ''
  releaseAudioSource()
}

const playMusic = async () => {
  const audio = audioElement.value
  const track = currentTrack.value
  if (!audio || !track || playback) return
  initAudioContext()
  if (audioCtx?.state === 'suspended') void audioCtx.resume().catch(() => {})

  const attempt = new AbortController()
  playback = attempt
  const timer = setTimeout(() => {
    attempt.abort()
    if (playback !== attempt) return
    playback = undefined
    isDeciphering.value = false
    releaseAudioSource()
    musicError.value = '音频加载超时，请重试'
  }, 30000)
  isDeciphering.value = true
  musicError.value = ''
  isAutoplayBlocked.value = false
  let retryInMemory = false
  try {
    if (!preparedAudio || currentLoadedTrackId.value !== track.id) {
      releaseAudioSource()
      const source = await prepareTrackAudioSource(track, attempt.signal)
      if (attempt.signal.aborted) {
        if (source.startsWith('blob:')) URL.revokeObjectURL(source)
        return
      }
      audio.src = preparedAudio = source
      currentLoadedTrackId.value = track.id
    }
    await audio.play()
    if (attempt.signal.aborted) return
    isPlaying.value = true
    updateSystemMediaSession()
    void scrapeTrackMetadataAndLyrics(track)
  } catch (e: any) {
    if (attempt.signal.aborted) return
    if (e.name === 'NotAllowedError') {
      isAutoplayBlocked.value = true
    } else if (!useMemoryFallback.value && preparedAudio?.startsWith('/e2ee-stream/')) {
      retryInMemory = true
      toggleFallbackMode()
      releaseAudioSource()
    } else {
      releaseAudioSource()
      musicError.value = '暂时无法播放这首歌，可重试或切换歌曲'
    }
  } finally {
    clearTimeout(timer)
    if (playback === attempt) {
      playback = undefined
      isDeciphering.value = false
      if (retryInMemory) void playMusic()
    }
  }
}

const pauseMusic = () => {
  if (audioElement.value) { audioElement.value.pause(); isPlaying.value = false }
}
const togglePlay = () => isPlaying.value ? pauseMusic() : playMusic()

const nextTrack = (isAutoEnded = false) => {
  if (playlist.value.length === 0) return
  if (playMode.value === 'loop' && isAutoEnded) {
    if (audioElement.value) { audioElement.value.currentTime = 0; audioElement.value.play() }
    return
  }
  if (playMode.value === 'random') {
    if (playlist.value.length > 1) {
      let nextIdx = currentIndex.value
      while (nextIdx === currentIndex.value) nextIdx = Math.floor(Math.random() * playlist.value.length)
      currentIndex.value = nextIdx
    }
  } else {
    currentIndex.value = (currentIndex.value + 1) % playlist.value.length
  }
  playMusic()
}

const prevTrack = () => {
  if (playlist.value.length === 0) return
  if (audioElement.value && audioElement.value.currentTime > 3) { audioElement.value.currentTime = 0; return }
  if (playMode.value === 'random' && playlist.value.length > 1) {
    let nextIdx = currentIndex.value
    while (nextIdx === currentIndex.value) nextIdx = Math.floor(Math.random() * playlist.value.length)
    currentIndex.value = nextIdx
  } else {
    currentIndex.value = (currentIndex.value - 1 + playlist.value.length) % playlist.value.length
  }
  playMusic()
}

const onTimeUpdate = () => {
  if (audioElement.value) {
    currentTime.value = audioElement.value.currentTime
    const length = audioElement.value.duration
    duration.value = Number.isFinite(length) && length > 0 ? length : 0
  }
}

function seek(event: Event) {
  const position = (event.currentTarget as HTMLInputElement).valueAsNumber
  if (audioElement.value && Number.isFinite(position)) audioElement.value.currentTime = position
}

function animateIsland(now: number) {
  const target = isExpanded.value ? 1 : 0
  if (motionPreference.matches) {
    settleIsland(target)
    return
  }

  const elapsed = Math.min(Math.max(0, now - lastSpringFrame) / 1000, .032)
  lastSpringFrame = now
  const stiffness = isExpanded.value ? 285 : 380
  const damping = isExpanded.value ? 24 : 34
  const step = elapsed / 3
  let position = expansion.value
  for (let i = 0; i < 3; i++) {
    springVelocity += ((target - position) * stiffness - springVelocity * damping) * step
    position += springVelocity * step
  }
  if (Math.abs(target - position) < .001 && Math.abs(springVelocity) < .025) {
    settleIsland(target)
    return
  }
  expansion.value = position
  springFrame = requestAnimationFrame(animateIsland)
}

function settleIsland(target: number) {
  expansion.value = target
  springVelocity = 0
  springFrame = 0
  lastSpringFrame = 0
}

watch(isExpanded, expanded => {
  if (motionPreference.matches) {
    cancelAnimationFrame(springFrame)
    settleIsland(expanded ? 1 : 0)
  } else if (!springFrame) {
    lastSpringFrame = performance.now()
    springFrame = requestAnimationFrame(animateIsland)
  }
})

function expandIsland(event?: MouseEvent) {
  clearTimeout(longPress)
  measureViewportOffset()
  isExpanded.value = true
  if (isAutoplayBlocked.value) void playMusic()
  if (event?.detail === 0) void nextTick(() => collapseButton.value?.focus())
}

function collapseIsland(restoreFocus = false) {
  isExpanded.value = false
  if (restoreFocus) void nextTick(() => expandButton.value?.focus())
}

function closeFromContextMenu(event: MouseEvent) {
  if (!isExpanded.value) return
  event.preventDefault()
  collapseIsland()
}

function startLongPress(event: PointerEvent) {
  if (event.pointerType !== 'touch') return
  clearTimeout(longPress)
  longPress = setTimeout(() => expandIsland(), 360)
}

function cancelLongPress() {
  clearTimeout(longPress)
}

function closeOnOutsidePress(event: PointerEvent) {
  if (isExpanded.value && event.target instanceof Node && !islandRoot.value?.contains(event.target)) {
    collapseIsland()
  }
}

function measureViewportOffset() {
  const bounds = islandRoot.value?.getBoundingClientRect()
  if (!bounds) return
  const viewportWidth = document.documentElement.clientWidth
  const center = bounds.left + bounds.width / 2
  const panelWidth = Math.min(350, viewportWidth - 28)
  const clearance = panelWidth / 2 + 12
  const safeCenter = Math.min(Math.max(center, clearance), viewportWidth - clearance)
  viewportOffset.value = safeCenter - center
  islandRoot.value?.style.setProperty('--expanded-width', `${panelWidth}px`)
}

function handleViewportResize() {
  if (isExpanded.value || springFrame) measureViewportOffset()
}

function syncStorage(event: StorageEvent) {
  if (event.key === DOWNLOAD_SESSION_KEY || event.key === null) refreshDownloadSession()
}

onMounted(() => {
  document.addEventListener('pointerdown', closeOnOutsidePress)
  window.addEventListener('resize', handleViewportResize)
  window.addEventListener('storage', syncStorage)
  window.addEventListener(DOWNLOAD_SESSION_CHANGE, refreshDownloadSession)
  viewportObserver = new ResizeObserver(handleViewportResize)
  if (islandRoot.value) viewportObserver.observe(islandRoot.value)
  void scanDownloadCenterMusic()
})

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', closeOnOutsidePress)
  window.removeEventListener('resize', handleViewportResize)
  window.removeEventListener('storage', syncStorage)
  window.removeEventListener(DOWNLOAD_SESSION_CHANGE, refreshDownloadSession)
  viewportObserver?.disconnect()
  cancelLongPress()
  musicScan?.abort()
  resetPlayback()
  cancelAnimationFrame(meterFrame)
  cancelAnimationFrame(springFrame)
  if (audioCtx) void audioCtx.close()
})
</script>

<template>
  <div
    ref="islandRoot"
    class="music-island"
    :class="{ 'music-island-dark': isDark }"
    :style="{ '--island-expansion': expansion, '--island-offset': viewportOffset + 'px' }"
    @keydown.esc.stop="isExpanded && collapseIsland(true)"
  >
    <audio ref="audioElement" crossorigin="anonymous" @timeupdate="onTimeUpdate" @durationchange="onTimeUpdate" @pause="isPlaying = false" @playing="isPlaying = true" @ended="nextTrack(true)"></audio>

    <Teleport v-if="playerAvailable" to="body">
      <canvas ref="domeCanvas" class="island-spectrum-dome" :class="{ 'is-playing': isPlaying }" aria-hidden="true"></canvas>
    </Teleport>

    <div
      class="island-shell"
      :class="{ 'island-active': Boolean(currentTrack) || isExpanded || expansion > .02, 'island-home': isHome && !currentTrack && !isExpanded && expansion <= .02 }"
      @contextmenu="closeFromContextMenu"
    >
      <div v-if="playerAvailable" class="island-header" :class="{ 'island-waiting': !currentTrack && !isExpanded && expansion <= .02 }">
        <div class="island-art" aria-hidden="true">
          <img v-if="coverUrl" :src="coverUrl" alt="" :class="{ 'island-cover-spinning': isPlaying }" @error="failedCover = coverUrl" />
          <span v-else class="material-symbols-outlined">music_note</span>
        </div>
        <div class="island-track">
          <Transition name="island-title">
            <span :key="currentTitle + isAutoplayBlocked" class="island-compact-title">{{ isAutoplayBlocked ? '点击启播' : currentTitle }}</span>
          </Transition>
          <span class="island-track-title" :title="currentTrack?.title">{{ currentTrack?.title || '音乐播放器' }}</span>
          <span class="island-track-subtitle">{{ playerStatus }}</span>
        </div>
        <div class="island-end">
          <div v-if="isPlaying" class="island-meter" aria-hidden="true">
            <span v-for="(level, index) in islandEqBars" :key="index" :style="{ '--meter-level': level }"></span>
          </div>
          <span v-else class="material-symbols-outlined island-ready-icon" aria-hidden="true">{{ currentTrack ? 'play_arrow' : 'graphic_eq' }}</span>
          <div v-show="(isExpanded || expansion > .4) && currentTrack" class="island-view-switch" :inert="!isExpanded">
            <button type="button" :aria-pressed="expandedView === 'player'" @click="expandedView = 'player'">控制</button>
            <button type="button" aria-label="歌词" :aria-pressed="expandedView === 'lyrics'" @click="expandedView = 'lyrics'">词</button>
          </div>
          <button
            v-show="isExpanded || expansion > .15"
            ref="collapseButton"
            type="button"
            class="island-icon-button island-close"
            aria-label="收起音乐播放器"
            aria-expanded="true"
            :aria-controls="detailsId"
            :inert="!isExpanded"
            @click="collapseIsland($event.detail === 0)"
          >
            <span class="material-symbols-outlined" aria-hidden="true">keyboard_arrow_up</span>
          </button>
        </div>
      </div>
      <Transition v-else name="island-title">
        <span :key="currentTitle" class="island-page-title">{{ currentTitle }}</span>
      </Transition>

      <button
        v-if="playerAvailable && !isExpanded"
        ref="expandButton"
        type="button"
        class="island-open-button"
        :aria-label="isAutoplayBlocked ? '播放音乐并展开播放器' : '展开音乐播放器'"
        aria-expanded="false"
        :aria-controls="detailsId"
        @click="expandIsland"
        @pointerdown="startLongPress"
        @pointerup="cancelLongPress"
        @pointerleave="cancelLongPress"
        @pointercancel="cancelLongPress"
        @contextmenu.prevent.stop="expandIsland()"
      ></button>

      <div v-if="playerAvailable" v-show="isExpanded || expansion > .02" :id="detailsId" class="island-details" :inert="!isExpanded">
        <div v-if="!currentTrack" class="island-empty">
          <RouterLink v-if="!downloadToken" :to="{ name: 'DownloadCenter' }" class="island-source-button" @click="collapseIsland()">打开下载中心</RouterLink>
          <button v-else type="button" class="island-source-button" :disabled="isLoadingMusic" @click="scanDownloadCenterMusic">刷新播放列表</button>
        </div>
        <template v-else>
          <div v-if="expandedView === 'player'" class="island-scrub">
            <input
              class="island-range"
              type="range"
              min="0"
              :max="duration || 1"
              step="0.1"
              :value="duration ? currentTime : 0"
              :disabled="!duration"
              :style="{ '--audio-position': (duration ? Math.min(100, currentTime / duration * 100) : 0) + '%' }"
              aria-label="播放进度"
              @input="seek"
            />
            <div class="island-time">
              <span>{{ formatTime(currentTime) }}</span>
              <span>{{ remainingTime }}</span>
            </div>
          </div>

          <div v-else-if="expandedView === 'lyrics'" ref="lyricsScrollRef" class="island-content island-lyrics">
            <p v-if="!currentTrack?.lyrics.length">{{ isScraping ? '正在查找歌词…' : '暂无同步歌词' }}</p>
            <p
              v-for="(line, index) in currentTrack?.lyrics"
              :key="index"
              :class="['lyric-line-' + index, { 'island-current-line': index === activeLyricIndex }]"
            >
              {{ line.text }}
            </p>
          </div>

          <div v-else class="island-content island-playlist">
            <button
              v-for="(track, index) in playlist"
              :key="track.id"
              type="button"
              class="island-playlist-track"
              :aria-current="currentIndex === index ? 'true' : undefined"
              :disabled="isDeciphering"
              @click="currentIndex = index; playMusic()"
            >
              <span>{{ track.title }} · {{ track.artist }}</span>
            </button>
          </div>

          <div class="island-controls">
            <div class="island-tools">
              <button type="button" class="island-icon-button" :title="playModeTooltip" :aria-label="playModeTooltip" @click="cyclePlayMode">
                <span class="material-symbols-outlined" aria-hidden="true">{{ playModeIcon }}</span>
              </button>
              <button type="button" class="island-icon-button" aria-label="播放列表" :aria-pressed="expandedView === 'playlist'" @click="expandedView = expandedView === 'playlist' ? 'player' : 'playlist'">
                <span class="material-symbols-outlined" aria-hidden="true">queue_music</span>
              </button>
            </div>

            <div class="island-transport">
              <button type="button" class="island-icon-button" aria-label="上一首" :disabled="isDeciphering" @click="prevTrack">
                <span class="material-symbols-outlined" aria-hidden="true">fast_rewind</span>
              </button>
              <button
                type="button"
                class="island-icon-button island-play"
                :aria-label="isPlaying ? '暂停' : '播放'"
                :disabled="isDeciphering"
                @click="togglePlay"
              >
                <span class="material-symbols-outlined" aria-hidden="true">{{ isPlaying ? 'pause' : 'play_arrow' }}</span>
              </button>
              <button type="button" class="island-icon-button" aria-label="下一首" :disabled="isDeciphering" @click="nextTrack(false)">
                <span class="material-symbols-outlined" aria-hidden="true">fast_forward</span>
              </button>
            </div>

            <div class="island-tools island-tools-end">
              <button type="button" class="island-source-button island-stream-mode" aria-label="内存播放" :aria-pressed="useMemoryFallback" @click="toggleFallbackMode">{{ useMemoryFallback ? '内存' : 'SW' }}</button>
              <button
                type="button"
                class="island-icon-button"
                aria-label="刷新播放列表"
                :disabled="isLoadingMusic"
                @click="scanDownloadCenterMusic"
              >
                <span class="material-symbols-outlined" aria-hidden="true">refresh</span>
              </button>
            </div>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<style scoped>
.music-island {
  --progress: clamp(0, var(--island-expansion, 0), 1.09);
  --extension: calc(var(--progress) * (.68 + .32 * var(--progress)));
  --compact-width: min(166px, 100%);
  --expanded-width: min(350px, calc(100vw - 28px));
  --idle-surface: #eff4fb;
  --idle-ink: #242a34;
  --idle-outline: rgb(169 193 222 / 48%);
  --player-accent: #71e4f9;
  position: relative;
  width: 100%;
  max-width: 360px;
  height: 44px;
  min-width: 0;
  z-index: 2;
  font-variant-numeric: tabular-nums;
}

.music-island-dark {
  --idle-surface: #191d26;
  --idle-ink: #edf0fa;
  --idle-outline: #363b48;
}

.island-shell {
  position: absolute;
  inset: 0 auto auto 50%;
  transform: translateX(calc(-50% + var(--island-offset, 0px) * min(1, var(--progress))));
  box-sizing: border-box;
  display: grid;
  justify-items: center;
  width: calc(var(--compact-width) + (var(--expanded-width) - var(--compact-width)) * var(--progress));
  height: calc(44px + 161px * var(--extension));
  border-radius: calc(22px + 14px * var(--progress));
  overflow: hidden;
  isolation: isolate;
  color: var(--idle-ink);
  background: var(--idle-surface);
  box-shadow: inset 0 0 0 1px var(--idle-outline), inset 0 2px 0 rgb(255 255 255 / 14%), 0 6px 20px rgb(5 15 30 / 11%);
  transition: color .16s ease, background-color .18s ease, box-shadow .18s ease;
}

.island-home {
  background: transparent;
  box-shadow: none;
}

.island-active {
  color: #fff;
  background: #080808;
  box-shadow:
    inset 0 0 0 1px rgb(255 255 255 / 16%), inset 0 1px 1px rgb(255 255 255 / 9%),
    0 calc(7px + 12px * var(--progress)) calc(22px + 25px * var(--progress)) rgb(0 0 0 / 48%);
}

.island-active::before {
  position: absolute;
  z-index: -1;
  inset: 0;
  background: radial-gradient(ellipse at 5% 0%, rgb(255 255 255 / 11%), transparent 68%);
  opacity: calc(.35 + .45 * var(--progress));
  content: '';
}

.island-spectrum-dome {
  position: fixed;
  z-index: 10;
  inset: auto 0 -38px;
  width: 100%;
  height: clamp(180px, 31vw, 420px);
  opacity: 0;
  transition: opacity .28s ease;
  pointer-events: none;
}
.island-spectrum-dome.is-playing { opacity: .63; }

.island-page-title {
  position: absolute;
  inset: 0 12px;
  display: grid;
  align-items: center;
  text-align: center;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: .83rem;
  font-weight: 700;
}

.island-header {
  display: flex;
  align-items: center;
  gap: calc(6px + 8px * var(--progress));
  width: 100%;
  height: calc(44px + 27px * var(--extension));
  padding: 0 calc(9px + 9px * var(--progress));
  transition: transform .13s ease-out;
}

.island-art {
  display: grid;
  flex: none;
  place-items: center;
  width: calc(24px + 24px * var(--progress));
  aspect-ratio: 1;
  border-radius: calc(12px + 5px * var(--progress));
  overflow: hidden;
  background: radial-gradient(ellipse at -4% -12%, #426b7f, transparent 75%), linear-gradient(140deg, #22354f, #353147);
  color: var(--player-accent);
  box-shadow: inset 0 0 0 1px rgb(208 232 255 / 17%), 0 3px 7px rgb(0 0 0 / 20%);
}

.island-art img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.island-cover-spinning { animation: island-cover-turn 12s linear infinite; }
@keyframes island-cover-turn { to { transform: rotate(360deg); } }
.island-shell:has(.island-close:not([inert])) .island-cover-spinning { animation-play-state: paused; }
.island-waiting .island-art { display: none; }

.island-art .material-symbols-outlined {
  font-size: calc(15px + 5px * var(--progress));
}

.island-track {
  position: relative;
  flex: 1;
  min-width: 0;
  height: 34px;
}

.island-compact-title,
.island-track-title,
.island-track-subtitle {
  position: absolute;
  inset-inline: 0;
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.island-compact-title {
  top: 50%;
  transform: translateY(-50%);
  text-align: center;
  font-size: .75rem;
  font-weight: 780;
  opacity: clamp(0, calc(1.22 - 2.3 * var(--progress)), 1);
}

.island-track-title {
  top: calc(10px - 8px * var(--progress));
  opacity: clamp(0, calc(2.7 * var(--progress) - 1.1), 1);
  font-size: .89rem;
  font-weight: 760;
}

.island-track-subtitle {
  position: absolute;
  top: 19px;
  color: rgb(255 255 255 / 68%);
  opacity: clamp(0, calc(var(--progress) * 2.8 - 1.38), 1);
  font-size: .69rem;
}

.island-end {
  position: relative;
  display: grid;
  flex: none;
  place-items: center;
  width: calc(22px + 74px * var(--progress));
  height: 32px;
}

.island-meter {
  position: absolute;
  right: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 2px;
  height: 16px;
  color: var(--player-accent);
  opacity: clamp(0, calc(1.15 - var(--progress) * 2.65), 1);
  transform: translateY(calc(-5px * var(--progress)));
}

.island-meter span {
  width: 2.5px;
  height: 18px;
  border-radius: 999px;
  background: currentColor;
  transform: scaleY(var(--meter-level));
  transition: transform 70ms ease-out;
}

.island-ready-icon {
  position: absolute;
  right: 2px;
  color: var(--player-accent);
  font-size: 17px;
  opacity: clamp(0, calc(1.15 - var(--progress) * 2.65), 1);
  transform: translateY(calc(-5px * var(--progress)));
}
.island-waiting .island-ready-icon { color: var(--idle-ink); opacity: .7; }
.island-view-switch {
  position: absolute;
  right: 32px;
  display: flex;
  gap: 2px;
  padding: 2px;
  border-radius: 999px;
  background: rgb(255 255 255 / 11%);
  opacity: clamp(0, calc(var(--progress) * 3.2 - 2.03), 1);
}
.island-view-switch button { padding: 4px 6px; border-radius: 999px; font-size: .63rem; white-space: nowrap; }
.island-view-switch button[aria-pressed='true'] { background: white; color: black; }

.island-open-button {
  position: absolute;
  inset: 1px;
  border-radius: inherit;
  cursor: pointer;
  touch-action: manipulation;
  -webkit-touch-callout: none;
}

.island-open-button:focus-visible {
  outline: 2px solid var(--player-accent);
  outline-offset: -3px;
}

.island-shell:has(.island-open-button:active) .island-header {
  transform: scale(.975);
}

.island-details {
  position: absolute;
  inset: 71px 18px 14px;
  display: grid;
  grid-template-rows: minmax(0, 1fr) auto;
  gap: 8px;
  opacity: clamp(0, calc(var(--progress) * 3.1 - 1.91), 1);
  transform: translateY(calc((1 - var(--progress)) * -20px));
}

.island-empty { grid-row: 1 / -1; display: grid; place-items: center; }

.island-scrub {
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 3px;
}

.island-range {
  --range-size: 5px;
  appearance: none;
  width: 100%;
  height: 24px;
  margin: 0;
  border: 0;
  background: transparent;
  cursor: pointer;
}

.island-range::-webkit-slider-runnable-track {
  height: var(--range-size);
  border-radius: 999px;
  background: linear-gradient(to right, #fff var(--audio-position), rgb(255 255 255 / 20%) var(--audio-position));
}

.island-range::-moz-range-track {
  height: var(--range-size);
  border-radius: 999px;
  background: rgb(255 255 255 / 20%);
}

.island-range::-moz-range-progress {
  height: var(--range-size);
  border-radius: 999px;
  background: #fff;
}

.island-range::-webkit-slider-thumb {
  appearance: none;
  width: 10px;
  height: 10px;
  margin-top: -2.5px;
  border-radius: 999px;
  background: #fff;
}

.island-range::-moz-range-thumb {
  width: 10px;
  height: 10px;
  border: 0;
  border-radius: 999px;
  background: #fff;
}

.island-time {
  display: flex;
  justify-content: space-between;
  color: #afbcd0;
  font-size: .66rem;
}

.island-content {
  min-height: 0;
  overflow: auto;
  scrollbar-width: thin;
  color: #b5c2d6;
  font-size: .72rem;
}

.island-lyrics p {
  padding: 4px 2px;
}

.island-current-line {
  color: var(--player-accent);
  font-weight: 700;
}

.island-tools,
.island-transport {
  display: flex;
  align-items: center;
  gap: 3px;
}

.island-source-button {
  padding: 7px 11px;
  border-radius: 999px;
  background: rgb(185 215 255 / 12%);
}

.island-source-button[aria-pressed='true'],
.island-playlist-track[aria-current='true'] {
  color: var(--player-accent);
  background: rgb(137 187 248 / 15%);
}

.island-stream-mode { padding: 4px 6px; color: #71e4f9; font: 700 .62rem ui-monospace, monospace; }
.island-stream-mode[aria-pressed='true'] { color: #ffd296; background: rgb(255 190 106 / 14%); }

.island-playlist-track {
  display: block;
  width: 100%;
  overflow: hidden;
  border-radius: 7px;
  padding: 5px 7px;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.island-controls {
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  align-items: center;
  gap: 3px;
}

.island-tools-end {
  justify-content: flex-end;
}

.island-icon-button {
  display: grid;
  flex: none;
  place-items: center;
  width: 28px;
  height: 32px;
  border-radius: 50%;
  color: inherit;
  transition: transform .15s ease-out, background-color .15s ease;
}

.island-icon-button .material-symbols-outlined {
  font-size: 18px;
}

.island-icon-button:hover,
.island-icon-button[aria-pressed='true'] {
  background: rgb(201 223 255 / 14%);
}

.island-icon-button:focus-visible,
.island-range:focus-visible {
  outline: 2px solid var(--player-accent);
  outline-offset: 1px;
}

.island-icon-button:active {
  transform: scale(.90);
}

.island-icon-button:disabled,
.island-range:disabled {
  opacity: .6;
}

.island-close {
  position: absolute;
  right: 0;
  width: 30px;
  height: 30px;
  background: rgb(201 223 255 / 10%);
  opacity: clamp(0, calc(var(--progress) * 2.6 - 1.1), 1);
}

.island-play {
  width: 44px;
  height: 44px;
  color: #050505;
  background: #fff;
}

.island-play:hover {
  background: #e6edf1;
}

.island-play .material-symbols-outlined {
  font-size: 25px;
}

.island-title-enter-active,
.island-title-leave-active {
  transition: opacity .16s ease, translate .18s ease;
}

.island-title-enter-from,
.island-title-leave-to {
  opacity: 0;
  translate: 0 3px;
}

@media (prefers-reduced-motion: reduce) {
  .island-shell,
  .island-title-enter-active,
  .island-title-leave-active,
  .island-header,
  .island-meter span,
  .island-icon-button {
    transition: none;
  }
  .island-spectrum-dome { display: none; }
  .island-cover-spinning { animation: none; }
}
</style>
