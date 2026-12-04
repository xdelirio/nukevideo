<script setup lang="ts">
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Switch } from '@/components/ui/switch'
import { ref } from 'vue'
import NodeChoice from './NodeChoice.vue'
import { nodeAccelOptions, type NodeAccel } from './nodeOptions'
import NodeService from '@/services/NodeService'
type Node = App.Data.NodeData
import { ValidationException } from '@/exceptions/ValidationException'

const emit = defineEmits<{ updated: [node: Node] }>()

const dialogOpen = ref(false)
const loading = ref(false)
const errors = ref<Record<string, string[]>>({})

type EditableNode = Omit<Node, 'accel'> & {
  user: string
  privateAddress: string
  accel: NodeAccel
}
const node = ref<EditableNode>({} as EditableNode)

const show = (initialNode: Node) => {
  const raw: Node = JSON.parse(JSON.stringify(initialNode))
  node.value = {
    ...raw,
    user: raw.user ?? '',
    privateAddress: raw.privateAddress ?? '',
    accel: raw.accel ?? 'none',
  }
  errors.value = {}
  dialogOpen.value = true
}

const handleUpdate = async () => {
  errors.value = {}
  loading.value = true

  try {
    const updated = await NodeService.updateNode(node.value.id, {
      ...node.value,
      accel: node.value.accel === 'none' ? null : node.value.accel,
      // Only a proxy shares a cache over the private network; an empty field clears the address
      // rather than storing an empty string as one.
      privateAddress: node.value.type === 'proxy' && node.value.privateAddress.trim() ? node.value.privateAddress.trim() : null,
    })
    dialogOpen.value = false
    emit('updated', updated)
  } catch (error) {
    if (error instanceof ValidationException) {
      errors.value = error.errors
    }
  } finally {
    loading.value = false
  }
}

defineExpose({ show })
</script>

<template>
  <Dialog v-model:open="dialogOpen">
    <DialogContent class="max-w-2xl max-h-[90vh] overflow-y-auto">
      <DialogHeader>
        <DialogTitle>Edit node</DialogTitle>
        <DialogDescription>Update node configuration.</DialogDescription>
      </DialogHeader>
      <form @submit.prevent="handleUpdate" class="grid gap-4">
        <div class="grid gap-2">
          <Label for="edit_node_name">Name</Label>
          <Input id="edit_node_name" v-model="node.name" placeholder="e.g. worker-01" required />
          <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name[0] }}</p>
        </div>
        <div class="grid gap-2">
          <Label for="edit_node_ip">IP</Label>
          <Input id="edit_node_ip" v-model="node.ipAddress" placeholder="e.g. 10.0.0.0" required />
          <p v-if="errors.ipAddress" class="text-sm text-destructive">{{ errors.ipAddress }}</p>
        </div>
        <div class="grid gap-2">
          <Label for="edit_node_user">User</Label>
          <Input id="edit_node_user" v-model="node.user" placeholder="e.g. root" required />
          <p v-if="errors.user" class="text-sm text-destructive">{{ errors.user[0] }}</p>
        </div>
        <div v-if="node.type === 'proxy'" class="grid gap-2">
          <Label for="edit_node_private_address">Private address</Label>
          <Input id="edit_node_private_address" v-model="node.privateAddress" placeholder="e.g. 10.0.0.5" />
          <p class="text-sm text-muted-foreground">
            Optional. The node's IP on the private network where the proxies share their caches. Leave it
            empty if the proxy has no private network: it then keeps its cache to itself. Redeploy the
            node after changing it.
          </p>
          <p v-if="errors.privateAddress" class="text-sm text-destructive">{{ errors.privateAddress[0] }}</p>
        </div>
        <div v-if="node.type === 'proxy'" class="grid gap-2">
          <div class="flex items-center justify-between">
            <Label for="edit_node_draining">Draining</Label>
            <Switch id="edit_node_draining" v-model="node.isDraining" />
          </div>
          <p class="text-sm text-muted-foreground">
            Takes the proxy out of the CDN domains' DNS and off the shared-cache ring (its videos move
            to the other proxies, cold) while it finishes the connections it has. Without a Cloudflare
            token, remove its address from the records yourself. Use it before maintenance.
          </p>
        </div>
        <div v-if="node.type === 'worker'" class="grid gap-2">
          <Label>GPU acceleration</Label>
          <NodeChoice id="edit_node_accel" v-model="node.accel" :options="nodeAccelOptions" />
          <p class="text-sm text-muted-foreground">GPU renditions only run on nodes with matching hardware. Redeploy after changing it.</p>
          <p v-if="errors.accel" class="text-sm text-destructive">{{ errors.accel[0] }}</p>
        </div>

        <div class="grid gap-2">
          <Label for="edit_node_env">Environment overrides</Label>
          <textarea
            id="edit_node_env"
            v-model="node.env"
            rows="6"
            class="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring font-mono"
          />
          <p class="text-sm text-muted-foreground">One KEY=VALUE per line, over the shared node environment.</p>
          <p v-if="errors.env" class="text-sm text-destructive">{{ errors.env[0] }}</p>
        </div>

        <DialogFooter>
          <Button type="submit" :disabled="loading">
            {{ loading ? 'Saving...' : 'Save changes' }}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
