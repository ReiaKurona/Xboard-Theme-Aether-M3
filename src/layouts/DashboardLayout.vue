<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { useRouter, useRoute, RouterView } from 'vue-router'
import { useUserStore } from '../stores/user'
import { useConfigStore } from '../stores/config'
import { useClashStore } from '../stores/clash'
import { useRateStatusStore } from '../stores/rateStatus'
import ClashSidebarWidget from '../components/clash/ClashSidebarWidget.vue'
import GlobalFooterInjector from '../components/common/GlobalFooterInjector.vue'
import UserAccountPopover from '../components/common/UserAccountPopover.vue'
import DynamicIslandMusic from '../components/common/DynamicIslandMusic.vue'
import PwaControls from '../components/common/PwaControls.vue'
import glassRim from '../assets/glass-rim.svg?inline'
import '../dashboard.css'
import '../clash-ui.css'

const router = useRouter()
const route = useRoute()
const userStore = useUserStore()
const configStore = useConfigStore()
const client = useClashStore()
const rateStore = useRateStatusStore()

const getInitialTheme = (): boolean => {
  if (typeof window === 'undefined') return false
  const cached = localStorage.getItem('theme')
  if (cached) return cached === 'dark'
  return document.documentElement.classList.contains('dark') || 
         window.matchMedia('(prefers-color-scheme: dark)').matches
}

const isDark = ref<boolean>(getInitialTheme())

const applyTheme = (dark: boolean) => {
  isDark.value = dark
  document.documentElement.classList.toggle('dark', dark)
  localStorage.setItem('theme', dark ? 'dark' : 'light')
}

applyTheme(isDark.value)

const toggleTheme = () => {
  applyTheme(!isDark.value)
}

// 侧栏与底栏断点控制
const windowWidth = ref<number>(typeof window !== 'undefined' ? window.innerWidth : 1200)
const isMobile = computed(() => windowWidth.value < 768)
const isSidebarCollapsed = ref<boolean>(windowWidth.value < 1280 && windowWidth.value >= 768)

const handleResize = () => {
  windowWidth.value = window.innerWidth
  if (windowWidth.value >= 1280) {
    isSidebarCollapsed.value = false
  } else if (windowWidth.value >= 768) {
    isSidebarCollapsed.value = true
  }
}

onMounted(async () => {
  window.addEventListener('resize', handleResize)
  userStore.fetchDashboardData()
  configStore.fetchConfig()
  client.init()
})

onUnmounted(() => {
  window.removeEventListener('resize', handleResize)
  client.stop()
  rateStore.reset()
})

const navItems = computed(() => [
  { name: '控制台', icon: 'dashboard', path: '/dashboard', badge: 0 },
  { name: '选购套餐', icon: 'shopping_bag', path: '/plan', badge: 0 },
  { name: '服务器状态', icon: 'dns', path: '/servers', badge: 0 },
  { name: '我的订单', icon: 'receipt_long', path: '/order', badge: userStore.userStat?.[0] || 0 },
  { name: '工单客服', icon: 'support_agent', path: '/tickets', badge: userStore.userStat?.[1] || 0 },
  { name: '本机客户端', icon: 'devices', path: '/client', badge: 0 },
  { name: '邀请返利', icon: 'group_add', path: '/invite', badge: 0 },
])

const visibleNavItems = computed(() => isMobile.value ? navItems.value.slice(0, 6) : navItems.value)
const activePath = computed(() => route.matched.some(record => record.path === '/client') ? '/client' : route.path)
const activeIndex = computed(() => visibleNavItems.value.findIndex(item => item.path === activePath.value))

const liquidLensStyle = computed(() => {
  const total = visibleNavItems.value.length
  const itemWidthPercent = 100 / total
  return {
    width: `${itemWidthPercent}%`,
    transform: `translate3d(${Math.max(0, activeIndex.value) * 100}%, 0, 0)`,
  }
})

// 🌟 完善动态顶栏名称映射表（彻底解决顶部标题不变的问题）
const routeTitles: Record<string, string> = {
  '/dashboard': '控制台',
  '/plan': '选购套餐',
  '/order': '我的订单',
  '/servers': '服务器状态',
  '/tickets': '工单客服',
  '/invite': '邀请返利',
  '/profile': '账号与安全中心',
  '/knowledge': '使用教程',
  '/download': '客户端 App',
  '/client': '本机客户端',
  '/activities': '福利与活动中心',

}

