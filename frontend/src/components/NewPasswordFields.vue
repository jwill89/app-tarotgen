<script setup lang="ts">
/**
 * Choosing a password: typed twice, with the rules beside it and a switch to
 * show it. The form around it checks that both match before it sends.
 */
import { byPrefixAndName } from '@/fontawesome'
import { computed, ref, useId } from 'vue'
import ToggleSwitch from '@/components/ToggleSwitch.vue'

defineProps<{
  /** What the password is called: "Password", "New Password". */
  label: string
}>()

const password = defineModel<string>({ required: true })
const confirm = defineModel<string>('confirm', { required: true })

const id = useId()
const showPassword = ref(false)
const passwordsMatch = computed(() => confirm.value === '' || password.value === confirm.value)
</script>

<template>
  <div class="field">
    <label class="label" :for="`${id}-password`">{{ label }}</label>
    <div class="control has-icons-left">
      <!-- eslint-disable vuejs-accessibility/no-autofocus -- the password is the page's first field -->
      <input
        :id="`${id}-password`"
        v-model="password"
        class="input"
        :type="showPassword ? 'text' : 'password'"
        autocomplete="new-password"
        placeholder="At least 12 characters"
        required
        autofocus
      />
      <!-- eslint-enable vuejs-accessibility/no-autofocus -->
      <span class="icon is-small is-left"
        ><FontAwesomeIcon :icon="byPrefixAndName.fas['lock']"
      /></span>
    </div>
    <p class="help">
      Use at least 12 characters. A memorable passphrase (a few random words) is both strong and
      easy to remember.
    </p>
  </div>

  <div class="field">
    <label class="label" :for="`${id}-confirm`">Confirm {{ label }}</label>
    <div class="control has-icons-left">
      <input
        :id="`${id}-confirm`"
        v-model="confirm"
        class="input"
        :class="{ 'is-danger': !passwordsMatch }"
        :type="showPassword ? 'text' : 'password'"
        autocomplete="new-password"
        required
      />
      <span class="icon is-small is-left"
        ><FontAwesomeIcon :icon="byPrefixAndName.fas['lock']"
      /></span>
    </div>
    <p v-if="!passwordsMatch" class="help is-danger">Passwords do not match.</p>
  </div>

  <div class="field">
    <ToggleSwitch v-model="showPassword" class="checkbox-inline">Show password</ToggleSwitch>
  </div>
</template>
