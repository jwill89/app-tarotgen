<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import { ref, onMounted, useTemplateRef } from 'vue'
import { useUser } from '@/composables/useUser'
import { usePasskeys } from '@/composables/usePasskeys'
import { useSignInReturn } from '@/composables/useSignInReturn'
import { useToasts } from '@/composables/useToasts'
import TurnstileWidget from '@/components/TurnstileWidget.vue'
import ToggleSwitch from '@/components/ToggleSwitch.vue'
import PageHeader from '@/components/PageHeader.vue'

const { returnQuery, goOn, continueWithGoogle, takeGoogleAnswer } = useSignInReturn()
const { login } = useUser()
const { loginWithPasskey, isSupported: passkeySupported } = usePasskeys()
const toasts = useToasts()

const email = ref('')
const password = ref('')
const rememberMe = ref(false)
const error = ref('')
const loading = ref(false)
const passkeyLoading = ref(false)

const turnstileToken = ref('')
const turnstileEnabled = ref(false)
const turnstile = useTemplateRef('turnstile')

onMounted(() => {
  const google = takeGoogleAnswer()
  error.value = google.error
  if (google.success !== '') {
    toasts.success(google.success)
  }
})

async function submit() {
  error.value = ''
  loading.value = true
  try {
    const res = await login(email.value, password.value, rememberMe.value, turnstileToken.value)
    if (res.ok) {
      toasts.success('Welcome back!')
      goOn()
    } else {
      error.value = res.error ?? 'Login failed.'
      // The challenge token is single-use; reset so the user can retry.
      turnstile.value?.reset()
    }
  } finally {
    loading.value = false
  }
}

async function handlePasskeyLogin() {
  error.value = ''
  passkeyLoading.value = true
  try {
    const res = await loginWithPasskey(email.value || undefined)
    if (res.ok) {
      toasts.success('Welcome back!')
      goOn()
    } else {
      error.value = res.error ?? 'Passkey login failed.'
    }
  } finally {
    passkeyLoading.value = false
  }
}
</script>

<template>
  <section class="section">
    <div class="container">
      <div class="columns is-centered">
        <div class="column is-4-desktop is-6-tablet">
          <PageHeader title="Log In" subtitle="Sign in to your account to continue." />
          <div class="settings-panel">
            <form @submit.prevent="submit">
              <div class="field">
                <label class="label" for="login-email">Email</label>
                <div class="control has-icons-left">
                  <!-- eslint-disable vuejs-accessibility/no-autofocus -- signing in is the page's only task -->
                  <input
                    id="login-email"
                    v-model="email"
                    class="input"
                    type="email"
                    autocomplete="email"
                    placeholder="you@example.com"
                    required
                    autofocus
                  />
                  <!-- eslint-enable vuejs-accessibility/no-autofocus -->
                  <span class="icon is-small is-left"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['envelope']"
                  /></span>
                </div>
              </div>

              <div class="field">
                <label class="label" for="login-password">Password</label>
                <div class="control has-icons-left">
                  <input
                    id="login-password"
                    v-model="password"
                    class="input"
                    type="password"
                    autocomplete="current-password"
                    required
                  />
                  <span class="icon is-small is-left"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['lock']"
                  /></span>
                </div>
              </div>

              <div class="field">
                <ToggleSwitch v-model="rememberMe">Remember me</ToggleSwitch>
              </div>

              <TurnstileWidget
                ref="turnstile"
                v-model="turnstileToken"
                v-model:enabled="turnstileEnabled"
              />

              <div v-if="error" class="notification is-danger is-light">{{ error }}</div>

              <div class="field">
                <button
                  class="button is-primary is-fullwidth"
                  type="submit"
                  :class="{ 'is-loading': loading }"
                  :disabled="loading || (turnstileEnabled && !turnstileToken)"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['right-to-bracket']"
                  /></span>
                  <span>Log In</span>
                </button>
              </div>

              <div class="field">
                <div class="is-divider">OR</div>
              </div>

              <div class="field">
                <button
                  class="button is-fullwidth"
                  type="button"
                  @click="continueWithGoogle('login')"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fab['google']"
                  /></span>
                  <span>Sign in with Google</span>
                </button>
              </div>

              <div v-if="passkeySupported()" class="field">
                <button
                  class="button is-fullwidth"
                  type="button"
                  :class="{ 'is-loading': passkeyLoading }"
                  :disabled="passkeyLoading"
                  @click="handlePasskeyLogin"
                >
                  <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['key']" /></span>
                  <span>Sign in with Passkey</span>
                </button>
              </div>

              <p class="has-text-centered is-size-7">
                <router-link :to="{ name: 'forgot-password' }">Forgot your password?</router-link>
              </p>
              <div class="has-text-centered mt-4">
                <p class="mb-2">Don't have an account?</p>
                <router-link
                  class="button is-link is-outlined"
                  :to="{ name: 'register', query: returnQuery }"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['user-plus']"
                  /></span>
                  <span>Create an Account</span>
                </router-link>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