const settings = (window as any).settings || {}
const hasActivityCode = computed(() => {
  const code = (settings.activity_custom_code || '').trim()
  return code.length > 0
})

const showActivityFloatingWidget = computed(() => {
  const isHomePage = route.path === '/dashboard'
  const isActivitiesPage = route.path === '/activities'
  const isEnabled = Boolean(settings.activity_float_enabled)
  const hasCode = hasActivityCode.value
  return !isHomePage && !isActivitiesPage && isEnabled && hasCode
})

const openDownloadCenter = () => {
  router.push('/download')
}

const currentRouteTitle = computed(() => {
  return routeTitles[activePath.value] || (route.meta?.title as string) || '控制台'
})

const isHome = computed(() => route.path === '/dashboard')
const isBackNav = ref(false)

const handleBack = () => {
  isBackNav.value = true
  if (window.history.state && window.history.state.back) {
    router.back()
  } else {
    router.push('/dashboard')
  }
  setTimeout(() => {
    isBackNav.value = false
  }, 450)
}

</script>

<template>
  <div class="dashboard-app min-h-screen flex bg-[var(--md-sys-color-surface)] text-[var(--md-sys-color-on-surface)] transition-colors duration-300 relative overflow-x-hidden">
    
    <svg class="shell-glass-filter" aria-hidden="true" focusable="false">
      <filter id="aether-glass-refraction" x="0" y="0" width="100%" height="100%"
        primitiveUnits="objectBoundingBox" color-interpolation-filters="sRGB">
        <feImage :href="glassRim" x="0" y="0" width="1" height="1" preserveAspectRatio="none" result="rim" />
        <feDisplacementMap in="SourceGraphic" in2="rim" scale=".085" xChannelSelector="R" yChannelSelector="G" />
      </filter>
    </svg>

    <!-- 顶部固定悬浮浮岛系统 -->
    <header
      class="top-toolbar fixed left-0 right-0 z-30 pointer-events-none"
      :class="[
        isMobile ? 'pl-0' : (isSidebarCollapsed ? 'pl-[96px]' : 'pl-[272px]')
      ]"
    >
      <div class="top-toolbar-track glass-surface max-w-[1440px] w-full mx-auto flex items-start justify-between">
        
        <!-- 左侧区域：客户端下载 / 返回按钮 -->
        <div class="toolbar-side flex items-center min-w-[52px] h-11">
          <button
            v-if="isHome"
            @click="openDownloadCenter"
            class="pointer-events-auto h-11 px-3.5 rounded-full flex items-center gap-1.5 glass-action group cursor-pointer"
            title="下载客户端 App"
          >
            <span class="material-symbols-outlined text-lg text-[var(--md-sys-color-primary)]">
              download
            </span>
            <span class="text-xs font-bold hidden sm:inline">下载客户端</span>
          </button>

          <button
            v-else
            @click="handleBack"
            class="pointer-events-auto h-11 px-3.5 rounded-full flex items-center gap-1.5 glass-action group cursor-pointer"
            title="返回上一级"
          >
            <span class="material-symbols-outlined text-lg transition-transform group-hover:-translate-x-0.5">
              arrow_back_ios_new
            </span>
            <span class="text-xs font-bold hidden sm:inline">返回</span>
          </button>
        </div>

        <!-- 中间：灵动岛音乐与路由标题 -->
        <div class="toolbar-island pointer-events-auto flex-1 flex items-start justify-center relative h-11 mx-2">
          <DynamicIslandMusic
            :current-title="currentRouteTitle"
            :is-home="isHome"
            :is-dark="isDark"
          />
        </div>

        <!-- 右侧区域：主题切换与用户头像 -->
        <div class="toolbar-side pointer-events-auto min-w-[52px] flex justify-end h-11 items-center">
          <div
            class="h-11 px-2.5 rounded-full flex items-center gap-2 glass-action"
          >
            <button
              @click="toggleTheme"
              class="w-7 h-7 rounded-full flex items-center justify-center opacity-70 hover:opacity-100 hover:bg-white/10 transition-all active:scale-90"
              :title="isDark ? '切换亮色' : '切换暗色'"
            >
              <span class="material-symbols-outlined text-base">
                {{ isDark ? 'light_mode' : 'dark_mode' }}
              </span>
            </button>

            <span class="w-[1px] h-3.5 bg-[var(--md-sys-color-outline-variant)]/20"></span>

            <UserAccountPopover />
          </div>
        </div>
      </div>
    </header>

    <!-- 🌟 侧栏与底栏自适应容器 (严格修复为 navItems) -->
    <nav
      class="unified-adaptive-shell"
      :class="isMobile ? 'shell-mobile-dock' : (isSidebarCollapsed ? 'shell-desktop-rail' : 'shell-desktop-drawer')"
      aria-label="主导航"
    >
      <div
        v-if="!isMobile"
        class="w-full flex items-center px-1 mb-4 shrink-0"
        :class="isSidebarCollapsed ? 'flex-col gap-2' : 'justify-between h-12'"
      >
        <div class="flex items-center gap-3 overflow-hidden">
          <div class="w-11 h-11 shrink-0 rounded-[18px] bg-[var(--md-sys-color-primary-container)] text-[var(--md-sys-color-on-primary-container)] flex items-center justify-center shadow-sm">
            <img :src="configStore.siteLogo" alt="" class="size-full object-contain rounded-xl">
          </div>
          <div
            class="flex flex-col overflow-hidden transition-all duration-300 ease-[cubic-bezier(0.2,0,0,1)]"
            :class="isSidebarCollapsed ? 'opacity-0 -translate-x-4 w-0 pointer-events-none' : 'opacity-100 translate-x-0 w-auto'"
          >
            <span class="text-base font-extrabold tracking-tight text-[var(--md-sys-color-primary)] whitespace-nowrap">
              {{ configStore.siteTitle }}
            </span>
            <span class="text-[11px] opacity-60 whitespace-nowrap">
              {{ userStore.userConfig?.currency || 'USD' }} 结算区
            </span>
          </div>
        </div>

        <button
          type="button"
          @click="isSidebarCollapsed = !isSidebarCollapsed"
          :aria-label="isSidebarCollapsed ? '展开侧栏' : '收起侧栏'"
          :aria-expanded="!isSidebarCollapsed"
          class="w-8 h-8 rounded-full flex items-center justify-center opacity-50 hover:opacity-100 hover:bg-[var(--md-sys-color-surface-container-high)] transition-all"
        >
          <span class="material-symbols-outlined text-lg transition-transform duration-300" :class="{ 'rotate-180': isSidebarCollapsed }">
            menu_open
          </span>
        </button>
      </div>

      <!-- 移动端底栏液态透镜 -->
      <div v-if="isMobile" class="liquid-lens-container" :class="{ 'lens-idle': activeIndex < 0 }" aria-hidden="true">
        <div class="liquid-lens-slider" :style="liquidLensStyle">
          <div :key="activeIndex" class="dock-indicator"></div>
        </div>
      </div>

      <!-- 导航列表 -->
      <div
        class="nav-destinations w-full h-full flex relative z-10"
        :class="isMobile ? 'flex-row items-center justify-around' : 'flex-col gap-1.5 flex-1'"
      >
        <div
          v-for="item in visibleNavItems"
          :key="item.name"
          class="relative flex-1 md:flex-none h-full md:h-12 flex items-center justify-center"
        >
          <button
            @click="router.push(item.path)"
            class="nav-tab-item group relative flex items-center font-medium transition-all duration-300 active:scale-95 cursor-pointer w-full"
            :class="[
              isMobile 
                ? 'flex-col justify-center h-full py-1 gap-0.5' 
                : (isSidebarCollapsed ? 'justify-center h-12 px-0 rounded-full' : 'h-12 px-4 gap-4 rounded-full'),
              activePath === item.path
                ? (isMobile ? 'text-[var(--md-sys-color-primary)] font-bold' : 'bg-[var(--md-sys-color-primary-container)] text-[var(--md-sys-color-on-primary-container)] shadow-sm')
                : 'text-[var(--md-sys-color-on-surface-variant)]'
            ]"
            :aria-current="activePath === item.path ? 'page' : undefined"
          >
            <span class="material-symbols-outlined shrink-0 text-2xl" aria-hidden="true">{{ item.icon }}</span>
            <span v-if="!isMobile" class="whitespace-nowrap tracking-wide text-sm">{{ item.name }}</span>
            <span v-if="isMobile" class="text-[10px] leading-tight text-center tracking-tight font-medium">{{ item.name }}</span>

            <!-- 角标 -->
            <span
              v-if="item.badge && item.badge > 0"
              class="bg-red-500 text-white text-[10px] px-1.5 py-0.2 rounded-full font-bold shadow-sm"
              :class="isMobile ? 'absolute top-1 right-2' : 'ml-auto'"
            >
              {{ item.badge }}
            </span>
          </button>


        </div>
      </div>

      <ClashSidebarWidget v-if="!isMobile" :is-collapsed="isSidebarCollapsed" class="mb-2" />

      <!-- 退出登录 -->
      <div
        v-if="!isMobile"
        class="w-full pt-4 border-t border-[var(--md-sys-color-outline-variant)]/10 shrink-0"
      >
        <button
          @click="userStore.logout"
          class="w-full flex items-center h-12 rounded-full opacity-60 hover:opacity-100 hover:bg-red-500/10 hover:text-red-500 transition-all duration-200"
          :class="isSidebarCollapsed ? 'justify-center px-0' : 'px-4 gap-4'"
        >
          <span class="material-symbols-outlined text-2xl shrink-0">logout</span>
          <span
            class="whitespace-nowrap text-sm transition-all duration-300"
            :class="isSidebarCollapsed ? 'opacity-0 -translate-x-3 w-0 overflow-hidden' : 'opacity-100 translate-x-0 w-auto'"
          >
            退出登录
          </span>
        </button>
      </div>
    </nav>

    <!-- 主体视口容器 -->
    <div
      class="main-content-viewport flex-1 flex flex-col min-w-0 min-h-screen transition-[padding] duration-500 ease-[cubic-bezier(0.34,1.4,0.64,1)]"
      :class="[
        isMobile ? 'pl-0' : (isSidebarCollapsed ? 'pl-[96px]' : 'pl-[272px]')
      ]"
    >
      <main class="dashboard-content flex-1 max-w-[1440px] w-full mx-auto relative">
        <PwaControls />
        <RouterView v-slot="{ Component, route: currentRoute }">
          <Transition :name="isBackNav ? 'page-slide-back' : 'page-slide-forward'" mode="out-in">
            <component :is="Component" :key="currentRoute.path" />
          </Transition>
        </RouterView>
      </main>

      <GlobalFooterInjector />
    </div>

    <!-- 悬浮活动 FAB 按钮 -->
    <Transition name="fade-spring">
      <button
        v-if="showActivityFloatingWidget"
        @click="$router.push('/activities')"
        class="activity-floating-fab flex items-center justify-center cursor-pointer select-none"
        title="查看进行中的福利活动"
      >
        <span class="material-symbols-outlined text-2xl" aria-hidden="true">
          celebration
        </span>
      </button>
    </Transition>
  </div>
