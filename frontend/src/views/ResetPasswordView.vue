<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import { ref, computed } from 'vue'
import { useRoute } from 'vue-router'
import { useUser } from '@/composables/useUser'
import NewPasswordFields from '@/components/NewPasswordFields.vue'
import ToggleSwitch from '@/components/ToggleSwitch.vue'
import PageHeader from '@/components/PageHeader.vue'

const route = useRoute()
const { resetPassword } = useUser()

const token = typeof route.query.token === 'string' ? route.query.token : ''

const password = ref('')
const confirm = ref('')
const removeOtherSignIns = ref(false)
const loading = ref(false)
const error = ref('')
/** Whether the server turned the reset down: a used or expired link needs a new one. */
const refused = ref(false)
const done = ref(false)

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
    const res = await resetPassword(token, password.value, removeOtherSignIns.value)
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
              <NewPasswordFields
                v-model="password"
                v-model:confirm="confirm"
                label="New Password"
              />

              <div class="field">
                <ToggleSwitch v-model="removeOtherSignIns" class="checkbox-inline"
                  >Someone else may have been in my account</ToggleSwitch
                >
                <p class="help">
                  Also removes every passkey and unlinks Google, in case one of them isn't yours.
                  You can add your own again afterwards.
                </p>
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
