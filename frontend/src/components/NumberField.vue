<script setup lang="ts">
/**
 * Numeric input with −/+ steppers, built on Reka UI's NumberField. Drop-in for
 * the plain `<input type="number">` fields, with clamping to min/max, keyboard
 * increment, and the mystical styling. Usage:
 *   <NumberField v-model="count" :min="1" :max="78" />
 * The model changes when the field is left or Enter is pressed, never while a
 * number is being typed, and only ever to a number: a field left blank, or with
 * something in it that isn't one, goes back to the number it had.
 */
import { useTemplateRef, type ComponentPublicInstance } from 'vue'
import {
  NumberFieldRoot,
  NumberFieldDecrement,
  NumberFieldInput,
  NumberFieldIncrement,
} from 'reka-ui'

const props = withDefaults(
  defineProps<{
    /** The number it holds: undefined for a field that starts blank, until one is entered. */
    modelValue?: number
    min?: number
    max?: number
    step?: number
    disabled?: boolean
    /** Put on the input, so a `<label for>` names the field. */
    id?: string
    /** The input's name when no `<label for>` points at it. */
    ariaLabel?: string
    /** The input's state and message when what it holds was refused (useFormErrors' `control`). */
    ariaInvalid?: 'true'
    ariaDescribedby?: string
  }>(),
  // min/max are intentionally undefined by default — Reka treats an absent
  // bound as unbounded, so there is no sensible numeric default to supply.
  {
    modelValue: undefined,
    step: 1,
    min: undefined,
    max: undefined,
    id: undefined,
    ariaLabel: undefined,
    ariaInvalid: undefined,
    ariaDescribedby: undefined,
  },
)

const emit = defineEmits<{ 'update:modelValue': [value: number] }>()

// Reka hands back the number each time the field is left, changed or not, and
// undefined for a blank one, which a field only is while it has no number yet.
function onUpdate(value: number | undefined): void {
  if (value !== undefined && value !== props.modelValue) {
    emit('update:modelValue', value)
  }
}

const input = useTemplateRef<ComponentPublicInstance>('input')

/**
 * Put the last number back into a field with no number in it, before Reka reads
 * it (hence the capture phase below). Reka commits a blank field as undefined,
 * which would leave it blank while the model still holds its number, and steps a
 * blank field to the lowest number.
 */
function restoreLastNumber(lastNumber: string): void {
  const el: unknown = input.value?.$el
  if (el instanceof HTMLInputElement && !/\p{Decimal_Number}/u.test(el.value)) {
    el.value = lastNumber
  }
}

/** The keys that commit or step the number, rather than type it. */
const ACTING_KEYS = ['Enter', 'ArrowUp', 'ArrowDown', 'PageUp', 'PageDown']

function onKeydown(event: KeyboardEvent, lastNumber: string): void {
  if (ACTING_KEYS.includes(event.key)) {
    restoreLastNumber(lastNumber)
  }
}
</script>

<template>
  <NumberFieldRoot
    v-slot="{ textValue }"
    :model-value="modelValue"
    :min="min"
    :max="max"
    :step="step"
    :disabled="disabled"
    keep-value-on-unparsable-input
    class="myst-number"
    @update:model-value="onUpdate"
  >
    <NumberFieldDecrement
      class="myst-number__btn"
      aria-label="Decrease"
      @pointerdown.capture="restoreLastNumber(textValue)"
      >−</NumberFieldDecrement
    >
    <NumberFieldInput
      :id="id"
      ref="input"
      class="myst-number__input"
      :aria-label="ariaLabel"
      :aria-invalid="ariaInvalid"
      :aria-describedby="ariaDescribedby"
      @blur.capture="restoreLastNumber(textValue)"
      @keydown.capture="onKeydown($event, textValue)"
    />
    <NumberFieldIncrement
      class="myst-number__btn"
      aria-label="Increase"
      @pointerdown.capture="restoreLastNumber(textValue)"
      >+</NumberFieldIncrement
    >
  </NumberFieldRoot>
</template>

<style scoped>
.myst-number {
  display: inline-flex;
  align-items: stretch;
  height: 2.5em;
  max-width: 100%;
  background: var(--myst-surface-2);
  border: 1px solid var(--myst-control-border);
  border-radius: var(--bulma-radius);
  overflow: hidden;
  transition:
    border-color 0.2s ease,
    box-shadow 0.2s ease;
}

.myst-number:focus-within {
  border-color: var(--myst-focus-ring);
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--myst-focus-ring) 12%, transparent);
}

.myst-number[data-disabled] {
  opacity: 0.55;
}

.myst-number__input {
  width: 3.5em;
  min-width: 0;
  border: 0;
  background: transparent;
  color: var(--myst-text);
  text-align: center;
  font-family: inherit;
  font-size: 1rem;
  font-variant-numeric: tabular-nums;
  appearance: textfield;
}

.myst-number__input:focus {
  outline: none;
}

.myst-number__input::-webkit-inner-spin-button,
.myst-number__input::-webkit-outer-spin-button {
  appearance: none;
  margin: 0;
}

.myst-number__btn {
  flex: none;
  width: 2.4em;
  border: 0;
  background: var(--myst-surface-3);
  color: var(--myst-text-muted);
  cursor: pointer;
  font-size: 1.2rem;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  user-select: none;
  transition:
    background 0.15s ease,
    color 0.15s ease;
}

.myst-number__btn:first-child {
  border-right: 1px solid var(--myst-border);
}

.myst-number__btn:last-child {
  border-left: 1px solid var(--myst-border);
}

.myst-number__btn:hover:not([data-disabled]) {
  background: var(--myst-surface);
  color: var(--myst-gold-bright);
}

.myst-number__btn:focus-visible {
  outline: none;
  color: var(--myst-gold-bright);
  box-shadow: inset 0 0 0 2px color-mix(in srgb, var(--myst-gold) 40%, transparent);
}

.myst-number__btn[data-disabled] {
  opacity: 0.4;
  cursor: not-allowed;
}
</style>
