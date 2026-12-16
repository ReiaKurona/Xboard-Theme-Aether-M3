<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { formatRate, formatRateNumber, useRateStatusStore } from '../../stores/rateStatus'

const props = defineProps<{ serverNames: ReadonlyMap<number, string> }>()

const store = useRateStatusStore()
const selectedId = ref<number>()
const selected = computed(() => store.rows.find(server => server.node_id === selectedId.value))
const formatTime = (time: number) => new Date(time * 1000).toLocaleString('zh-CN')
const message = computed(() => {
  if (store.loading) return '正在查询当前账号的限速状态…'
  switch (store.status) {
    case undefined: return '当前账号暂无适用的动态限速记录。'
    case 404: return '站点暂未提供限速与积分查询。'
    case 429: return '查询过于频繁，请稍后刷新。'
    default: return '暂时无法读取限速与积分，请稍后重试。'
  }
})

watch(() => store.rows, () => {
  if (!selected.value) selectedId.value = store.representative?.node_id
}, { immediate: true })
onMounted(() => store.refresh())
</script>

<template>
  <section class="m3-surface rounded-[32px] bg-[var(--md-sys-color-surface-container)] p-5 sm:p-7" aria-labelledby="rate-status-title">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <h2 id="rate-status-title" class="flex items-center gap-2 text-xl font-black tracking-tight">
        <span class="material-symbols-outlined text-[var(--md-sys-color-primary)]" aria-hidden="true">speed</span>
        限速与积分
      </h2>
      <button
        type="button"
        class="flex items-center gap-1.5 rounded-full bg-[var(--md-sys-color-primary-container)] px-4 py-2 text-xs font-bold text-[var(--md-sys-color-on-primary-container)] disabled:opacity-50"
        :disabled="store.loading"
        @click="store.refresh(true)"
      >
        <span class="material-symbols-outlined text-base" aria-hidden="true">refresh</span>
        {{ store.loading ? '查询中' : '刷新' }}
      </button>
    </header>

    <p v-if="!store.rows.length" role="status" class="mt-4 text-sm text-[var(--md-sys-color-on-surface-variant)]">
      {{ message }}
    </p>

    <div v-if="selected" class="mt-4 space-y-4" :aria-busy="store.loading">
      <label class="flex min-w-0 flex-col gap-1.5 text-sm font-semibold sm:max-w-md">
        服务器
        <select v-model="selectedId" class="w-full rounded-xl border border-[var(--md-sys-color-outline-variant)] bg-[var(--md-sys-color-surface-container-lowest)] px-3 py-2.5 text-sm text-[var(--md-sys-color-on-surface)]">
          <option v-for="server in store.rows" :key="server.node_id" :value="server.node_id">
            {{ props.serverNames.get(server.node_id) || '服务器 #' + server.node_id }}
          </option>
        </select>
      </label>

      <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
        <div class="rate-metric">
          <dt>网络突发积分</dt>
          <dd>{{ formatRateNumber(selected.credit) }} / {{ selected.credit_max }}</dd>
          <meter
            class="mt-1.5 w-full accent-[var(--md-sys-color-primary)]"
            aria-label="剩余积分"
            :min="selected.credit_min"
            :max="selected.credit_max"
            :value="selected.credit"
          ></meter>
        </div>
        <div class="rate-metric">
          <dt>生效限速</dt>
          <dd>{{ selected.limit_mbps === null ? '无限速' : formatRate(selected.limit_mbps) }}</dd>
        </div>
        <div class="rate-metric">
          <dt>动态限速</dt>
          <dd>{{ selected.dynamic_limit_mbps === null ? '未触发' : formatRate(selected.dynamic_limit_mbps) }}</dd>
          <span v-if="selected.tier" class="text-xs text-[var(--md-sys-color-on-surface-variant)]">第 {{ selected.tier }} 档</span>
        </div>
        <div class="rate-metric">
          <dt>服务器额定速率</dt>
          <dd>{{ formatRate(selected.node_budget_mbps) }}</dd>
        </div>
      </dl>

      <p class="text-xs leading-relaxed text-[var(--md-sys-color-on-surface-variant)]">
        <template v-if="selected.sampled_at !== null">
          上报区间均速 · 上传 {{ formatRate(selected.upload_mbps) }} · 下载 {{ formatRate(selected.download_mbps) }} · {{ formatTime(selected.sampled_at) }}
        </template>
        <template v-else>暂时没有该服务器的近期采样。</template>
      </p>
    </div>
  </section>
</template>

<style scoped>
.rate-metric {
  display: flex;
  flex-direction: column;
  gap: .25rem;
  min-inline-size: 0;
  padding: .75rem;
  border-radius: 18px;
  background: var(--md-sys-color-surface-container-high);
}
.rate-metric dt {
  font-size: .75rem;
  color: var(--md-sys-color-on-surface-variant);
}
.rate-metric dd {
  font-weight: 800;
  font-variant-numeric: tabular-nums;
}
</style>