</template>


<style scoped>
.shell-glass-filter {
  position: absolute;
  inline-size: 0;
  block-size: 0;
  pointer-events: none;
}
.top-toolbar {
  top: max(10px, env(safe-area-inset-top));
  transition: padding .38s var(--md-motion-standard);
}
.top-toolbar-track {
  position: relative;
  isolation: isolate;
  min-height: 58px;
  width: calc(100% - 2 * var(--page-gutter));
  padding: 7px;
  border-radius: 34px;
}
.main-content-viewport { transition: padding .38s var(--md-motion-standard); }

/* Liquid Glass UI's clear layer sits behind the controls. The dock's lens is a separate layer. */
.glass-surface, .shell-mobile-dock {
  --glass-fill: rgb(247 249 255 / 66%);
  --glass-rim: rgb(255 255 255 / 91%);
  --glass-rim-shade: rgb(91 104 146 / 26%);
  --glass-sheen: rgb(255 255 255 / 80%);
  --glass-shadow: rgb(27 34 63 / 26%);
  --glass-control-fill: rgb(255 255 255 / 50%);
  color: var(--md-sys-color-on-surface);
}

.glass-surface::before, .shell-mobile-dock::before {
  content: '';
  position: absolute;
  z-index: -1;
  inset: 0;
  pointer-events: none;
  border-radius: inherit;
  background:
    radial-gradient(ellipse at 16% -90%, var(--glass-sheen), transparent 67%),
    radial-gradient(ellipse at 85% 175%, var(--glass-sheen), transparent 67%),
    var(--glass-fill);
  box-shadow: inset 0 1px 1px var(--glass-rim), inset 0 -1px 1px var(--glass-rim-shade),
    inset 0 0 0 1px var(--glass-rim-shade), 0 12px 38px -18px var(--glass-shadow), 0 2px 8px -4px var(--glass-shadow);
  -webkit-backdrop-filter: blur(8px) saturate(150%);
  backdrop-filter: blur(8px) saturate(150%);
}

