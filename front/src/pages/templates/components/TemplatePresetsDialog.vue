<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Spinner } from '@/components/ui/spinner'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import TemplateService from '@/services/TemplateService'
import { Download, LayoutTemplate } from '@lucide/vue'
import { toast } from 'vue-sonner'

type TemplatePreset = App.Data.TemplatePresetData
type Hardware = 'cpu' | 'intel' | 'nvidia'

/** The adopted preset is now a template of the project, so the page has to reload its list. */
const emit = defineEmits<{ adopted: [] }>()

const open = ref(false)
const presets = ref<TemplatePreset[]>([])
const loading = ref(false)
const loaded = ref(false)
const adoptingSlug = ref<string | null>(null)
const filter = ref<'all' | Hardware>('all')

const HARDWARE_LABELS: Record<Hardware, string> = { cpu: 'CPU', intel: 'Intel QSV', nvidia: 'NVIDIA NVENC' }

// The encoder name carries both facts: `h264_qsv` is H.264 on an Intel GPU, `libx264` on the CPU.
const videoCodec = (preset: TemplatePreset): string => preset.query.outputs?.[0]?.video_codec ?? ''

const hardware = (preset: TemplatePreset): Hardware => {
  const codec = videoCodec(preset)
  if (codec.endsWith('_qsv')) return 'intel'
  if (codec.endsWith('_nvenc')) return 'nvidia'
  return 'cpu'
}

const codecFamily = (preset: TemplatePreset): string => {
  const codec = videoCodec(preset)
  if (codec.includes('264')) return 'H.264'
  if (codec.includes('265') || codec.startsWith('hevc')) return 'H.265'
  if (codec.includes('av1')) return 'AV1'
  return codec
}

const heights = (preset: TemplatePreset): string =>
  (preset.query.outputs?.[0]?.variants ?? [])
    .map((variant: Record<string, unknown>) => (variant.height ? `${variant.height}p` : ''))
    .filter(Boolean)
    .join(' · ')

const filtered = computed(() =>
  filter.value === 'all' ? presets.value : presets.value.filter(p => hardware(p) === filter.value),
)

// Fetched on first open only: the list is static config, and most visits to the page never open it.
watch(open, async isOpen => {
  if (!isOpen || loaded.value) return

  try {
    loading.value = true
    presets.value = await TemplateService.presets()
    loaded.value = true
  } catch (error) {
    console.error('Error fetching presets:', error)
    toast.error('Failed to load the presets')
  } finally {
    loading.value = false
  }
})

const adopt = async (preset: TemplatePreset) => {
  try {
    adoptingSlug.value = preset.slug
    await TemplateService.adoptPreset(preset.slug)
    toast.success(`"${preset.name}" added to your templates`)
    emit('adopted')
    open.value = false
  } catch (error) {
    console.error('Error adopting preset:', error)
    toast.error('Failed to add template')
  } finally {
    adoptingSlug.value = null
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger as-child>
      <slot>
        <Button variant="outline">
          <LayoutTemplate class="mr-2 h-4 w-4" />
          Presets
        </Button>
      </slot>
    </DialogTrigger>
    <DialogContent class="flex max-h-[85vh] flex-col sm:max-w-3xl">
      <DialogHeader>
        <DialogTitle>Presets</DialogTitle>
        <DialogDescription>
          Ready-to-use encoding templates. Adding one copies it into this project, where you can
          edit it like any other.
        </DialogDescription>
      </DialogHeader>

      <Tabs v-model="filter">
        <TabsList>
          <TabsTrigger value="all">All</TabsTrigger>
          <TabsTrigger v-for="(label, key) in HARDWARE_LABELS" :key="key" :value="key">
            {{ label }}
          </TabsTrigger>
        </TabsList>
      </Tabs>

      <div v-if="loading" class="flex justify-center py-8">
        <Spinner />
      </div>

      <div v-else class="-mx-1 grid grid-cols-1 gap-3 overflow-y-auto px-1 pb-1 md:grid-cols-2">
        <div
          v-for="preset in filtered"
          :key="preset.slug"
          class="flex flex-col gap-3 rounded-lg border p-4"
        >
          <div class="flex flex-col gap-1">
            <p class="font-medium leading-tight">{{ preset.name }}</p>
            <p class="text-muted-foreground text-sm">{{ preset.description }}</p>
          </div>
          <div class="flex flex-wrap gap-1.5">
            <Badge variant="secondary">{{ codecFamily(preset) }}</Badge>
            <Badge variant="secondary">{{ HARDWARE_LABELS[hardware(preset)] }}</Badge>
            <Badge variant="outline">{{ heights(preset) }}</Badge>
          </div>
          <Button
            variant="outline"
            size="sm"
            class="mt-auto w-full"
            :disabled="adoptingSlug !== null"
            @click="adopt(preset)"
          >
            <Spinner v-if="adoptingSlug === preset.slug" class="mr-2" />
            <Download v-else :size="14" class="mr-2" />
            {{ adoptingSlug === preset.slug ? 'Adding...' : 'Use this template' }}
          </Button>
        </div>
      </div>
    </DialogContent>
  </Dialog>
</template>
