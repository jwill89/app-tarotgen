<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import { ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useUser } from '@/composables/useUser'
import LoadFailed from '@/components/LoadFailed.vue'
import PageHeader from '@/components/PageHeader.vue'

const route = useRoute()
const { activate } = useUser()

// 'refused' is a link the server turned down; 'failed' a request worth repeating.
const state = ref<'working' | 'success' | 'refused' | 'failed'>('working')
const message = ref('')

onMounted(run)

async function run(): Promise<void> {
  const token = typeof route.query.token === 'string' ? route.query.token : ''
  if (token === '') {
    state.value = 'refused'
    message.value = 'No activation token was provided.'
    return
  }

  state.value = 'working'
  const res = await activate(token)
  if (res.ok) {
    state.value = 'success'
    message.value = res.message ?? 'Your account is now active.'
  } else {
    state.value = res.refused ? 'refused' : 'failed'
    message.value = res.error ?? 'This activation link is invalid or has expired.'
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
            subtitle="Confirming your account so you can sign in."
          />

          <div class="settings-panel has-text-centered">
            <template v-if="state === 'working'">
              <span class="icon is-large has-text-grey-light">
                <FontAwesomeIcon :icon="byPrefixAndName.fas['spinner']" spin size="2x" />
              </span>
              <p class="mt-3">Activating your account…</p>
            </template>

            <template v-else-if="state === 'success'">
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

            <LoadFailed
              v-else-if="state === 'failed'"
              :message="`Couldn't activate your account. ${message}`"
              @retry="run"
            />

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
