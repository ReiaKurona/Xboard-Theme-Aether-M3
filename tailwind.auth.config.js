import config from './tailwind.config.js'

export default {
  ...config,
  content: [
    './src/views/auth/*.vue',
    './src/components/auth/*.vue',
    './src/components/common/CaptchaBox.vue',
    './src/components/common/GlobalLoadingBar.vue',
  ],
}
