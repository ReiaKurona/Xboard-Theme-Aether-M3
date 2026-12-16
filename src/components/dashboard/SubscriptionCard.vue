<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useUserStore, formatBytes } from '../../stores/user'
import { formatRate, formatRateNumber, useRateStatusStore } from '../../stores/rateStatus'
import '@material/web/button/filled-button.js'
import '@material/web/button/filled-tonal-button.js'

const router = useRouter()
const userStore = useUserStore()
const rateStore = useRateStatusStore()
const copied = ref(false)

const isLoading = computed(() => userStore.loading && !userStore.subscribeInfo)

const planStatusDescription = computed(() => {
  const sub = userStore.subscribeInfo
  if (!sub) return '暂无生效套餐'

  const expiresAt = Number(sub.expired_at)
  const resetDay = sub.reset_day
  const expiry = Number.isFinite(expiresAt) && expiresAt > 0
    ? `将于 ${new Date(expiresAt * 1000).toLocaleDateString()} 到期`
    : '长期有效'
  return typeof resetDay === 'number' && Number.isFinite(resetDay) ? `${expiry} · ${resetDay} 天后重置流量` : expiry
})

const copySubscribeUrl = async () => {
  const url = userStore.subscribeInfo?.subscribe_url
  if (!url) return
  await navigator.clipboard.writeText(url)
  copied.value = true
  setTimeout(() => { copied.value = false }, 2000)
}

onMounted(() => rateStore.refresh())

</script>

<!-- eslint-disable vue/no-deprecated-slot-attribute -->
<template>
  <div class="m3-surface m3-feature plan-feature h-full p-6 sm:p-8 rounded-[32px] bg-[var(--md-sys-color-surface-container)] shadow-sm flex flex-col justify-between select-none relative overflow-hidden">
    
    <div v-if="isLoading" class="flex flex-col gap-5 animate-pulse py-2">
      <div class="flex flex-col gap-2">
        <div class="w-20 h-4 rounded-full bg-white/10"></div>
        <div class="w-36 h-9 rounded-2xl bg-white/15 mt-1"></div>
      </div>
      <div class="w-full h-3 rounded-full bg-white/10 mt-4"></div>
    </div>

    <template v-else>
      <div>
        <div class="flex items-center justify-between mb-2">
          <span class="text-xs font-bold text-[var(--md-sys-color-primary)]">我的套餐</span>

          <span v-if="userStore.subscribeInfo?.plan?.transfer_enable != null" class="text-xs font-medium text-[var(--md-sys-color-on-surface-variant)] font-mono">
            {{ userStore.subscribeInfo?.plan?.transfer_enable }} GB 计划
          </span>
        </div>

        <h2 class="text-3xl font-black tracking-tight text-[var(--md-sys-color-on-surface)]">
          {{ userStore.subscribeInfo?.plan?.name || '暂无生效套餐' }}
        </h2>
        <p class="text-xs sm:text-sm opacity-70 mt-1">
          {{ planStatusDescription }}
        </p>

        <div class="my-4">
          <div class="flex items-center gap-3">
            <div class="traffic-meter" role="progressbar" aria-label="套餐用量" :aria-valuenow="userStore.trafficPercent" aria-valuemin="0" aria-valuemax="100">
              <div
                class="traffic-meter-value"
                :style="{ width: `${userStore.trafficPercent}%` }"
              ></div>
            </div>
            <span class="text-xs font-bold opacity-60 min-w-[45px] text-right font-mono">
              {{ userStore.trafficPercent }}%
            </span>
          </div>

          <div class="flex justify-between items-center text-xs sm:text-sm font-semibold mt-2.5">
            <span>已用 {{ formatBytes(userStore.usedTraffic) }} / 总计 {{ formatBytes(userStore.totalTraffic) }}</span>
            <span v-if="userStore.subscribeInfo?.reset_day != null" class="text-xs font-normal text-[var(--md-sys-color-on-surface-variant)]">
              {{ userStore.subscribeInfo.reset_day }} 天后重置
            </span>
          </div>
        </div>

        <RouterLink
          v-if="rateStore.representative"
          :to="{ name: 'Servers' }"
          class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 rounded-[18px] bg-[var(--md-sys-color-surface-container-high)] px-3.5 py-2.5 text-xs sm:text-sm"
        >
          <span class="flex items-center gap-1.5 font-semibold">
            <span class="material-symbols-outlined text-base text-[var(--md-sys-color-primary)]" aria-hidden="true">speed</span>
            网络突发积分 {{ formatRateNumber(rateStore.representative.credit) }} / {{ rateStore.representative.credit_max }}
          </span>
          <span class="flex items-center gap-1.5 font-medium text-[var(--md-sys-color-on-surface-variant)]">
            <template v-if="rateStore.representative.tier">
              第 {{ rateStore.representative.tier }} 档 · {{ formatRate(rateStore.representative.limit_mbps) }}
            </template>
            <template v-else-if="rateStore.representative.limit_mbps !== null">
              套餐限速 {{ formatRate(rateStore.representative.limit_mbps) }}
            </template>
            <template v-else>未触发限速</template>
            <span class="material-symbols-outlined text-base" aria-hidden="true">chevron_right</span>
          </span>
        </RouterLink>
      </div>

      <!-- 底部操作按钮 -->
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mt-4 pt-4 border-t border-black/5 dark:border-white/5">
        <div class="grid grid-cols-2 sm:flex sm:items-center gap-2.5">
          <md-filled-tonal-button @click="router.push('/plan')" class="w-full sm:w-auto">
            <span class="material-symbols-outlined text-sm" slot="icon">calendar_month</span>
            续费套餐
          </md-filled-tonal-button>

          <md-filled-tonal-button @click="router.push('/knowledge')" class="w-full sm:w-auto">
            <span class="material-symbols-outlined text-sm" slot="icon">menu_book</span>
            查看教程
          </md-filled-tonal-button>
        </div>

        <md-filled-button :disabled="!userStore.subscribeInfo?.subscribe_url" @click="copySubscribeUrl" class="w-full sm:w-auto shrink-0 mt-1 sm:mt-0">
          <span class="material-symbols-outlined text-sm" slot="icon">{{ copied ? 'check' : 'content_copy' }}</span>
          {{ copied ? '已复制链接' : '复制配置链接' }}
        </md-filled-button>
      </div>
    </template>
  </div>
