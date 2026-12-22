import { createApp } from 'vue'
import App from './App.vue'
// The site's typeface, served from the site itself (Arabic and Latin, four weights).
import '@fontsource/ibm-plex-sans-arabic/400.css'
import '@fontsource/ibm-plex-sans-arabic/500.css'
import '@fontsource/ibm-plex-sans-arabic/600.css'
import '@fontsource/ibm-plex-sans-arabic/700.css'
import './style.css'

createApp(App).mount('#app')
