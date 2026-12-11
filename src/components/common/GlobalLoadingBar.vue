<script setup lang="ts">
import { isBarVisible } from '../../utils/loadingBar'
</script>

<template>
  <Teleport to="body">
    <Transition name="navigation-progress">
      <div v-if="isBarVisible" class="global-top-loading-system" role="progressbar" aria-label="正在切换页面">
        <div class="navigation-progress-fill"></div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.global-top-loading-system {
  position: fixed;
  z-index: 100;
  inset: 0 0 auto;
  height: 2px;
  overflow: hidden;
  pointer-events: none;
}

.navigation-progress-fill {
  width: 38%;
  height: 100%;
  border-radius: 1px;
  background: var(--md-sys-color-primary);
  animation: navigation-sweep 1.05s cubic-bezier(.42, 0, .58, 1) infinite;
}

.navigation-progress-enter-active,
.navigation-progress-leave-active {
  transition: opacity .15s ease;
}

.navigation-progress-enter-from,
.navigation-progress-leave-to {
  opacity: 0;
}

@keyframes navigation-sweep {
  from { transform: translateX(-100%); }
  to { transform: translateX(280%); }
}

@media (prefers-reduced-motion: reduce) {
  .navigation-progress-fill {
    width: 100%;
    animation: none;
  }
}
</style>
