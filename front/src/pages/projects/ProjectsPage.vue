<script setup lang="ts">
import PageHeader from '@/components/PageHeader.vue'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Button } from '@/components/ui/button'
import Spinner from '@/components/ui/spinner/Spinner.vue'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Badge } from '@/components/ui/badge'
import { Check, Copy, Edit, MoreVertical, Plus } from '@lucide/vue'
import { useProjectsStore } from '@/stores/projects'
type Project = App.Data.ProjectData
import { toast } from 'vue-sonner'
import ProjectFormDialog from './components/ProjectFormDialog.vue'
import DeleteProjectButton from './components/DeleteProjectButton.vue'
import ProjectApiKeyButton from './components/ProjectApiKeyButton.vue'

const projectsStore = useProjectsStore()
const route = useRoute()
const router = useRouter()

const loading = ref(false)
const dialogOpen = ref(false)
const editingProject = ref<Project | null>(null)

const projects = computed(() => projectsStore.projects)

const formatDate = (dateString?: string) => {
  if (!dateString) return 'N/A'
  return new Date(dateString).toLocaleDateString()
}

const openCreate = () => {
  editingProject.value = null
  dialogOpen.value = true
}

const openEdit = (project: Project) => {
  editingProject.value = project
  dialogOpen.value = true
}

const handleSetActive = (project: Project) => {
  if (project.ulid === projectsStore.currentProject?.ulid) return
  projectsStore.setCurrent(project.ulid)
  window.location.reload()
}

/** Sanctum keys are `{id}|{secret}`; only the id survives, the secret is hashed. */
const maskedKey = (key: App.Data.ApiTokenData) => `${key.id}|${'•'.repeat(12)}`

const copyId = async (project: Project) => {
  await navigator.clipboard.writeText(project.ulid)
  toast.success('Project ID copied')
}

const load = async () => {
  try {
    loading.value = true
    await projectsStore.fetchProjects()
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await load()
  if (route.query.create === '1') {
    openCreate()
    router.replace({ query: {} })
  }
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-6 p-6">
    <PageHeader title="Projects" description="Each project has its own videos, templates and API key.">
      <template #actions>
        <Button @click="openCreate">
          <Plus class="mr-2 h-4 w-4" />
          New project
        </Button>
      </template>
    </PageHeader>

    <div class="overflow-hidden rounded-lg border">
      <Table>
        <TableHeader class="bg-muted sticky top-0 z-10">
          <TableRow>
            <TableHead>Name</TableHead>
            <TableHead>API key</TableHead>
            <TableHead>Created</TableHead>
            <TableHead class="w-12"><span class="sr-only">Actions</span></TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow v-if="loading">
            <TableCell colspan="4" class="text-center">
              <Spinner />
              Loading projects...
            </TableCell>
          </TableRow>
          <TableRow v-else-if="projects.length === 0">
            <TableCell colspan="4" class="text-center text-muted-foreground py-8">
              <div class="flex flex-col items-center gap-2">
                <p>No projects found</p>
                <Button variant="outline" size="sm" @click="openCreate">
                  <Plus :size="14" class="mr-2" />
                  Create your first project
                </Button>
              </div>
            </TableCell>
          </TableRow>
          <TableRow v-else v-for="project in projects" :key="project.ulid" class="hover:bg-muted/50">
            <TableCell class="font-medium">
              <div class="flex items-center gap-2">
                {{ project.name }}
                <Badge
                  v-if="project.ulid === projectsStore.currentProject?.ulid"
                  variant="secondary"
                  class="text-xs"
                >
                  Active
                </Badge>
              </div>
              <span class="text-xs text-muted-foreground font-mono">{{ project.ulid }}</span>
            </TableCell>
            <TableCell>
              <div v-if="project.apiKey" class="flex flex-col">
                <code class="text-xs font-mono">{{ maskedKey(project.apiKey) }}</code>
                <span class="text-xs text-muted-foreground">
                  {{ project.apiKey.lastUsedAt ? `Last used ${formatDate(project.apiKey.lastUsedAt)}` : 'Never used' }}
                </span>
              </div>
              <span v-else class="text-xs text-muted-foreground">Not generated</span>
            </TableCell>
            <TableCell>{{ formatDate(project.createdAt) }}</TableCell>
            <TableCell class="text-right">
              <DropdownMenu>
                <DropdownMenuTrigger as-child>
                  <Button variant="ghost" size="icon">
                    <MoreVertical :size="16" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem
                    v-if="project.ulid !== projectsStore.currentProject?.ulid"
                    @click="handleSetActive(project)"
                  >
                    <Check :size="16" class="mr-2" />
                    Set active
                  </DropdownMenuItem>
                  <DropdownMenuItem @click="openEdit(project)">
                    <Edit :size="16" class="mr-2" />
                    Edit
                  </DropdownMenuItem>
                  <DropdownMenuItem @click="copyId(project)">
                    <Copy :size="16" class="mr-2" />
                    Copy ID
                  </DropdownMenuItem>
                  <ProjectApiKeyButton :project="project" />
                  <DeleteProjectButton v-if="projects.length > 1" :project="project" />
                </DropdownMenuContent>
              </DropdownMenu>
            </TableCell>
          </TableRow>
        </TableBody>
      </Table>
    </div>

    <ProjectFormDialog v-model:open="dialogOpen" :project="editingProject" />
  </div>
</template>
