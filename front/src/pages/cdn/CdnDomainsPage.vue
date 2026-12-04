<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'
import { AlertTriangle, Copy, EllipsisVertical, RefreshCw, ShieldCheck, Star, Trash2 } from '@lucide/vue'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Spinner } from '@/components/ui/spinner'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { ApiException } from '@/exceptions/ApiException'
import { ValidationException } from '@/exceptions/ValidationException'
import CdnDomainService from '@/services/CdnDomainService'
import { formatDate } from '@/utils/timeFormatter'

type CdnDomain = App.Data.CdnDomainData

// The domain's tri-state as the selects spell it: null on the wire is `default` here.
type ProxiedChoice = 'default' | 'proxied' | 'dns'
const PROXIED_OPTIONS: { value: ProxiedChoice; label: string }[] = [
  { value: 'default', label: 'Cloudflare default' },
  { value: 'proxied', label: 'Proxied' },
  { value: 'dns', label: 'DNS only' },
]
const toChoice = (proxied: boolean | null): ProxiedChoice =>
  proxied === null ? 'default' : proxied ? 'proxied' : 'dns'
const fromChoice = (choice: ProxiedChoice): boolean | null =>
  choice === 'default' ? null : choice === 'proxied'

const domains = ref<CdnDomain[]>([])
const addresses = ref<string[]>([])
const cloudflareConfigured = ref(false)
const tls = ref(true)
const loading = ref(true)
const refreshing = ref(false)

async function fetchDomains(silent = false) {
  if (silent) refreshing.value = true
  else loading.value = true
  try {
    const list = await CdnDomainService.list()
    domains.value = list.domains
    addresses.value = list.addresses
    cloudflareConfigured.value = list.cloudflareConfigured
    tls.value = list.tls
  } catch (error) {
    if (error instanceof ApiException) {
      toast.error(error.message)
    }
  } finally {
    loading.value = false
    refreshing.value = false
  }
}

const newDomain = ref({ hostname: '', proxied: 'default' as ProxiedChoice })
const creating = ref(false)
const errors = ref<Record<string, string[]>>({})

async function handleCreate() {
  errors.value = {}
  creating.value = true
  try {
    const domain = await CdnDomainService.create({
      hostname: newDomain.value.hostname.trim(),
      cloudflareProxied: fromChoice(newDomain.value.proxied),
    })
    newDomain.value = { hostname: '', proxied: 'default' }
    toast.success(`${domain.hostname} added`)
    await fetchDomains(true)
  } catch (error) {
    if (error instanceof ValidationException) {
      errors.value = error.errors
    } else if (error instanceof ApiException) {
      toast.error(error.message)
    }
  } finally {
    creating.value = false
  }
}

async function promote(domain: CdnDomain) {
  try {
    await CdnDomainService.update(domain.id, { isPrimary: true })
    toast.success(`${domain.hostname} is now the primary domain`)
    await fetchDomains(true)
  } catch (error) {
    toast.error(error instanceof ApiException ? error.message : 'Failed to promote the domain')
  }
}

async function setProxied(domain: CdnDomain, choice: ProxiedChoice) {
  try {
    const updated = await CdnDomainService.update(domain.id, {
      cloudflareProxied: fromChoice(choice),
    })
    domains.value = domains.value.map((d) => (d.id === updated.id ? updated : d))
    toast.success(`Cloudflare setting saved for ${domain.hostname}`)
  } catch (error) {
    toast.error(error instanceof ApiException ? error.message : 'Failed to save the setting')
  }
}

// Issuance runs in a queued job (a DNS challenge takes a while), so the list is read again a
// little later to pick up the outcome; the refresh button covers a slower one.
const CERTIFICATE_RECHECK_MS = 15000
let recheckTimer: ReturnType<typeof setTimeout> | undefined

async function requestCertificate(domain: CdnDomain) {
  try {
    await CdnDomainService.requestCertificate(domain.id)
    toast.success(`Certificate requested for ${domain.hostname}`, {
      description: 'It is issued in the background. Refresh in a minute to see the result.',
    })
    clearTimeout(recheckTimer)
    recheckTimer = setTimeout(() => fetchDomains(true), CERTIFICATE_RECHECK_MS)
  } catch (error) {
    toast.error(error instanceof ApiException ? error.message : 'Failed to request the certificate')
  }
}

// Dialog open state is kept apart from the target so that AlertDialogAction auto-closing the
// dialog never nulls the domain mid-request.
const domainToDelete = ref<CdnDomain | null>(null)
const deleteOpen = ref(false)

