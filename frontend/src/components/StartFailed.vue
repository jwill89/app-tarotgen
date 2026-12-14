<script setup lang="ts">
/** The whole screen when the app can't start, so the loading screen never spins for good. */
import LoadFailed from './LoadFailed.vue'

function reload(): void {
  window.location.reload()
}
</script>

<template>
  <main class="section">
    <div class="container start-failed">
      <h1 class="title">TarotGen.io Couldn't Load</h1>
      <LoadFailed
        message="Part of the site didn't arrive. Check your connection and try again."
        @retry="reload"
      />
    </div>
  </main>
</template>

<style scoped>
.start-failed.container {
  max-width: 40rem;
}
</style>
