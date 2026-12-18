<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import PageHeader from '@/components/PageHeader.vue'
import { ref, onMounted } from 'vue'
import { useUser } from '@/composables/useUser'
import { useSignInReturn } from '@/composables/useSignInReturn'

const { returnQuery, continueWithGoogle, takeGoogleAnswer } = useSignInReturn()
const { register } = useUser()

const email = ref('')
const displayName = ref('')

const loading = ref(false)
const errors = ref<string[]>([])
const done = ref(false)
const successMessage = ref('')
const activationLink = ref('')

onMounted(() => {
  const google = takeGoogleAnswer()
  if (google.error !== '') {
    errors.value = [google.error]
  }
})

async function submit() {
  errors.value = []
  loading.value = true
  try {
    const res = await register(email.value, displayName.value)
    if (res.ok) {
      done.value = true
      successMessage.value =
        res.message ?? 'Account created. Check your email for a link to choose your password.'
      activationLink.value = res.activationLink ?? ''
    } else {
      errors.value = res.errors ?? ['Registration failed. Please try again.']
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
            title="Create an Account"
            subtitle="Save and revisit your readings. We'll email you a link to choose your password."
          />

          <div v-if="!done" class="settings-panel">
            <form @submit.prevent="submit">
              <div class="field">
                <label class="label" for="reg-email">Email</label>
                <div class="control has-icons-left">
                  <input
                    id="reg-email"
                    v-model="email"
                    class="input"
                    type="email"
                    autocomplete="email"
                    placeholder="you@example.com"
                    required
                  />
                  <span class="icon is-small is-left"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['envelope']"
                  /></span>
                </div>
              </div>

              <div class="field">
                <label class="label" for="reg-name">Display Name</label>
                <div class="control has-icons-left">
                  <input
                    id="reg-name"
                    v-model="displayName"
                    class="input"
                    type="text"
                    autocomplete="nickname"
                    maxlength="30"
                    placeholder="How you'll appear on the site"
                    required
                  />
                  <span class="icon is-small is-left"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['user']"
                  /></span>
                </div>
              </div>

              <div v-if="errors.length" class="notification is-danger is-light">
                <ul class="reg-errors">
                  <li v-for="(e, i) in errors" :key="i">{{ e }}</li>
                </ul>
              </div>

              <div class="field mt-4">
                <button
                  class="button is-primary is-fullwidth"
                  type="submit"
                  :class="{ 'is-loading': loading }"
                  :disabled="loading"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['user-plus']"
                  /></span>
                  <span>Create Account</span>
                </button>
              </div>

              <div class="field">
                <div class="is-divider">OR</div>
              </div>

              <div class="field">
                <button
                  class="button is-fullwidth"
                  type="button"
                  @click="continueWithGoogle('register')"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fab['google']"
                  /></span>
                  <span>Sign up with Google</span>
                </button>
              </div>

              <p class="has-text-centered is-size-7">
                Already have an account?
                <router-link :to="{ name: 'login', query: returnQuery }">Log in</router-link>.
              </p>
            </form>
          </div>

          <div v-else>
            <div class="notification is-success is-light">
              <span class="icon"
                ><FontAwesomeIcon :icon="byPrefixAndName.fas['envelope-circle-check']"
              /></span>
              {{ successMessage }}
            </div>

            <div v-if="activationLink" class="myst-callout">
              <p class="mb-2">
                <strong>Dev shortcut:</strong> email isn't configured here, so activate directly:
              </p>
              <a class="button is-small is-link" :href="activationLink">Activate my account</a>
            </div>

            <div class="buttons is-centered mt-4">
              <router-link class="button is-primary" :to="{ name: 'login', query: returnQuery }">
                <span class="icon"
                  ><FontAwesomeIcon :icon="byPrefixAndName.fas['right-to-bracket']"
                /></span>
                <span>Go to Login</span>
              </router-link>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.reg-errors {
  list-style: disc;
  margin-left: 1.1rem;
}
</style>
