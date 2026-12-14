<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import { ref, computed } from 'vue'
import { useRoute } from 'vue-router'
import { useUser } from '@/composables/useUser'
import ToggleSwitch from '@/components/ToggleSwitch.vue'
import PageHeader from '@/components/PageHeader.vue'

const route = useRoute()
const { resetPassword } = useUser()

const token = typeof route.query.token === 'string' ? route.query.token : ''

const password = ref('')
const confirm = ref('')
const showPassword = ref(false)
const loading = ref(false)
const error = ref('')
/** Whether the server turned the reset down: a used or expired link needs a new one. */
const refused = ref(false)
const done = ref(false)

const passwordsMatch = computed(() => confirm.value === '' || password.value === confirm.value)
const missingToken = computed(() => token === '')

async function submit() {
  error.value = ''
  refused.value = false

  if (password.value !== confirm.value) {
    error.value = 'Passwords do not match.'
    return
  }

  loading.value = true
  try {
    const res = await resetPassword(token, password.value)
    if (res.ok) {
      done.value = true
    } else {
      error.value = res.error ?? 'Reset failed.'
      refused.value = true
    }
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <section class="section">
    <div class="container">
      <div class="columns is-centered">
        <div class="column is-4-desktop is-6-tablet">
          <PageHeader
            title="Set a New Password"
            subtitle="Choose a new password for your account."
          />

          <div v-if="missingToken">
            <div class="notification is-danger is-light">
              This reset link is missing its token. Please request a new link.
            </div>
            <div class="buttons is-centered">
              <router-link class="button is-primary" :to="{ name: 'forgot-password' }"
                >Request a new link</router-link
              >
            </div>
          </div>

          <div v-else-if="!done" class="settings-panel">
            <form @submit.prevent="submit">
              <div class="field">
                <label class="label" for="rp-password">New Password</label>
                <div class="control has-icons-left">
                  <!-- eslint-disable vuejs-accessibility/no-autofocus -- the new password is the page's first field -->
                  <input
                    id="rp-password"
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
                  Use at least 12 characters. A memorable passphrase is strong and easy to recall.
                </p>
              </div>

              <div class="field">
                <label class="label" for="rp-confirm">Confirm New Password</label>
                <div class="control has-icons-left">
                  <input
                    id="rp-confirm"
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
                <ToggleSwitch v-model="showPassword" class="checkbox-inline"
                  >Show password</ToggleSwitch
                >
              </div>

              <div v-if="error" class="notification is-danger is-light" role="alert">
                <p>{{ error }}</p>
                <p v-if="refused" class="mt-2">
                  If this link is old or already used,
                  <router-link :to="{ name: 'forgot-password' }">request a new link</router-link>.
                </p>
              </div>

              <div class="field mt-4">
                <button
                  class="button is-success is-fullwidth"
                  type="submit"
                  :class="{ 'is-loading': loading }"
                  :disabled="loading"
                >
                  <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['key']" /></span>
                  <span>Update Password</span>
                </button>
              </div>
            </form>
          </div>

          <div v-else>
            <div class="notification is-success is-light">
              <span class="icon"
                ><FontAwesomeIcon :icon="byPrefixAndName.fas['circle-check']"
              /></span>
              Your password has been updated. You can now log in.
            </div>
            <div class="buttons is-centered mt-4">
              <router-link class="button is-primary" :to="{ name: 'login' }">
                <span class="icon"
                  ><FontAwesomeIcon :icon="byPrefixAndName.fas['right-to-bracket']"
                /></span>
                <span>Log In</span>
              </router-link>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
