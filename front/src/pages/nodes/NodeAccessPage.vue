<script setup lang="ts">
import { ref, onMounted } from 'vue'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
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
import { Copy, Check, RefreshCw, KeyRound, Upload } from '@lucide/vue'
import { toast } from 'vue-sonner'

type Settings = App.Data.AppSettingsData
type Rotation = App.Data.AppSettings.SshKeyRotationData

const settings = ref<Settings | null>(null)
const loading = ref(true)
const busy = ref(false)
const copied = ref(false)
const errors = ref<Record<string, string[]>>({})

const importing = ref(false)
const privateKey = ref('')
const rotation = ref<Rotation | null>(null)

// Write-only: the panel learns whether a key is stored, never the key.
const tailscaleKey = ref('')
const tailscaleBusy = ref(false)

async function saveTailscale() {
  tailscaleBusy.value = true
  errors.value = {}
  try {
    settings.value = await AppSettingsService.setTailscale({ authKey: tailscaleKey.value })
    tailscaleKey.value = ''
    toast.success('Tailscale key saved')
  } catch (error) {
    if (error instanceof ValidationException) errors.value = error.errors
    else if (error instanceof ApiException) toast.error(error.message)
  } finally {
    tailscaleBusy.value = false
  }
}

async function removeTailscale() {
  tailscaleBusy.value = true
  errors.value = {}
  try {
    settings.value = await AppSettingsService.removeTailscale()
    tailscaleKey.value = ''
  } finally {
    tailscaleBusy.value = false
  }
}

async function fetchSettings() {
  try {
    loading.value = true
    settings.value = await AppSettingsService.get()
  } finally {
    loading.value = false
  }
}

async function generate() {
  busy.value = true
  errors.value = {}
  rotation.value = null
  try {
    settings.value = await AppSettingsService.setSshKey({ privateKey: null })
  } finally {
    busy.value = false
  }
}

async function importKey() {
  busy.value = true
  errors.value = {}
  rotation.value = null
  try {
    settings.value = await AppSettingsService.setSshKey({ privateKey: privateKey.value })
    privateKey.value = ''
    importing.value = false
  } catch (error) {
    if (error instanceof ValidationException) errors.value = error.errors
  } finally {
    busy.value = false
  }
}

async function rotate() {
  busy.value = true
  rotation.value = null
  try {
    rotation.value = await AppSettingsService.rotateSshKey()
    settings.value = await AppSettingsService.get()
  } finally {
    busy.value = false
  }
}

async function copyPublicKey() {
  if (!settings.value?.sshPublicKey) return
  await navigator.clipboard.writeText(settings.value.sshPublicKey)
  copied.value = true
  setTimeout(() => (copied.value = false), 1500)
}

onMounted(fetchSettings)
</script>