@supports (backdrop-filter: url("#aether-glass-refraction")) {
  .glass-surface::before, .shell-mobile-dock::before {
    backdrop-filter: blur(5px) saturate(165%) url("#aether-glass-refraction");
  }
}

:global(.dark .glass-surface), :global(.dark .shell-mobile-dock) {
  --glass-fill: rgb(27 29 40 / 65%);
  --glass-rim: rgb(224 231 255 / 35%);
  --glass-rim-shade: rgb(150 167 234 / 17%);
  --glass-sheen: rgb(200 216 255 / 23%);
  --glass-shadow: rgb(0 0 0 / 70%);
  --glass-control-fill: rgb(211 222 255 / 9%);
}

.glass-action {
  background: var(--glass-control-fill);
  box-shadow: inset 0 1px 0 color-mix(in srgb, var(--glass-rim) 72%, transparent);
}

button.glass-action {
  transition: scale .36s var(--md-motion-press), border-radius .32s var(--md-motion-press), background-color .2s;
}
button.glass-action:active { scale: .95; border-radius: 16px; }
button.glass-action:hover { background-color: color-mix(in srgb, var(--md-sys-color-primary-container) 70%, transparent); }

.unified-adaptive-shell {
  position: fixed;
  z-index: 35;
  display: flex;
  box-sizing: border-box;
  transition: width .35s var(--md-motion-standard), border-radius .35s var(--md-motion-standard);
}

