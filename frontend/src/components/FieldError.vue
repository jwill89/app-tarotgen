<script setup lang="ts">
/**
 * What is wrong with one form field, beside it. useFormErrors() holds the
 * messages and ties each control to its own (`control()`).
 */
defineProps<{
  /** The id of the control the message is about. */
  control: string
  /** The message; nothing shows without one. */
  message: string | undefined
}>()
</script>

<template>
  <p v-if="message" :id="control + '-error'" class="help is-danger" role="alert">{{ message }}</p>
</template>
