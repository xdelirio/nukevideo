<script setup lang="ts" generic="T extends string">
import { Label } from '@/components/ui/label'
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group'

// A handful of options, all in sight at once, where a select would hide them behind a click.
defineProps<{
  id: string
  options: { value: T; label: string }[]
}>()

const model = defineModel<T>({ required: true })
</script>

<template>
  <RadioGroup v-model="model" class="flex flex-wrap gap-x-6 gap-y-2">
    <div v-for="option in options" :key="option.value" class="flex items-center gap-2">
      <RadioGroupItem :id="`${id}_${option.value}`" :value="option.value" />
      <Label :for="`${id}_${option.value}`" class="font-normal">{{ option.label }}</Label>
    </div>
  </RadioGroup>
</template>
