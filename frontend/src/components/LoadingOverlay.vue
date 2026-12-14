<script setup lang="ts">
/** Says what the page is waiting for, and keeps clicks off the page until it is done. */
import { byPrefixAndName } from '@/fontawesome'

defineProps<{
  message?: string
  /** Cover the navigation too: for a save, whose outcome someone who left would never learn. */
  coversNav?: boolean
}>()
</script>

<template>
  <div class="loading-overlay" :class="{ 'covers-nav': coversNav }">
    <div class="has-text-centered">
      <span class="icon is-large has-text-white">
        <FontAwesomeIcon :icon="byPrefixAndName.fas['spinner']" spin size="3x" />
      </span>
      <p class="has-text-white mt-3 is-size-5">{{ message ?? 'Loading...' }}</p>
    </div>
  </div>
</template>
