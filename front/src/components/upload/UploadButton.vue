<script setup lang="ts">
import {
  Dialog,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectLabel,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'

import { Button } from '@/components/ui/button'
import { LoaderCircle, Upload } from '@lucide/vue'
import UploadFiles from './UploadFiles.vue'
import { useUploadStore } from '@/stores/upload'
import { storeToRefs } from 'pinia'
import { computed, onMounted, ref } from 'vue'
type Template = App.Data.TemplateData
import TemplateService from '@/services/TemplateService'
import type { AcceptableValue } from 'reka-ui'

const uploadStore = useUploadStore()
const { files, selectedTemplate, selectedPriority, isUploading, isStarting } = storeToRefs(uploadStore)

const priorities: { value: App.Enums.VideoPriority; label: string }[] = [
  { value: 'high', label: 'High priority' },
  { value: 'normal', label: 'Normal priority' },
  { value: 'low', label: 'Low priority' },
]

const templates = ref<Template[]>([])
const dialogOpen = ref(false)

// Files queued but not yet handed to Uppy — these are what a "Upload" click will start,
// so both the template picker and the button stay available even mid-upload.
const pendingCount = computed(() =>
  files.value.filter(f => f.status === 'pending' && f.progress === 0 && !f.uppyFileId).length
)

// The button is one control with three faces, never hidden while there is anything in the list:
// hiding it the instant the queue emptied is what let a second press land on whatever took its
// place. Disabled — and visibly busy — while a batch is being handed over or transferring with
// nothing new queued; a live button again as soon as more files are waiting.
const busy = computed(() => isStarting.value || (isUploading.value && pendingCount.value === 0))
const canStart = computed(() => pendingCount.value > 0 && !!selectedTemplate.value && !isStarting.value)

const handleUpload = () => {
  uploadStore.startUpload()
}

const handleTemplateChange = (value: AcceptableValue) => {
  if (typeof value === 'string') {
    uploadStore.setTemplate(value)
  }
}

// Retired templates are refused by the upload endpoints, so offering one here would only produce a
// 422 at the worst possible moment. Filtered by the API, not here: the panel is not the only client.
const getTemplates = async () => {
  templates.value = await TemplateService.index({ enabled: true })
}

onMounted(getTemplates)
</script>

<template>
  <Dialog v-model:open="dialogOpen">
    <DialogTrigger as-child>
      <Button>
        <Upload class="mr-2 h-4 w-4" />
        Upload video
      </Button>
    </DialogTrigger>
    <!-- A grid track never shrinks below its widest content: without minmax(0, 1fr) a long file
         name widened the dialog past the screen, `truncate` notwithstanding. -->
    <DialogContent
      :show-close-button="true"
      class="sm:max-w-106.25 grid-cols-[minmax(0,1fr)] max-h-[90vh] overflow-y-auto"
    >
      <DialogHeader>
        <DialogTitle>Uploads</DialogTitle>
      </DialogHeader>

      <UploadFiles v-model="files" />

      <div v-if="pendingCount > 0" class="mt-5 grid grid-cols-[minmax(0,1fr)_auto] gap-2">
        <Select v-model="selectedTemplate" @update:model-value="handleTemplateChange">
          <SelectTrigger class="w-full">
            <SelectValue placeholder="Select template" />
          </SelectTrigger>
          <SelectContent>
            <SelectGroup>
              <SelectLabel>Template</SelectLabel>
              <SelectItem v-for="template in templates" :key="template.ulid" :value="template.ulid">
                {{ template.name }}
              </SelectItem>
            </SelectGroup>
          </SelectContent>
        </Select>
        <!-- Only reorders the processing queue: high goes before videos already waiting. -->
        <Select v-model="selectedPriority">
          <SelectTrigger>
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectGroup>
              <SelectLabel>Priority</SelectLabel>
              <SelectItem v-for="priority in priorities" :key="priority.value" :value="priority.value">
                {{ priority.label }}
              </SelectItem>
            </SelectGroup>
          </SelectContent>
        </Select>
      </div>

      <DialogFooter v-if="files.length > 0" class="mt-4 sm:items-center">
        <!-- The template is required server-side. Blocking the click here is the difference
             between a hint and every file flipping to "Error" after the request. -->
        <p v-if="pendingCount > 0 && !selectedTemplate" class="text-xs text-muted-foreground mr-auto">
          Select a template to start uploading.
        </p>
        <Button type="button" :disabled="!canStart" :aria-busy="busy" @click="handleUpload">
          <LoaderCircle v-if="busy" class="w-4 h-4 mr-1 animate-spin" />
          <template v-if="isStarting">Starting…</template>
          <template v-else-if="pendingCount > 0">{{ isUploading ? 'Upload more' : 'Upload' }} ({{ pendingCount }})</template>
          <template v-else-if="isUploading">Uploading…</template>
          <template v-else>Upload</template>
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