<template>
  <div class="flex max-w-3xl flex-col gap-6">
    <div v-if="loading" class="flex items-center justify-center py-12">
      <Spinner />
    </div>

    <template v-else>
      <Card>
        <CardHeader>
          <CardTitle>SSH key</CardTitle>
          <CardDescription>
            The panel connects to every node with this key. Add the public key to
            <code>~/.ssh/authorized_keys</code> of the SSH user on each node.
          </CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4">
          <template v-if="settings?.sshPublicKey">
            <div class="grid gap-2">
              <Label for="ssh_public_key">Public key</Label>
              <textarea
                id="ssh_public_key"
                readonly
                rows="3"
                :value="settings.sshPublicKey"
                class="flex w-full rounded-md border border-input bg-muted px-3 py-2 font-mono text-xs"
                @focus="($event.target as HTMLTextAreaElement).select()"
              />
              <p class="text-sm text-muted-foreground">
                Fingerprint <code>{{ settings.sshFingerprint }}</code>
              </p>
            </div>
            <div class="flex flex-wrap gap-2">
              <Button type="button" variant="outline" size="sm" @click="copyPublicKey">
                <Check v-if="copied" class="mr-2 h-4 w-4" />
                <Copy v-else class="mr-2 h-4 w-4" />
                {{ copied ? 'Copied' : 'Copy public key' }}
              </Button>
              <AlertDialog>
                <AlertDialogTrigger as-child>
                  <Button type="button" variant="outline" size="sm" :disabled="busy">
                    <RefreshCw class="mr-2 h-4 w-4" :class="{ 'animate-spin': busy }" />
                    Rotate on all nodes
                  </Button>
                </AlertDialogTrigger>
                <AlertDialogContent>
                  <AlertDialogHeader>
                    <AlertDialogTitle>Rotate the SSH key?</AlertDialogTitle>
                    <AlertDialogDescription>
                      A new key is installed on every node, and the panel switches to it only once every
                      active node accepts it. If one cannot be reached, nothing changes.
                    </AlertDialogDescription>
                  </AlertDialogHeader>
                  <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <AlertDialogAction @click="rotate">Rotate</AlertDialogAction>
                  </AlertDialogFooter>
                </AlertDialogContent>
              </AlertDialog>
              <Button type="button" variant="outline" size="sm" :disabled="busy" @click="importing = !importing">
                <Upload class="mr-2 h-4 w-4" />
                Import a key
              </Button>
            </div>

            <div
              v-if="rotation"
              class="rounded-md border p-3 text-sm"
              :class="rotation.rotated ? 'border-green-500/40' : 'border-destructive/40'"
            >
              <p class="font-medium">
                {{ rotation.rotated ? 'Key rotated on every node.' : 'Not rotated: a node did not accept the new key. The current key stays.' }}
              </p>
              <ul v-if="rotation.nodes.length" class="mt-2 grid gap-1">
                <li v-for="node in rotation.nodes" :key="node.id" class="flex gap-2">
                  <span :class="node.ok ? 'text-green-600' : 'text-destructive'">{{ node.ok ? '✓' : '✗' }}</span>
                  <span>{{ node.name }}</span>
                  <span v-if="node.error" class="truncate text-muted-foreground">— {{ node.error }}</span>
                </li>
              </ul>
              <p v-else class="mt-2 text-muted-foreground">No nodes yet, so there was nothing to install.</p>
            </div>
          </template>

          <template v-else>
            <p class="text-sm text-muted-foreground">No key yet. Generate one, or import a private key you already have.</p>
            <div class="flex gap-2">
              <Button type="button" size="sm" :disabled="busy" @click="generate">
                <KeyRound class="mr-2 h-4 w-4" />
                {{ busy ? 'Generating...' : 'Generate key' }}
              </Button>
              <Button type="button" variant="outline" size="sm" :disabled="busy" @click="importing = !importing">
                <Upload class="mr-2 h-4 w-4" />
                Import a key
              </Button>
            </div>
          </template>

          <form v-if="importing" class="grid gap-2 border-t pt-4" @submit.prevent="importKey">
            <Label for="ssh_private_key">Private key</Label>
            <textarea
              id="ssh_private_key"
              v-model="privateKey"
              placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"
              required
              rows="5"
              class="flex w-full rounded-md border border-input bg-background px-3 py-2 font-mono text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            />
            <p class="text-sm text-muted-foreground">
              Replaces the key without touching the nodes. To change the key on running nodes, rotate instead.
            </p>
            <p v-if="errors.privateKey" class="text-sm text-destructive">{{ errors.privateKey[0] }}</p>
            <div class="flex justify-end gap-2">
              <Button type="button" variant="ghost" @click="importing = false">Cancel</Button>
              <Button type="submit" :disabled="busy">{{ busy ? 'Importing...' : 'Import key' }}</Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Tailscale</CardTitle>
          <CardDescription>
            Optional. Workers join your tailnet when deployed, so the chunk store can be reached privately
            from another provider. Use a reusable auth key.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <form class="grid gap-4" @submit.prevent="saveTailscale">
            <div class="grid gap-2">
              <Label for="tailscale_key">Auth key</Label>
              <Input
                id="tailscale_key"
                v-model="tailscaleKey"
                type="password"
                autocomplete="off"
                :required="!settings?.tailscaleConfigured"
                :placeholder="settings?.tailscaleConfigured ? 'Stored. Leave empty to keep it' : 'tskey-auth-…'"
              />
              <p v-if="errors.authKey" class="text-sm text-destructive">{{ errors.authKey[0] }}</p>
            </div>

            <div class="flex justify-end gap-2">
              <AlertDialog v-if="settings?.tailscaleConfigured">
                <AlertDialogTrigger as-child>
                  <Button type="button" variant="ghost" :disabled="tailscaleBusy">Remove key</Button>
                </AlertDialogTrigger>
                <AlertDialogContent>
                  <AlertDialogHeader>
                    <AlertDialogTitle>Remove the Tailscale key?</AlertDialogTitle>
                    <AlertDialogDescription>
                      Workers already on the tailnet stay on it. Workers deployed from now on do not join.
                    </AlertDialogDescription>
                  </AlertDialogHeader>
                  <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <AlertDialogAction @click="removeTailscale">Remove</AlertDialogAction>
                  </AlertDialogFooter>
                </AlertDialogContent>
              </AlertDialog>
              <Button type="submit" :disabled="tailscaleBusy || !tailscaleKey">{{ tailscaleBusy ? 'Saving...' : 'Save' }}</Button>
            </div>
          </form>
        </CardContent>
      </Card>
    </template>
  </div>
</template>
