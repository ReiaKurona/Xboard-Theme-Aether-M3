<script setup lang="ts">
import { RouterView } from 'vue-router'
import GlobalLoadingBar from './components/common/GlobalLoadingBar.vue'
</script>

<template>
  <GlobalLoadingBar />

  <!-- 页面主路由 -->
  <RouterView />
</template>

<style>
html, body, #app {
  width: 100%;
  min-height: 100vh;
  margin: 0;
  padding: 0;
}
</style>