.shell-mobile-dock {
  inset: auto 0 max(12px, env(safe-area-inset-bottom));
  width: min(470px, calc(100% - 24px));
  margin-inline: auto;
  min-height: 64px;
  border-radius: var(--md-sys-shape-corner-full);
  isolation: isolate;
  align-items: center;
  padding: 4px 5px;
}

.shell-desktop-rail, .shell-desktop-drawer {
  inset: 16px auto 16px 16px;
  flex-direction: column;
  justify-content: space-between;
  padding: 16px 10px;
  border-radius: var(--md-sys-shape-corner-extra-large-increased);
  background: var(--md-sys-color-surface-container);
}

.shell-desktop-rail { width: 80px; }
.shell-desktop-drawer { width: 256px; padding-inline: 14px; }
.shell-desktop-rail .nav-tab-item span:not(.material-symbols-outlined) { display: none; }

.liquid-lens-container {
  position: absolute;
  inset: 4px 5px;
  pointer-events: none;
  transition: opacity .14s ease;
}
.liquid-lens-container.lens-idle { opacity: 0; }
.liquid-lens-slider {
  height: 100%;
  padding: 1px 3px;
  transition: transform .47s var(--md-motion-press);
}
.dock-indicator {
  position: relative;
  width: 100%;
  height: 100%;
  border-radius: var(--md-sys-shape-corner-full);
  background: var(--md-sys-color-primary-container);
  box-shadow: inset 0 0 0 1px var(--glass-rim-shade);
  animation: dock-settle .53s both;
}
.dock-indicator::after {
  content: '';
  position: absolute;
  inset: 0;
  border-radius: inherit;
  background:
    radial-gradient(ellipse at 20% 0%, var(--glass-sheen), transparent 65%),
    radial-gradient(ellipse at 80% 110%, var(--glass-sheen), transparent 60%);
  box-shadow: inset 0 1px 1px var(--glass-rim), inset 0 -1px 1px var(--glass-rim-shade), 0 4px 12px -5px var(--glass-shadow);
  -webkit-backdrop-filter: brightness(1.1) saturate(115%);
  backdrop-filter: brightness(1.1) saturate(115%);
  animation: dock-lens-light .67s both;
}

@supports (backdrop-filter: url("#aether-glass-refraction")) {
  .dock-indicator::after {
    backdrop-filter: brightness(1.15) saturate(130%) url("#aether-glass-refraction");
  }
}

@keyframes dock-settle {
  0% { background: color-mix(in srgb, var(--glass-fill) 50%, transparent); scale: .94 .83; }
  38% { background: color-mix(in srgb, var(--glass-fill) 58%, transparent); scale: 1.14 1.04; }
  78% { scale: .985 .985; }
  100% { background: var(--md-sys-color-primary-container); scale: 1; }
}
@keyframes dock-lens-light {
  0% { opacity: .45; }
  18% { opacity: 1; }
  100% { opacity: .18; }
}

