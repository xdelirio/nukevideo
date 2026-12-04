<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { AlertTriangle, CheckCircle2, ChevronRight, Circle, XCircle } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Progress } from '@/components/ui/progress'
import SetupService from '@/services/SetupService'

type Step = App.Data.SetupStepData
type Check = App.Data.ValidationCheckData

/**
 * The panel's words for the API's step keys, in the order the API sends them, with where each one
 * is fixed. The API only says which steps are done: copy belongs to whoever displays it.
 */
const copy: Record<string, { title: string; description: string; to?: RouteLocationRaw }> = {
  storage: {
    title: 'Storage',
    description: 'The bucket in .env (AWS_*) answers, these credentials can write to it, and its CORS lets the panel upload.',
  },
  ssh_key: {
    title: 'SSH key',
    description: 'The one key the panel connects to every node with.',
    to: { name: 'NodeAccess' },
  },
  worker: {
    title: 'A worker node',
    description: 'Encodes the videos. Deploy one, on a server of its own or on this one: the first worker also hosts the chunk store.',
    to: { name: 'Nodes' },
  },
  delivery: {
    title: 'Delivery secret',
    description: 'Signs every playback link, and every proxy validates it.',
    to: { name: 'CdnDelivery' },
  },
  cloudflare: {
    title: 'Cloudflare token',
    description: "Keeps the CDN domains' DNS records and answers their certificates' challenge.",
    to: { name: 'Cloudflare' },
  },
  cdn_domain: {
    title: 'CDN domain',
    description: 'A primary domain with its certificate: playback links are minted on it.',
    to: { name: 'CdnDomains' },
  },
  proxy: {
    title: 'A proxy node',
    description: 'Serves playback. Deploy one and let it pass its health check.',
    to: { name: 'Nodes' },
  },
  template: {
    title: 'A template',
    description: 'An enabled template in one of your projects: every upload picks one.',
    to: { name: 'Templates' },
  },
}

const steps = ref<Step[]>([])
const checks = ref<Check[]>([])
const checking = ref(false)

const done = computed(() => steps.value.filter(step => step.done).length)
const complete = computed(() => steps.value.length > 0 && done.value === steps.value.length)

async function load() {
  // A checklist that cannot load stays out of the way: the rest of the page still works.
  steps.value = await SetupService.steps().catch(() => [])
}

async function checkStorage() {
  checking.value = true
  try {
    checks.value = await SetupService.checkStorage()
    await load()
  } finally {
    checking.value = false
  }
}

onMounted(load)
</script>

<template>
  <!-- Gone once everything is done: a finished checklist is noise on every visit. -->
  <Card v-if="steps.length && !complete">
    <CardHeader>
      <CardTitle>Get started</CardTitle>
      <CardDescription>
        What this installation still needs before it can take an upload and play it back.
        {{ done }} of {{ steps.length }} done.
      </CardDescription>
      <Progress :model-value="(done / steps.length) * 100" class="mt-2 h-1.5" />
    </CardHeader>
    <CardContent class="flex flex-col divide-y">
      <div v-for="step in steps" :key="step.key" class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0">
        <div class="flex items-start gap-3">
          <CheckCircle2 v-if="step.done" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-500" />
          <Circle v-else class="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
          <div class="flex min-w-0 flex-1 flex-col gap-0.5">
            <span class="text-sm font-medium" :class="{ 'text-muted-foreground line-through': step.done }">
              {{ copy[step.key]?.title ?? step.key }}
            </span>
            <span v-if="!step.done" class="text-xs text-muted-foreground">{{ copy[step.key]?.description }}</span>
            <span v-if="!step.done && step.detail" class="text-xs break-words text-red-500">{{ step.detail }}</span>
          </div>
          <Button
            v-if="step.key === 'storage'"
            size="sm"
            variant="outline"
            :disabled="checking"
            @click="checkStorage"
          >
            {{ checking ? 'Checking…' : 'Check' }}
          </Button>
          <Button v-else-if="!step.done && copy[step.key]?.to" size="sm" variant="ghost" as-child>
            <RouterLink :to="copy[step.key]!.to!">
              Open
              <ChevronRight class="h-4 w-4" />
            </RouterLink>
          </Button>
        </div>

        <!-- What the last storage check found, check by check, in the bucket's own words. -->
        <div v-if="step.key === 'storage' && checks.length" class="ml-7 flex flex-col gap-1.5">
          <div v-for="check in checks" :key="check.key" class="flex items-start gap-2">
            <CheckCircle2 v-if="check.status === 'ok'" class="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-500" />
            <AlertTriangle v-else-if="check.status === 'warning'" class="mt-0.5 h-3.5 w-3.5 shrink-0 text-yellow-500" />
            <XCircle v-else class="mt-0.5 h-3.5 w-3.5 shrink-0 text-red-500" />
            <span class="text-xs">
              <span class="font-medium">{{ check.label }}:</span>
              <span class="text-muted-foreground"> {{ check.output }}</span>
            </span>
          </div>
        </div>
      </div>
    </CardContent>
  </Card>
</template>
