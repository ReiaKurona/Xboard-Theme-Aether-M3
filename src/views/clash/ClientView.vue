<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink, RouterView } from 'vue-router'
import { useClashStore } from '../../stores/clash'

const client = useClashStore()
const connectionFailed = ref(false)
const sections = [
  { name: 'ClashOverview', label: '概览', icon: 'monitoring' },
  { name: 'Proxies', label: '线路', icon: 'alt_route' },
  { name: 'ClashConnections', label: '实时连接', icon: 'sync_alt' },
  { name: 'ClashRules', label: '分流规则', icon: 'rule' },
  { name: 'ClashLogs', label: '运行日志', icon: 'description' },
  { name: 'ClashSettings', label: '设置', icon: 'settings' },
  { name: 'ReiaSubscription', label: '配置链接', icon: 'link' },
]

async function connect() {
  connectionFailed.value = false
  connectionFailed.value = !await client.connectByUser()
}
</script>

<template>
  <div class="clash-page" data-local-client>
    <section class="clash-surface grid gap-4">
      <div class="clash-toolbar justify-between">
        <div>
          <h1 class="clash-heading">本机客户端</h1>
          <p class="clash-muted mt-1 text-sm" role="status">
            {{ client.isConnected ? '本机客户端已连接' : client.isProbing ? '正在检测本机客户端…' : '本机客户端尚未连接' }}
          </p>
        </div>
        <button v-if="!client.isConnected" type="button" class="client-link client-link-primary" :disabled="client.isProbing" @click="connect">
          连接本机客户端
        </button>
      </div>
      <p v-if="connectionFailed && !client.isConnected" class="clash-error text-sm" role="alert">请先打开本机客户端，并允许浏览器访问本地网络。</p>
      <nav class="clash-toolbar" aria-label="本机客户端">
        <RouterLink v-for="section in sections" :key="section.name" :to="{ name: section.name }" class="client-link" exact-active-class="client-link-active">
          <span class="material-symbols-outlined" aria-hidden="true">{{ section.icon }}</span>
          {{ section.label }}
        </RouterLink>
      </nav>
    </section>
    <RouterView />
  </div>
</template>

<style scoped>
.client-link {
  display: inline-flex;
  align-items: center;
  gap: .4rem;
  min-height: 44px;
  border-radius: 16px;
  padding: .5rem .85rem;
  background: var(--md-sys-color-surface-container-lowest);
  font-size: .84rem;
  font-weight: 650;
  transition: background-color .18s, color .18s, border-radius .32s var(--m3-motion-spatial);
}
.client-link:hover, .client-link-active {
  border-radius: 28px;
  background: var(--md-sys-color-primary);
  color: var(--md-sys-color-on-primary);
}
.client-link-primary {
  border-radius: 28px;
  background: var(--md-sys-color-primary);
  color: var(--md-sys-color-on-primary);
}
.client-link:disabled { opacity: .55; }
.client-link:active { border-radius: 12px; }
@media (prefers-reduced-motion: reduce) { .client-link { transition: none; } }
</style>
