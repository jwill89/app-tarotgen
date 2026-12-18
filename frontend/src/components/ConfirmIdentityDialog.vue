<script setup lang="ts">
/**
 * "Confirm it's you", asked before the account gets another way in. The password
 * does it; an account that can't sign in with one signs in again instead, with
 * its passkey or Google.
 */
import { byPrefixAndName } from '@/fontawesome'
import { computed, ref, useId, watch } from 'vue'
import BaseModal from '@/components/BaseModal.vue'
import { endpoints } from '@/api/endpoints'
import { useAccount } from '@/composables/useAccount'
import { usePasskeys } from '@/composables/usePasskeys'
import { useUser } from '@/composables/useUser'

const props = defineProps<{ active: boolean }>()
const emit = defineEmits<{ close: []; confirmed: [] }>()

const { currentUser } = useUser()
const { confirmIdentity } = useAccount()
const { isSupported, loginWithPasskey } = usePasskeys()

const passwordWorks = computed(
  () =>
    (currentUser.value?.has_password ?? false) &&
    !(currentUser.value?.password_login_disabled ?? false),
)
const passkeyWorks = computed(() => (currentUser.value?.has_passkeys ?? false) && isSupported())

const id = useId()
const password = ref('')
const error = ref('')
const checking = ref(false)

watch(
  () => props.active,
  () => {
    password.value = ''
    error.value = ''
  },
)

async function check(confirming: () => Promise<{ ok: boolean; error?: string }>) {
  if (checking.value) {
    return
  }
  error.value = ''
  checking.value = true
  try {
    const res = await confirming()
    if (res.ok) {
      emit('confirmed')
    } else {
      error.value = res.error ?? "Could not confirm it's you."
    }
  } finally {
    checking.value = false
  }
}

const withPassword = () => check(() => confirmIdentity(password.value))
const withPasskey = () => check(() => loginWithPasskey(currentUser.value?.email))

/** Leaves the page: Google sends the browser back to it, signed in afresh. */
function withGoogle() {
  const query = new URLSearchParams({ intent: 'login', redirect: '/account/settings' })
  window.location.href = `/api${endpoints.authGoogle.start}?${query.toString()}`
}
</script>

<template>
  <BaseModal :active="active" title="Confirm it's you" @close="emit('close')">
    <form v-if="passwordWorks" :id="`${id}-form`" @submit.prevent="withPassword">
      <p class="mb-3">This adds another way to sign in to your account, so enter your password.</p>
      <div class="field">
        <label class="label" :for="`${id}-password`">Your password</label>
        <div class="control">
          <input
            :id="`${id}-password`"
            v-model="password"
            class="input"
            type="password"
            autocomplete="current-password"
            required
          />
        </div>
      </div>
    </form>
    <template v-else>
      <p class="mb-3">This adds another way to sign in to your account, so sign in again first.</p>
      <div class="buttons">
        <button
          v-if="passkeyWorks"
          type="button"
          class="button is-primary"
          :class="{ 'is-loading': checking }"
          @click="withPasskey"
        >
          <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['key']" /></span>
          <span>Use a passkey</span>
        </button>
        <button v-if="currentUser?.google_linked" type="button" class="button" @click="withGoogle">
          <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fab['google']" /></span>
          <span>Sign in with Google</span>
        </button>
      </div>
    </template>

    <div v-if="error" class="notification is-danger is-light mt-3" role="alert">{{ error }}</div>

    <template v-if="passwordWorks" #footer>
      <button type="button" class="button" @click="emit('close')">Cancel</button>
      <button
        type="submit"
        class="button is-primary"
        :form="`${id}-form`"
        :class="{ 'is-loading': checking }"
      >
        Confirm
      </button>
    </template>
  </BaseModal>
</template>
