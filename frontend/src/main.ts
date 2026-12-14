import { createApp } from 'vue'
import App from './App.vue'
import router from './router'
import { reportError, start } from './startup'
import { FontAwesomeIcon, FontAwesomeLayers } from '@fortawesome/vue-fontawesome'

// Modular Bulma (only the modules we use) plus the 41 helper classes we use —
// see assets/bulma.scss for what's deliberately left out.
import './assets/bulma.scss'
import './assets/bulma-helpers.css'
import './assets/tokens.css'
import './assets/fonts.css'
import './assets/style.css'
import './assets/print.css'
// Self-hosted FontAwesome: imports the icon set + core CSS and exposes the
// byPrefixAndName lookup used by the <FontAwesomeIcon> components below.
import './fontawesome'

const app = createApp(App)

// One failing component (e.g. a <RouterLink> to an unregistered route) must not
// throw out of mount and blank the entire app.
app.config.errorHandler = reportError

// Register the FA Vue components globally so templates can use them without a
// per-file import (icons are passed via :icon="byPrefixAndName.xxx['name']").
app.component('FontAwesomeIcon', FontAwesomeIcon)
app.component('FontAwesomeLayers', FontAwesomeLayers)

// Register the service worker (production only) to enable "Add to Home Screen".
if (import.meta.env.PROD && 'serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => {
      /* non-fatal */
    })
  })
}

void start(app, router)