function askDelete(domain: CdnDomain) {
  domainToDelete.value = domain
  deleteOpen.value = true
}

async function confirmDelete() {
  const domain = domainToDelete.value
  if (!domain) return
  try {
    await CdnDomainService.delete(domain.id)
    toast.success(`${domain.hostname} deleted`)
    await fetchDomains(true)
  } catch (error) {
    toast.error(error instanceof ApiException ? error.message : 'Failed to delete the domain')
  } finally {
    deleteOpen.value = false
    domainToDelete.value = null
  }
}

async function copyAddresses() {
  await navigator.clipboard.writeText(addresses.value.join('\n'))
  toast.success('Addresses copied')
}

const isExpired = (domain: CdnDomain) =>
  domain.certificateExpiresAt !== null && new Date(domain.certificateExpiresAt) < new Date()

onMounted(() => fetchDomains())
onBeforeUnmount(() => clearTimeout(recheckTimer))
</script>

<template>
  <div class="flex flex-col gap-6">
    <Teleport defer to="#section-actions">
      <Button variant="outline" :disabled="loading || refreshing" @click="fetchDomains(true)">
        <RefreshCw class="mr-2 h-4 w-4" :class="{ 'animate-spin': refreshing }" />
        Refresh
      </Button>
    </Teleport>

    <!-- Every certificate is issued over Cloudflare's DNS challenge: without a token none can
         be, and an HTTPS edge refuses every domain that has none. -->
    <div
      v-if="!loading && tls && !cloudflareConfigured"
      class="flex items-start gap-3 rounded-md border border-yellow-500/30 bg-yellow-500/10 p-3"
    >
      <AlertTriangle class="h-5 w-5 text-yellow-500 mt-0.5 shrink-0" />
      <p class="text-sm">
        No Cloudflare token is configured, so no domain can get its certificate and the proxies
        refuse to serve them.
        <RouterLink :to="{ name: 'Cloudflare' }" class="font-medium underline">Add one</RouterLink>
        first.
      </p>
    </div>

    <div v-if="loading" class="flex justify-center py-10">
      <Spinner />
    </div>

    <template v-else>
      <Card>
        <CardHeader>
          <CardTitle>New domain</CardTitle>
          <CardDescription>
            The first domain becomes the primary, the one links are minted with. The others are
            warm fallbacks: ready to serve, and promoted by hand if the primary is lost.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <form class="grid gap-4" @submit.prevent="handleCreate">
            <div class="grid gap-4 sm:grid-cols-[1fr_12rem]">
              <div class="grid gap-2">
                <Label for="cdn_domain_hostname">Hostname</Label>
                <Input
                  id="cdn_domain_hostname"
                  v-model="newDomain.hostname"
                  placeholder="e.g. cdn.example.com"
                  class="font-mono"
                  autocomplete="off"
                  required
                />
                <p v-if="errors.hostname" class="text-sm text-destructive">{{ errors.hostname[0] }}</p>
              </div>
              <div class="grid gap-2">
                <Label for="cdn_domain_proxied">Cloudflare proxy</Label>
                <Select v-model="newDomain.proxied">
                  <SelectTrigger id="cdn_domain_proxied" class="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem v-for="option in PROXIED_OPTIONS" :key="option.value" :value="option.value">
                      {{ option.label }}
                    </SelectItem>
                  </SelectContent>
                </Select>
                <p v-if="errors.cloudflareProxied" class="text-sm text-destructive">
                  {{ errors.cloudflareProxied[0] }}
                </p>
              </div>
            </div>
            <div class="flex justify-end">
              <Button type="submit" :disabled="creating">
                {{ creating ? 'Adding...' : 'Add domain' }}
              </Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Domains</CardTitle>
          <CardDescription>
            Each domain gets its own certificate, renewed before it expires and pushed to the proxies.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <div class="overflow-hidden rounded-lg border">
            <Table>
              <TableHeader class="bg-muted">
                <TableRow>
                  <TableHead>Hostname</TableHead>
                  <TableHead>Certificate</TableHead>
                  <TableHead class="w-40">Cloudflare</TableHead>
                  <TableHead class="w-12"></TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-if="domains.length === 0">
                  <TableCell colspan="4" class="text-center text-muted-foreground">
                    No domains yet. Playback links need at least one.
                  </TableCell>
                </TableRow>
                <TableRow v-for="domain in domains" v-else :key="domain.id">
                  <TableCell>
                    <div class="flex items-center gap-2">
                      <span class="font-mono font-medium">{{ domain.hostname }}</span>
                      <Badge v-if="domain.isPrimary">Primary</Badge>
                      <Badge v-else variant="outline">Fallback</Badge>
                    </div>
                  </TableCell>
                  <TableCell class="max-w-xs text-sm whitespace-normal">
                    <template v-if="domain.hasCertificate && domain.certificateExpiresAt">
                      <span v-if="isExpired(domain)" class="text-destructive">
                        Expired on {{ formatDate(domain.certificateExpiresAt) }}
                      </span>
                      <span v-else>Valid until {{ formatDate(domain.certificateExpiresAt) }}</span>
                    </template>
                    <span v-else-if="!tls" class="text-muted-foreground">Not needed (plain HTTP)</span>
                    <span v-else class="text-muted-foreground">Not issued yet</span>
                    <p v-if="domain.certificateError" class="text-xs text-destructive">
                      {{ domain.certificateError }}
                    </p>
                  </TableCell>
                  <TableCell>
                    <Select
                      :model-value="toChoice(domain.cloudflareProxied)"
                      @update:model-value="setProxied(domain, $event as ProxiedChoice)"
                    >
                      <SelectTrigger class="h-8 w-full" :aria-label="`Cloudflare proxy for ${domain.hostname}`">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem v-for="option in PROXIED_OPTIONS" :key="option.value" :value="option.value">
                          {{ option.label }}
                        </SelectItem>
                      </SelectContent>
                    </Select>
                  </TableCell>
                  <TableCell>
                    <DropdownMenu>
                      <DropdownMenuTrigger as-child>
                        <Button variant="ghost" size="icon" :aria-label="`Actions for ${domain.hostname}`">
                          <EllipsisVertical class="h-4 w-4" />
                        </Button>
                      </DropdownMenuTrigger>
                      <DropdownMenuContent align="end">
                        <DropdownMenuItem v-if="!domain.isPrimary" @click="promote(domain)">
                          <Star class="mr-2 h-4 w-4" />
                          Make primary
                        </DropdownMenuItem>
                        <DropdownMenuItem v-if="tls" @click="requestCertificate(domain)">
                          <ShieldCheck class="mr-2 h-4 w-4" />
                          {{ domain.hasCertificate ? 'Renew certificate now' : 'Issue certificate now' }}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem class="text-destructive" @click="askDelete(domain)">
                          <Trash2 class="mr-2 h-4 w-4" />
                          Delete
                        </DropdownMenuItem>
                      </DropdownMenuContent>
                    </DropdownMenu>
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>DNS records</CardTitle>
          <CardDescription>
            <template v-if="cloudflareConfigured">
              NukeVideo keeps every domain's records in Cloudflare pointed at these addresses. A domain
              outside the token's zones needs them created by hand.
            </template>
            <template v-else>
              Without a Cloudflare token, create an A record (AAAA for an IPv6 address) for every
              domain, pointing at each of these addresses, and update them when proxies come and go.
            </template>
          </CardDescription>
        </CardHeader>
        <CardContent class="grid gap-4">
          <div v-if="addresses.length" class="flex items-start gap-2">
            <pre class="flex-1 rounded bg-muted px-3 py-2 font-mono text-sm">{{ addresses.join('\n') }}</pre>
            <Button variant="outline" size="icon" aria-label="Copy the addresses" @click="copyAddresses">
              <Copy class="h-4 w-4" />
            </Button>
          </div>
          <p v-else class="text-sm text-muted-foreground">
            No proxy with a public address is serving yet. The addresses show up here once one is
            deployed; a proxy on a private address is never published, and is yours to point at.
          </p>
          <p v-if="tls && !cloudflareConfigured" class="text-sm text-muted-foreground">
            Certificates are issued over a Cloudflare DNS challenge, so they need a Cloudflare API token
            for the domains' zones. Add one under
            <RouterLink :to="{ name: 'Cloudflare' }" class="text-foreground underline underline-offset-4">
              Cloudflare</RouterLink>.
          </p>
        </CardContent>
      </Card>
    </template>

    <AlertDialog v-model:open="deleteOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>Delete {{ domainToDelete?.hostname }}?</AlertDialogTitle>
          <AlertDialogDescription>
            The proxies stop serving it and its Cloudflare records are removed, so links already handed
            out with it stop working.
            <template v-if="domainToDelete?.isPrimary && domains.length > 1">
              It is the primary domain: the oldest fallback with a certificate becomes the primary
              (the oldest of all if none has one).
            </template>
            <template v-else-if="domainToDelete?.isPrimary">
              It is the only domain: no playback link can be minted until another is added.
            </template>
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel>Cancel</AlertDialogCancel>
          <AlertDialogAction @click="confirmDelete">Delete</AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </div>
</template>
