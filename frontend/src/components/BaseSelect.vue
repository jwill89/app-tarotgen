<script setup lang="ts" generic="T extends string | number">
/**
 * Single-select dropdown built on Reka UI's Select, styled to match the app's
 * comboboxes. Drop-in replacement for a Bulma `<div class="select"><select>`:
 * pass `options` ([{ value, label, disabled? }]) and use v-model. The listbox is
 * portaled to <body>, so its styling lives in the global .myst-select* rules.
 * `T` (the options' values) is inferred, and v-model is only ever set to one of
 * them: null, for nothing chosen yet, is the caller's to start from.
 *
 *   <BaseSelect v-model="systemId" :options="systems" placeholder="Choose a system" />
 */
import { byPrefixAndName } from '@/fontawesome'
import {
  SelectRoot,
  SelectTrigger,
  SelectValue,
  SelectIcon,
  SelectPortal,
  SelectContent,
  SelectViewport,
  SelectItem,
  SelectItemIndicator,
  SelectItemText,
} from 'reka-ui'

interface SelectOption {
  value: T
  label: string
  disabled?: boolean
}

const props = defineProps<{
  modelValue: T | null
  options: SelectOption[]
  placeholder?: string
  disabled?: boolean
  ariaLabel?: string
  /** Put on the trigger button, so a `<label for>` names the select. */
  id?: string
}>()

const emit = defineEmits<{ 'update:modelValue': [value: T] }>()

// Reka hands back the value of the option picked, the one already chosen
// included. Its type adds the null it is given for nothing chosen.
function onUpdate(value: T | null): void {
  if (value !== null && value !== props.modelValue) {
    emit('update:modelValue', value)
  }
}
</script>

<template>
  <SelectRoot :model-value="modelValue" :disabled="disabled" @update:model-value="onUpdate">
    <SelectTrigger :id="id" class="myst-select" :aria-label="ariaLabel">
      <SelectValue :placeholder="placeholder ?? 'Select…'" />
      <SelectIcon class="myst-select__icon">
        <FontAwesomeIcon :icon="byPrefixAndName.fas['chevron-down']" />
      </SelectIcon>
    </SelectTrigger>
    <SelectPortal>
      <SelectContent class="myst-select__content" position="popper" :side-offset="4">
        <SelectViewport class="myst-select__viewport">
          <SelectItem
            v-for="opt in options"
            :key="String(opt.value)"
            :value="opt.value"
            :disabled="opt.disabled"
            class="myst-select__item"
          >
            <SelectItemText>{{ opt.label }}</SelectItemText>
            <SelectItemIndicator class="myst-select__check">
              <FontAwesomeIcon :icon="byPrefixAndName.fas['check']" />
            </SelectItemIndicator>
          </SelectItem>
        </SelectViewport>
      </SelectContent>
    </SelectPortal>
  </SelectRoot>
</template>
