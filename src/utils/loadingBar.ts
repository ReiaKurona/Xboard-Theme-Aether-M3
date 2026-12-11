import { ref } from 'vue'

export const isBarVisible = ref(false)

// Keep the route indicator brief even when a navigation guard or chunk stalls.
const SHOW_DELAY = 150
const MAX_VISIBLE = 2200
let finishCurrent: (() => void) | undefined

export const loadingBar = {
  start() {
    finishCurrent?.()
    let hideTimer: ReturnType<typeof setTimeout> | undefined
    const showTimer = setTimeout(() => {
      isBarVisible.value = true
      hideTimer = setTimeout(finish, MAX_VISIBLE)
    }, SHOW_DELAY)

    function finish() {
      clearTimeout(showTimer)
      clearTimeout(hideTimer)
      if (finishCurrent === finish) {
        isBarVisible.value = false
        finishCurrent = undefined
      }
    }

    finishCurrent = finish
    return finish
  },
}
