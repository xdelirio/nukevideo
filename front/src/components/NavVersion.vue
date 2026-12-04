<script setup lang="ts">
import { ref, onMounted } from 'vue'
import { Download } from '@lucide/vue'
import SettingsService from '@/services/SettingsService'

const RELEASES_URL = 'https://github.com/xdelirio/nukevideo/releases'

const version = ref<{ current: string; latest: string; behind: number } | null>(null)

onMounted(async () => {
  try {
    version.value = await SettingsService.versionCheck()
  } catch {
    // version is non-critical; stay silent
  }
})
</script>

<template>
  <a
    v-if="version && version.behind > 0"
    :href="RELEASES_URL"
    target="_blank"
    rel="noopener noreferrer"
    :title="`Latest: ${version.latest}`"
    class="relative flex h-10 items-center gap-2 rounded-lg border border-input bg-background px-4 text-sm font-medium transition-colors hover:bg-accent hover:text-accent-foreground group-data-[collapsible=icon]:hidden"
  >
    <Download class="h-4 w-4 flex-shrink-0" />
    <span class="truncate">Update available</span>
    <span class="absolute right-2 flex h-2 w-2">
      <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75" />
      <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-500" />
    </span>
  </a>

  <!-- Always rendered, its line's height held while the version loads: appearing afterwards, it
       pushed the footer up under the cursor. -->
  <div class="h-4 px-3 text-center text-xs text-muted-foreground group-data-[collapsible=icon]:hidden">
    <template v-if="version">Version v{{ version.current }}</template>
  </div>
</template>
