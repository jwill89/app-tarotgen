<script setup lang="ts">
/**
 * What a page or panel shows in place of something that couldn't be loaded:
 * what failed, and a button that tries again. An empty list has its own message,
 * so a failure never reads as "you have none".
 */
defineProps<{
  /** What couldn't be loaded, and why where the server said. */
  message: string
  /** Whether a retry is under way: the button shows it and waits. */
  loading?: boolean
}>()

const emit = defineEmits<{
  /** The reader asked to load it again. */
  retry: []
}>()
</script>

<template>
  <div class="notification is-danger is-light" role="alert">
    <p class="mb-3">{{ message }}</p>
    <button
      type="button"
      class="button is-small"
      :class="{ 'is-loading': loading }"
      :disabled="loading"
      @click="emit('retry')"
    >
      Try again
    </button>
  </div>
</template>