</template>

<style scoped>
.plan-feature {
  isolation: isolate;
  padding: clamp(20px, 3.5vw, 42px);
}
.plan-feature::before {
  position: absolute;
  z-index: -1;
  inset: -38% -12% auto auto;
  inline-size: min(54%, 260px);
  aspect-ratio: 1;
  border-radius: 47% 53% 44% 56%;
  background: color-mix(in srgb, var(--md-sys-color-primary) 16%, transparent);
  clip-path: var(--m3-flower);
  rotate: 18deg;
  pointer-events: none;
  content: '';
}
.plan-feature md-filled-tonal-button {
  --md-filled-tonal-button-container-color: var(--md-sys-color-surface-container-lowest);
  --md-filled-tonal-button-label-text-color: var(--md-sys-color-on-surface);
  --md-filled-tonal-button-icon-color: var(--md-sys-color-primary);
}

.traffic-meter {
  position: relative;
  flex: 1;
  height: 12px;
  overflow: hidden;
  border-radius: 999px;
  background: color-mix(in srgb, var(--md-sys-color-on-primary-container) 20%, var(--md-sys-color-primary-container));
}
.traffic-meter-value {
  position: relative;
  z-index: 1;
  height: 100%;
  border-radius: inherit;
  background: var(--md-sys-color-primary);
  box-shadow: 3px 0 var(--md-sys-color-surface-container);
  transition: width .42s var(--md-motion-standard);
}
.traffic-meter::after { position: absolute; top: 4px; right: 4px; width: 4px; height: 4px; border-radius: 50%; background: var(--md-sys-color-primary); content: ''; }
@media (prefers-reduced-motion: reduce) { .traffic-meter-value { transition: none; } }
</style>
