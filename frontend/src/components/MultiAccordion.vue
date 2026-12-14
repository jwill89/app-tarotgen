<script setup lang="ts">
/**
 * Reka UI's Accordion with any number of its items open at once. v-model holds
 * the values of the open ones, and the slot takes Reka's own AccordionItems.
 *
 *   <MultiAccordion v-model="open"><AccordionItem value="first">…</AccordionItem></MultiAccordion>
 */
import { AccordionRoot } from 'reka-ui'

const open = defineModel<string[]>({ required: true })

// Reka gives both kinds of accordion one type for what they hand back. A lone
// value or undefined is the single kind's; type="multiple" always hands back a
// list (changeModelValue in Reka's useSingleOrMultipleValue).
function onUpdate(value: string | string[] | undefined): void {
  if (Array.isArray(value)) {
    open.value = value
  }
}
</script>

<template>
  <AccordionRoot type="multiple" :model-value="open" @update:model-value="onUpdate">
    <slot />
  </AccordionRoot>
</template>
