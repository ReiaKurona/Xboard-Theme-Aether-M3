import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { requestPanel } from '../api/client'
import { AUTH_KEY } from '../utils/session'

interface RateStatus {
  node_id: number
  tier: 0 | 1 | 2 | 3
  credit: number
  credit_min: number
  credit_max: number
  node_budget_mbps: number
  upload_mbps: number | null
  download_mbps: number | null
  limit_mbps: number | null
  dynamic_limit_mbps: number | null
  sampled_at: number | null
}

function readStatus(payload: unknown): RateStatus[] {
  if (!payload || typeof payload !== 'object' || !('version' in payload) || payload.version !== 2 ||
      !('data' in payload) || !Array.isArray(payload.data)) {
    throw new Error('Invalid rate status response')
  }
  for (const row of payload.data) {
    if (!row || !Number.isSafeInteger(row.node_id) || row.node_id <= 0 ||
        ![0, 1, 2, 3].includes(row.tier) ||
        ![row.credit, row.credit_min, row.credit_max, row.node_budget_mbps].every(Number.isFinite) ||
        row.credit_min >= row.credit_max || row.credit < row.credit_min || row.credit > row.credit_max ||
        ![row.limit_mbps, row.dynamic_limit_mbps, row.upload_mbps, row.download_mbps, row.sampled_at]
          .every(value => value === null || (Number.isFinite(value) && value >= 0))) {
      throw new Error('Invalid server rate status')
    }
  }
  return payload.data
}

const numberFormat = new Intl.NumberFormat('zh-CN', { maximumFractionDigits: 2 })
export const formatRateNumber = (value: number) => numberFormat.format(value)
export const formatRate = (rate: number | null) => rate === null ? '—' : `${formatRateNumber(rate)} Mbps`

export const useRateStatusStore = defineStore('rate-status', () => {
  const rows = ref<RateStatus[]>([])
  const loading = ref(false)
  const status = ref<number>()
  let account: string | null = null
  let lastSuccess = 0
  let pending: Promise<void> | undefined
  const representative = computed(() => rows.value.reduce<RateStatus | undefined>((chosen, row) =>
    !chosen || row.tier > chosen.tier || (row.tier === chosen.tier && row.credit < chosen.credit)
      ? row : chosen, undefined))
  const lowestCredit = computed(() => rows.value.reduce<RateStatus | undefined>((chosen, row) =>
    !chosen || row.credit < chosen.credit || (row.credit === chosen.credit && row.tier > chosen.tier)
      ? row : chosen, undefined))

  function reset() {
    account = null
    pending = undefined
    lastSuccess = 0
    rows.value = []
    loading.value = false
    status.value = undefined
  }

  async function refresh(force = false) {
    const auth = localStorage.getItem(AUTH_KEY)
    if (account !== auth) reset()
    if (!auth) return
    account = auth
    if (pending) return pending
    if (!force && Date.now() - lastSuccess < 30_000) return
    loading.value = true
    status.value = undefined
    const request = requestPanel(
      (transport, server, authorization, language, signal) => transport.rate_status(server, authorization, language, signal),
      { authenticated: true, timeout: 10000 },
    ).then(payload => {
      if (pending !== request || localStorage.getItem(AUTH_KEY) !== auth) return
      rows.value = readStatus(payload)
      lastSuccess = Date.now()
    }).catch(error => {
      if (pending !== request || localStorage.getItem(AUTH_KEY) !== auth) return
      lastSuccess = 0
      rows.value = []
      status.value = error?.status ?? 0
    }).finally(() => {
      if (pending !== request) return
      pending = undefined
      loading.value = false
    })
    pending = request
    return request
  }

  return { rows, representative, lowestCredit, loading, status, refresh, reset }
})
