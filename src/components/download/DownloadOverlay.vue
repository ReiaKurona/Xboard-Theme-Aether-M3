<script setup lang="ts">
import '@material/web/button/filled-button.js'
import '@material/web/progress/circular-progress.js'

defineProps<{
  status: string
  percent: number
  indeterminate: boolean
  complete: boolean
  downloadedChunks: number
  decryptedChunks: number
  totalChunks: number
}>()

defineEmits(['close'])
</script>

<template>
  <Teleport to="body">
    <div class="fixed bottom-24 right-4 z-[120] w-[calc(100%-2rem)] max-w-sm sm:right-6 md:bottom-6">
      <section aria-label="下载进度" class="m3-surface rounded-[28px] bg-[var(--md-sys-color-surface-container)] text-[var(--md-sys-color-on-surface)] shadow-2xl flex flex-col gap-4 border border-[var(--md-sys-color-outline-variant)]/30 p-5">
        <div class="flex items-center gap-4">
          <div class="relative w-20 h-20 flex items-center justify-center">
            <md-circular-progress
              v-if="!complete"
              :indeterminate="indeterminate"
              :value="percent / 100"
              class="w-full h-full"
              style="--md-circular-progress-size: 76px;"
            ></md-circular-progress>
            <span v-else class="material-symbols-outlined text-5xl text-emerald-500" aria-hidden="true">check_circle</span>
            <span v-if="!indeterminate && !complete" class="absolute text-xs font-bold tabular-nums text-[var(--md-sys-color-primary)]">
              {{ percent }}%
            </span>
          </div>

          <div role="status">
            <h3 class="text-sm font-bold">{{ status }}</h3>
            <span v-if="complete" class="mt-1 block text-xs opacity-70">100%</span>
          </div>
        </div>

        <div v-if="!complete" class="flex flex-col gap-2 px-3 py-3 rounded-2xl bg-[var(--md-sys-color-surface-container-high)] text-xs tabular-nums">
          <div class="flex justify-between">
            <span class="opacity-70">已下载</span>
            <b>{{ downloadedChunks }} / {{ totalChunks }} 块</b>
          </div>
          <div class="flex justify-between">
            <span class="opacity-70">已解密</span>
            <b class="text-emerald-500">{{ decryptedChunks }} / {{ totalChunks }} 块</b>
          </div>
        </div>

        <md-filled-button @click="$emit('close')" class="self-end">
          {{ complete ? '关闭' : '后台继续' }}
        </md-filled-button>
      </section>
    </div>
  </Teleport>
</template>
