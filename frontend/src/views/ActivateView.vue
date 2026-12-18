<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import { ref } from 'vue'
import { useRoute } from 'vue-router'
import { useUser } from '@/composables/useUser'
import NewPasswordFields from '@/components/NewPasswordFields.vue'
import PageHeader from '@/components/PageHeader.vue'

const route = useRoute()
const { activate } = useUser()

const token = typeof route.query.token === 'string' ? route.query.token : ''

// The password is chosen here rather than at sign-up: opening the emailed link is
// what shows the address is theirs. 'refused' is a link the server turned down;
// anything else leaves the form for another try.
const state = ref<'form' | 'success' | 'refused'>(token === '' ? 'refused' : 'form')
const message = ref(token === '' ? 'No activation token was provided.' : '')

const password = ref('')
const confirm = ref('')
const loading = ref(false)
const error = ref('')

async function submit(): Promise<void> {
  if (loading.value) {
    return
  }
  error.value = ''
  if (password.value !== confirm.value) {
    error.value = 'Passwords do not match.'
    return
  }

  loading.value = true
  try {
    const res = await activate(token, password.value)
    if (res.ok) {
      state.value = 'success'
      message.value = res.message ?? 'Your account is now active.'
    } else if (res.refused) {
      state.value = 'refused'
      message.value = res.error ?? 'This activation link is invalid or has expired.'
    } else {
      error.value = res.error ?? "Couldn't activate your account. Please try again."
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
        <div class="column is-5-desktop is-7-tablet">
          <PageHeader
            title="Account Activation"
            subtitle="Choose a password to finish setting up your account."
          />

          <div v-if="state === 'form'" class="settings-panel">
            <form @submit.prevent="submit">
              <NewPasswordFields v-model="password" v-model:confirm="confirm" label="Password" />

              <div v-if="error" class="notification is-danger is-light" role="alert">
                {{ error }}
              </div>

              <div class="field mt-4">
                <button
                  class="button is-primary is-fullwidth"
                  type="submit"
                  :class="{ 'is-loading': loading }"
                  :disabled="loading"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['circle-check']"
                  /></span>
                  <span>Activate Account</span>
                </button>
              </div>
            </form>
          </div>

          <div v-else class="settings-panel has-text-centered">
            <template v-if="state === 'success'">
              <span class="icon is-large has-text-success">
                <FontAwesomeIcon :icon="byPrefixAndName.fad['circle-check']" size="2x" />
              </span>
              <p class="mt-3">{{ message }}</p>
              <div class="buttons is-centered mt-4">
                <router-link class="button is-primary" :to="{ name: 'login' }">
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['right-to-bracket']"
                  /></span>
                  <span>Log In</span>
                </router-link>
              </div>
            </template>

            <template v-else>
              <span class="icon is-large has-text-danger">
                <FontAwesomeIcon :icon="byPrefixAndName.fad['circle-exclamation']" size="2x" />
              </span>
              <p class="mt-3">{{ message }}</p>
              <p class="mt-3">
                If your account is already active, log in. If it isn't, register again with the same
                email address and we'll send you a new link.
              </p>
              <div class="buttons is-centered mt-4">
                <router-link class="button is-primary" :to="{ name: 'login' }">Log In</router-link>
                <router-link class="button" :to="{ name: 'register' }">Register again</router-link>
              </div>
            </template>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
