<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import PageHeader from '@/components/PageHeader.vue'

/**
 * A section of the panel with pages of its own (Nodes, CDN): one header, one row of tabs, and the
 * tab's page below. Each tab is a route, so every one has its own link. A tab's actions go next to
 * the title through `<Teleport defer to="#section-actions">`.
 */
defineProps<{
  title: string
  description?: string
  tabs: { label: string; to: RouteLocationRaw }[]
  width?: string
}>()
</script>

<template>
  <div class="mx-auto flex w-full flex-col gap-6 p-6" :class="width ?? 'max-w-4xl'">
    <PageHeader :title="title" :description="description">
      <template #actions>
        <div id="section-actions" class="flex flex-wrap items-center gap-2" />
      </template>
    </PageHeader>

    <nav class="-mt-2 flex gap-1 border-b">
      <RouterLink v-for="tab in tabs" :key="tab.label" v-slot="{ href, navigate, isExactActive }" :to="tab.to" custom>
        <a
          :href="href"
          :aria-current="isExactActive ? 'page' : undefined"
          class="-mb-px border-b-2 px-3 pb-2 text-sm font-medium transition-colors"
          :class="isExactActive ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'"
          @click="navigate"
        >
          {{ tab.label }}
        </a>
      </RouterLink>
    </nav>

    <RouterView />
  </div>
</template>
