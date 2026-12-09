import { createApp } from 'vue'
import HostedFormPage from './HostedFormPage.vue'
import type { HostedFormPayload } from './hostedForm'

const data = document.getElementById('hosted-form-data')

if (data?.textContent) {
    createApp(HostedFormPage, { payload: JSON.parse(data.textContent) as HostedFormPayload }).mount('#hosted-form')
}
