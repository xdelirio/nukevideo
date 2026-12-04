<script setup lang="ts">
import { ref, onMounted } from 'vue'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Switch } from '@/components/ui/switch'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from '@/components/ui/alert-dialog'
import Spinner from '@/components/ui/spinner/Spinner.vue'
import AppSettingsService from '@/services/AppSettingsService'
import { ApiException } from '@/exceptions/ApiException'
import { ValidationException } from '@/exceptions/ValidationException'
import { toast } from 'vue-sonner'

const settings = ref<App.Data.AppSettingsData | null>(null)
const loading = ref(true)
const busy = ref(false)
const errors = ref<Record<string, string[]>>({})

// The token is write-only: the panel is told whether one is stored, never what it is.
const token = ref('')
const proxied = ref(false)
const zones = ref<string[]>([])
const zonesError = ref<string | null>(null)

async function fetchZones() {
  zones.value = []
  zonesError.value = null
  if (!settings.value?.cloudflareConfigured) return
  try {
    zones.value = await AppSettingsService.cloudflareZones()
  } catch (error) {
    zonesError.value = error instanceof ApiException ? error.message : 'Could not reach Cloudflare.'
  }
}

async function fetchSettings() {
  try {
    loading.value = true
    settings.value = await AppSettingsService.get()
    proxied.value = settings.value.cloudflareProxied
  } finally {
    loading.value = false
  }
  // After the page is shown: it does not wait on a third party.
  fetchZones()
}

async function save() {
  busy.value = true
  errors.value = {}
  try {
    settings.value = await AppSettingsService.setCloudflare({
      ...(token.value ? { apiToken: token.value } : {}),
      proxied: proxied.value,
    })
    token.value = ''
    toast.success('Cloudflare settings saved')
    await fetchZones()
  } catch (error) {
    if (error instanceof ValidationException) errors.value = error.errors
    else if (error instanceof ApiException) toast.error(error.message)
  } finally {
    busy.value = false
  }
}

async function remove() {
  busy.value = true
  errors.value = {}
  try {
    settings.value = await AppSettingsService.removeCloudflare()
    proxied.value = false
    token.value = ''
    await fetchZones()
  } finally {
    busy.value = false
  }
}

onMounted(fetchSettings)
</script>

<template>
  <div v-if="loading" class="flex items-center justify-center py-12">
    <Spinner />
  </div>

  <Card v-else>
    <CardHeader>
      <CardTitle>Cloudflare DNS</CardTitle>
      <CardDescription>
        Points every
        <RouterLink :to="{ name: 'CdnDomains' }" class="text-foreground underline underline-offset-4">CDN domain</RouterLink>
        at the proxy nodes and issues the domains' certificates over a DNS challenge. Needed for HTTPS
        delivery. The token needs <code>Zone → Zone → Read</code> and <code>Zone → DNS → Edit</code> on
        the domains' zones.
      </CardDescription>
    </CardHeader>
    <CardContent>
      <form class="grid gap-4" @submit.prevent="save">
        <div class="grid gap-2">
          <Label for="cloudflare_token">API token</Label>
          <Input
            id="cloudflare_token"
            v-model="token"
            type="password"
            autocomplete="off"
            :required="!settings?.cloudflareConfigured"
            :placeholder="settings?.cloudflareConfigured ? 'Stored. Leave empty to keep it' : ''"
          />
          <p v-if="errors.apiToken" class="text-sm text-destructive">{{ errors.apiToken[0] }}</p>
          <template v-if="settings?.cloudflareConfigured">
            <p v-if="zonesError" class="text-sm text-destructive">{{ zonesError }}</p>
            <p v-else-if="zones.length" class="text-sm text-muted-foreground">
              Zones: <span class="text-foreground">{{ zones.join(', ') }}</span>
            </p>
            <p v-else class="text-sm text-muted-foreground">This token sees no zones yet.</p>
          </template>
        </div>

        <div class="flex items-start gap-3">
          <Switch id="cloudflare_proxied" v-model="proxied" />
          <div class="grid gap-1">
            <Label for="cloudflare_proxied">Proxy through Cloudflare</Label>
            <p class="text-sm text-muted-foreground">
              The default for every CDN domain that does not choose for itself.
            </p>
          </div>
        </div>

        <div class="flex justify-end gap-2">
          <AlertDialog v-if="settings?.cloudflareConfigured">
            <AlertDialogTrigger as-child>
              <Button type="button" variant="ghost" :disabled="busy">Remove token</Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>Remove the Cloudflare token?</AlertDialogTitle>
                <AlertDialogDescription>
                  The CDN domains' records stay, but are no longer kept in line with the proxies, and
                  certificates can no longer be issued or renewed: HTTPS delivery stops when the
                  current ones expire.
                </AlertDialogDescription>
              </AlertDialogHeader>
              <AlertDialogFooter>
                <AlertDialogCancel>Cancel</AlertDialogCancel>
                <AlertDialogAction @click="remove">Remove</AlertDialogAction>
              </AlertDialogFooter>
            </AlertDialogContent>
          </AlertDialog>
          <Button type="submit" :disabled="busy">{{ busy ? 'Saving...' : 'Save' }}</Button>
        </div>
      </form>
    </CardContent>
  </Card>
</template>
