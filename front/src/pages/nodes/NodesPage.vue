<script setup lang="ts">
import Spinner from '@/components/ui/spinner/Spinner.vue'
import { Button } from '@/components/ui/button'
import { computed, ref, onMounted, onUnmounted } from 'vue'
import NodeService, { type NodeList } from '@/services/NodeService'
type Node = App.Data.NodeData
import CreateNodeDialog from './CreateNodeDialog.vue'
import NodeTable from './NodeTable.vue'
import NodeOperationsDialog from './NodeOperationsDialog.vue'
import NodeEnvironmentDialog from './NodeEnvironmentDialog.vue'
import { AlertTriangle, Settings, ScrollText } from '@lucide/vue'

const nodesData = ref<NodeList>({ nodes: [], deployBlockers: { worker: [], proxy: [] } })
// Said before anyone presses deploy: each message names where the missing setting is set. Only for
// the types there are nodes of: a fresh fleet would otherwise be told to set a chunk store that its
// first worker fills in by itself, or a token secret before it has a proxy to need one.
const blockers = computed(() => {
  const types = new Set(nodesData.value.nodes.map(node => node.type))
  const relevant = (Object.keys(nodesData.value.deployBlockers) as App.Enums.NodeType[]).filter(type => types.has(type))

  return [...new Set(relevant.flatMap(type => nodesData.value.deployBlockers[type]))]
})
const loading = ref(true)

let pollInterval: ReturnType<typeof setInterval> | null = null

const fetchNodes = async () => {
  try {
    nodesData.value = await NodeService.getNodes()
  } catch (error) {
    console.error('Error fetching nodes:', error)
  } finally {
    loading.value = false
  }
}

const envDialogRef = ref<InstanceType<typeof NodeEnvironmentDialog>>()
const logsDialog = ref<InstanceType<typeof NodeOperationsDialog>>()

const openEnvDialog = () => {
  envDialogRef.value?.show()
}

const onNodeUpdated = (updated: Node) => {
  const idx = nodesData.value.nodes.findIndex((n) => n.id === updated.id)
  if (idx !== -1) {
    nodesData.value.nodes[idx] = updated
  }
}

onMounted(async () => {
  await fetchNodes()
  pollInterval = setInterval(fetchNodes, 10000)
})

onUnmounted(() => {
  if (pollInterval) clearInterval(pollInterval)
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <Teleport defer to="#section-actions">
      <Button variant="outline" @click="openEnvDialog()">
        <Settings class="mr-2 h-4 w-4" />
        Environment
      </Button>
      <Button variant="outline" @click="logsDialog?.show()">
        <ScrollText class="mr-2 h-4 w-4" />
        Logs
      </Button>
      <CreateNodeDialog @created="fetchNodes" />
    </Teleport>

    <div
      v-if="blockers.length"
      class="flex items-start gap-3 rounded-md border border-yellow-500/30 bg-yellow-500/10 p-3"
    >
      <AlertTriangle class="h-5 w-5 text-yellow-500 mt-0.5 shrink-0" />
      <ul class="grid gap-1 text-sm">
        <li v-for="blocker in blockers" :key="blocker">{{ blocker }}</li>
      </ul>
    </div>

    <div v-if="loading" class="flex items-center justify-center py-12">
      <Spinner />
    </div>

    <div v-else-if="nodesData.nodes.length === 0" class="text-center text-muted-foreground py-12">
      No nodes yet.
    </div>

    <NodeTable
      v-else
      :nodes="nodesData.nodes"
      :deploy-blockers="nodesData.deployBlockers"
      @updated="onNodeUpdated"
      @deleted="fetchNodes"
      @operation="fetchNodes"
      @logs="(nodeId) => logsDialog?.show(nodeId)"
    />

    <NodeEnvironmentDialog ref="envDialogRef" />
    <NodeOperationsDialog ref="logsDialog" :nodes="nodesData.nodes" />
  </div>
</template>
