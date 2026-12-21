import { createApp } from 'vue'
import '@fontsource/poppins/400.css'
import '@fontsource/poppins/500.css'
import '@fontsource/poppins/600.css'
import '@fontsource/poppins/700.css'
import '@fontsource/montserrat/300.css'
import '@fontsource/montserrat/400.css'
import '@fontsource/montserrat/400-italic.css'
import '@fontsource/montserrat/500.css'
import '@fontsource/montserrat/600.css'
import '@fontsource/montserrat/700.css'
import './style.css'
import App from './App.vue'
import router from './router'

const loadingMsg = document.getElementById('loading-message')
if (loadingMsg) {
  setTimeout(() => {
    loadingMsg.style.opacity = '0'
    setTimeout(() => {
      loadingMsg.innerText = 'Loading Modules...'
      loadingMsg.style.opacity = '1'
    }, 300)
  }, 1500)
}

// Intercept mangled auth callbacks from proxy before Vue Router even boots
if (window.location.href.includes('auth/callback')) {
  console.log('%c[CMS Auth Intercept] Caught mangled callback URL!', 'color: #10b981; font-weight: bold; font-size: 14px;')
  console.log('Raw Browser URL:', window.location.href)

  const match = window.location.href.match(/state=([^&]+)/)
  const target = match ? decodeURIComponent(match[1]) : '/cms/admin/dashboard'
  const safeTarget = target.startsWith('/cms') ? target : `/cms${target.startsWith('/') ? '' : '/'}${target}`
  
  console.log('Successfully extracted target. Redirecting to:', safeTarget)
  
  // Wait 1.5 seconds before redirecting so the user can read the console log!
  setTimeout(() => {
    window.location.replace(safeTarget)
  }, 1500)
} else {
  const app = createApp(App)
  app.use(router)
  app.mount('#app')
}
