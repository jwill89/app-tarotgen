<script setup lang="ts">
/**
 * Write to the site's owner. A visitor says who they are; someone signed in
 * writes as their account. What is missing is said beside its field, and why a
 * message wasn't sent, beside the button.
 */
import { byPrefixAndName } from '@/fontawesome'
import { ref, useTemplateRef, watch } from 'vue'
import { useUser } from '@/composables/useUser'
import { useToasts } from '@/composables/useToasts'
import { useContact } from '@/composables/useContact'
import { useFormErrors } from '@/composables/useFormErrors'
import FieldError from '@/components/FieldError.vue'
import MarkdownEditor from '@/components/MarkdownEditor.vue'
import PageHeader from '@/components/PageHeader.vue'
import TurnstileWidget from '@/components/TurnstileWidget.vue'

const { currentUser, isLoggedIn } = useUser()
const toasts = useToasts()
const { sendMessage } = useContact()

const ids = { name: 'contact-name', email: 'contact-email', message: 'contact-message' }
const { errors, formError, check, showRefusal, control } = useFormErrors(ids)

const name = ref('')
const email = ref('')
const message = ref('')
const submitting = ref(false)
const submitted = ref(false)

const turnstileToken = ref('')
const turnstileEnabled = ref(false)
const turnstile = useTemplateRef('turnstile')

// The fields are the account's own and can't be typed in, so they follow it: it
// can be known only after the page has opened, or change while it is open.
watch(
  currentUser,
  (user) => {
    if (user) {
      name.value = user.display_name
      email.value = user.email
    }
  },
  { immediate: true },
)

async function submit(): Promise<void> {
  if (submitting.value) {
    return
  }
  const address = email.value.trim()
  const complete = check({
    name: !name.value.trim() && 'Enter your name.',
    email:
      (!address && 'Enter your email address.') ||
      (!/^\S+@\S+$/.test(address) && 'Enter a whole email address, like you@example.com.'),
    message: !message.value.trim() && 'Write a message.',
  })
  if (!complete) {
    return
  }

  submitting.value = true
  try {
    const result = await sendMessage(
      { name: name.value, email: address, message: message.value },
      turnstileToken.value,
    )
    if (!result.ok) {
      showRefusal(result)
      // The challenge token is single-use; reset so the visitor can retry.
      turnstile.value?.reset()
      return
    }
    submitted.value = true
    toasts.success('Your message has been sent!')
  } finally {
    submitting.value = false
  }
}

function resetForm() {
  message.value = ''
  // Spent on the message just sent: the form's fresh widget asks for a new one.
  turnstileToken.value = ''
  submitted.value = false
}
</script>

<template>
  <section class="section">
    <!-- eslint-disable-next-line vue/no-static-inline-styles -- the page's own width: a class would lose to Bulma's .container:not(…) breakpoint rules (four classes' weight) on wide screens -->
    <div class="container" style="max-width: 720px">
      <PageHeader
        title="Contact Us"
        subtitle="Have a question, suggestion, or just want to say hello? Send us a message."
      />

      <div class="settings-panel">
        <div v-if="submitted" class="notification is-success">
          <p class="mb-3">
            <strong>Thanks for reaching out!</strong>
            Your message has been received and we'll get back to you if a reply is needed.
          </p>
          <div class="buttons">
            <button type="button" class="button is-link" @click="resetForm">
              <span class="icon"
                ><FontAwesomeIcon :icon="byPrefixAndName.fas['paper-plane']"
              /></span>
              <span>Send Another Message</span>
            </button>
            <router-link :to="{ name: 'home' }" class="button">Back to Home</router-link>
          </div>
        </div>

        <form v-else novalidate @submit.prevent="submit">
          <div class="field">
            <label for="contact-name" class="label">Name</label>
            <div class="control has-icons-left">
              <input
                v-bind="control('name')"
                id="contact-name"
                v-model="name"
                class="input"
                type="text"
                placeholder="Your name"
                :disabled="isLoggedIn"
              />
              <span class="icon is-small is-left"
                ><FontAwesomeIcon :icon="byPrefixAndName.fas['user']"
              /></span>
            </div>
            <FieldError :control="ids.name" :message="errors.name" />
          </div>

          <div class="field">
            <label for="contact-email" class="label">Email</label>
            <div class="control has-icons-left">
              <input
                v-bind="control('email')"
                id="contact-email"
                v-model="email"
                class="input"
                type="email"
                placeholder="your@email.com"
                :disabled="isLoggedIn"
              />
              <span class="icon is-small is-left"
                ><FontAwesomeIcon :icon="byPrefixAndName.fas['envelope']"
              /></span>
            </div>
            <FieldError :control="ids.email" :message="errors.email" />
          </div>

          <div class="field">
            <span id="contact-message-label" class="label">Message</span>
            <MarkdownEditor
              v-bind="control('message')"
              v-model="message"
              labelledby="contact-message-label"
              placeholder="Write your message… Markdown is supported."
            />
            <FieldError :control="ids.message" :message="errors.message" />
          </div>

          <TurnstileWidget
            ref="turnstile"
            v-model="turnstileToken"
            v-model:enabled="turnstileEnabled"
          />

          <div v-if="formError" class="notification is-danger is-light" role="alert">
            {{ formError }}
          </div>

          <div class="field">
            <div class="control">
              <button
                type="submit"
                class="button is-primary"
                :class="{ 'is-loading': submitting }"
                :disabled="submitting || (turnstileEnabled && !turnstileToken)"
              >
                <span class="icon"
                  ><FontAwesomeIcon :icon="byPrefixAndName.fas['paper-plane']"
                /></span>
                <span>Send Message</span>
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </section>
</template>
