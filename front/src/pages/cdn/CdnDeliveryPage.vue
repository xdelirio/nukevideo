<script setup lang="ts">
import { computed, ref, onMounted } from 'vue'
import { toast } from 'vue-sonner'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Spinner } from '@/components/ui/spinner'
import { Switch } from '@/components/ui/switch'
import { ApiException } from '@/exceptions/ApiException'
import { ValidationException } from '@/exceptions/ValidationException'
import CdnSettingsService from '@/services/CdnSettingsService'

const form = ref<App.Data.CdnSettingsData | null>(null)
const loading = ref(true)
const saving = ref(false)
const errors = ref<Record<string, string[]>>({})

// Text, not the form's array: splitting on every keystroke would swallow the newline being typed.
const allowedDomains = ref('')

// Never handed back by the API, so the field only ever holds a new secret being typed.
const edgeS3Secret = ref('')

// The API reports a bad entry by its position, and the textarea has one field to show it under.
const allowedDomainsError = computed(() => {
  const key = Object.keys(errors.value).find((k) => k.startsWith('allowedDomains'))
  return key ? errors.value[key]?.[0] : undefined
})

function setForm(settings: App.Data.CdnSettingsData) {
  form.value = settings
  allowedDomains.value = settings.allowedDomains.join('\n')
  edgeS3Secret.value = ''
}

async function fetchSettings() {
  loading.value = true
  try {
    setForm(await CdnSettingsService.get())
  } catch (error) {
    if (error instanceof ApiException) {
      toast.error(error.message)
    }
  } finally {
    loading.value = false
  }
}

async function handleSave() {
  if (!form.value) return
  errors.value = {}
  saving.value = true
  try {
    const payload = {
      ...form.value,
      allowedDomains: allowedDomains.value
        .split('\n')
        .map((domain) => domain.trim())
        .filter(Boolean),
      edgeS3: {
        accessKeyId: form.value.edgeS3.accessKeyId.trim(),
        secretAccessKey: edgeS3Secret.value.trim() || undefined,
      },
    }
    setForm(await CdnSettingsService.update(payload))
    toast.success('Delivery settings saved')
  } catch (error) {
    if (error instanceof ValidationException) {
      errors.value = error.errors
    } else if (error instanceof ApiException) {
      toast.error(error.message)
    }
  } finally {
    saving.value = false
  }
}

onMounted(fetchSettings)
</script>

<template>
  <div class="flex flex-col gap-6">

    <div v-if="loading" class="flex justify-center py-10">
      <Spinner />
    </div>

    <form v-else-if="form" class="flex flex-col gap-6" @submit.prevent="handleSave">
      <Card>
        <CardHeader>
          <CardTitle>Signed links</CardTitle>
          <CardDescription>Playback and download links carry a token the edge validates.</CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4">
          <div class="grid gap-2">
            <Label for="sh_token_secret">Token secret</Label>
            <Input id="sh_token_secret" v-model="form.tokenSecret" class="font-mono" />
            <p v-if="errors['tokenSecret']" class="text-sm text-destructive">{{ errors['tokenSecret'][0] }}</p>
          </div>
          <div class="grid gap-2">
            <Label for="sh_token_name">Token query name</Label>
            <Input id="sh_token_name" v-model="form.tokenName" class="font-mono" />
            <p class="text-sm text-muted-foreground">
              Lowercase letters, digits and underscores. Applies on the proxies' next deploy, and links
              signed with the previous name then stop working.
            </p>
            <p v-if="errors['tokenName']" class="text-sm text-destructive">{{ errors['tokenName'][0] }}</p>
          </div>
          <div class="grid gap-2">
            <Label for="sh_token_window">Link lifetime (seconds)</Label>
            <Input id="sh_token_window" v-model.number="form.tokenWindow" type="number" />
            <p class="text-sm text-muted-foreground">
              Used when a request does not set <code>expiresIn</code>. Up to 7 days.
            </p>
            <p v-if="errors['tokenWindow']" class="text-sm text-destructive">{{ errors['tokenWindow'][0] }}</p>
          </div>
          <div class="flex items-start gap-3">
            <Switch id="sh_bind_ip" v-model="form.bindIp" />
            <div class="grid gap-1">
              <Label for="sh_bind_ip">Bind playback links to the viewer's IP</Label>
              <p class="text-sm text-muted-foreground">
                A shared link stops working elsewhere. Integrations must mint links with the viewer's
                <code>ip</code>, and a viewer whose address changes needs a new link. Downloads are not bound.
              </p>
              <p v-if="errors['bindIp']" class="text-sm text-destructive">{{ errors['bindIp'][0] }}</p>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Allowed domains</CardTitle>
          <CardDescription>Applies to the proxy nodes on their next deploy.</CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4">
          <div class="grid gap-2">
            <Label for="sh_allowed_domains">Domains</Label>
            <textarea
              id="sh_allowed_domains"
              v-model="allowedDomains"
              rows="4"
              spellcheck="false"
              placeholder="example.com&#10;*.example.com"
              class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
            />
            <p class="text-sm text-muted-foreground">
              One per line; empty allows any site. <code>*.example.com</code> does not cover
              <code>example.com</code>. The panel is always allowed.
            </p>
            <p v-if="allowedDomainsError" class="text-sm text-destructive">{{ allowedDomainsError }}</p>
          </div>
          <div class="flex items-start gap-3">
            <Switch id="sh_allow_null_origin" v-model="form.allowNullOrigin" />
            <div class="grid gap-1">
              <Label for="sh_allow_null_origin">Allow a null origin</Label>
              <p class="text-sm text-muted-foreground">
                For TV and WebView apps served from <code>file://</code>. Any site can fake it from a sandboxed
                iframe, so pair it with IP-bound links.
              </p>
              <p v-if="errors['allowNullOrigin']" class="text-sm text-destructive">{{ errors['allowNullOrigin'][0] }}</p>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Proxy S3 key</CardTitle>
          <CardDescription>
            Optional. A read-only key for the proxy nodes, so a leaked one cannot delete anything. Empty uses
            the main key. Applies on their next deploy; try it on one proxy first.
          </CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4">
          <div class="grid gap-2">
            <Label for="sh_s3_access_key">Access key</Label>
            <Input id="sh_s3_access_key" v-model="form.edgeS3.accessKeyId" class="font-mono" autocomplete="off" />
            <p v-if="errors['edgeS3.accessKeyId']" class="text-sm text-destructive">{{ errors['edgeS3.accessKeyId'][0] }}</p>
          </div>
          <div class="grid gap-2">
            <Label for="sh_s3_secret_key">Secret key</Label>
            <Input
              id="sh_s3_secret_key"
              v-model="edgeS3Secret"
              type="password"
              class="font-mono"
              autocomplete="new-password"
              :placeholder="form.edgeS3.secretConfigured ? 'Stored. Leave empty to keep it' : ''"
            />
            <p v-if="errors['edgeS3.secretAccessKey']" class="text-sm text-destructive">{{ errors['edgeS3.secretAccessKey'][0] }}</p>
          </div>
        </CardContent>
      </Card>

      <div class="flex justify-end">
        <Button type="submit" :disabled="saving">{{ saving ? 'Saving...' : 'Save' }}</Button>
      </div>
    </form>
  </div>
</template>