.nav-tab-item {
  min-height: 48px;
  border-radius: var(--md-sys-shape-corner-full);
  transition: transform .25s var(--md-motion-press), background-color .17s, color .17s;
}
.nav-tab-item:hover { background-color: color-mix(in srgb, var(--md-sys-color-primary) 8%, transparent); }
.nav-tab-item[aria-current="page"] { color: var(--md-sys-color-on-primary-container); }
.shell-desktop-rail .nav-tab-item[aria-current="page"],
.shell-desktop-drawer .nav-tab-item[aria-current="page"] { background: var(--md-sys-color-primary-container); }
@media (min-width: 768px) {
  .nav-destinations {
    overflow-y: auto;
    min-height: 0;
    padding: 3px;
    scrollbar-width: thin;
    scrollbar-color: transparent transparent;
  }
  .nav-destinations:is(:hover, :focus-within) {
    scrollbar-color: var(--md-sys-color-outline-variant) transparent;
  }
}
@media (max-width: 767px) {
  .top-toolbar-track {
    width: calc(100% - 2 * max(8px, env(safe-area-inset-left), env(safe-area-inset-right)));
    padding-inline: 6px;
  }
  .toolbar-side { min-width: 44px; }
  .toolbar-island { margin-inline: 3px; }
  .glass-action { gap: 4px; padding-inline: 8px; }
  .shell-mobile-dock .nav-tab-item { height: 52px; font-weight: 630; }
  .shell-mobile-dock .nav-tab-item[aria-current="page"] .material-symbols-outlined { transform: scale(1.08); }
  .shell-mobile-dock .nav-tab-item span:not(.material-symbols-outlined) { font-size: clamp(8px, 2.65vw, 11px); }
}

.page-slide-forward-enter-active, .page-slide-back-enter-active {
  transition: opacity .19s, transform .29s var(--md-motion-standard);
}
.page-slide-forward-leave-active, .page-slide-back-leave-active {
  transition: opacity .12s, transform .16s var(--md-motion-standard);
}
.page-slide-forward-enter-from, .page-slide-back-leave-to { opacity: 0; transform: translateX(16px); }
.page-slide-back-enter-from, .page-slide-forward-leave-to { opacity: 0; transform: translateX(-16px); }

.fade-spring-enter-active, .fade-spring-leave-active {
  transition: opacity .18s, transform .24s var(--md-motion-press);
}
.fade-spring-enter-from, .fade-spring-leave-to { opacity: 0; transform: scale(.85); }
.activity-floating-fab {
  position: fixed;
  bottom: calc(92px + env(safe-area-inset-bottom));
  right: max(20px, env(safe-area-inset-right));
  z-index: 36;
  width: 56px;
  height: 56px;
  border-radius: 16px;
  background: var(--md-sys-color-tertiary-container);
  color: var(--md-sys-color-on-tertiary-container);
  box-shadow: 0 6px 16px -10px var(--md-sys-color-shadow);
}
.activity-floating-fab:active { scale: .94; }

@supports not (backdrop-filter: blur(2px)) {
  .glass-surface::before, .shell-mobile-dock::before { background: var(--md-sys-color-surface-container-high); }
}
@media (prefers-reduced-transparency: reduce) {
  .glass-surface::before, .shell-mobile-dock::before {
    -webkit-backdrop-filter: none;
    backdrop-filter: none;
    background: var(--md-sys-color-surface-container-high);
  }
  .dock-indicator::after { display: none; }
}
@media (forced-colors: active) {
  .glass-surface::before, .shell-mobile-dock::before {
    border: 1px solid ButtonText;
    background: Canvas;
    backdrop-filter: none;
  }
  .dock-indicator { outline: 2px solid Highlight; }
}
@media (prefers-reduced-motion: reduce) {
  .top-toolbar, .main-content-viewport, .unified-adaptive-shell, .nav-tab-item, .liquid-lens-slider,
  button.glass-action, .page-slide-forward-enter-active, .page-slide-forward-leave-active,
  .page-slide-back-enter-active, .page-slide-back-leave-active, .fade-spring-enter-active, .fade-spring-leave-active {
    transition: none;
  }
  .dock-indicator, .dock-indicator::after { animation: none; }
}
</style>
