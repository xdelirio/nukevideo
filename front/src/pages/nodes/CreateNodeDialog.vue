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
  DialogTrigger,
} from '@/components/ui/dialog'
import { ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import NodeChoice from './NodeChoice.vue'
import { nodeAccelOptions, nodeTypeOptions, type NodeAccel, type NodeType } from './nodeOptions'
import NodeService from '@/services/NodeService'
import CdnDomainService from '@/services/CdnDomainService'
import { ValidationException } from '@/exceptions/ValidationException'
import { AlertTriangle, Plus } from '@lucide/vue'

const emit = defineEmits<{ created: [] }>()

const dialogOpen = ref(false)
const loading = ref(false)
const errors = ref<Record<string, string[]>>({})


const newNode = ref({
  user: 'root',
  name: '',
  ipAddress: '',
  privateAddress: '',
  type: 'worker' as NodeType,
  accel: 'none' as NodeAccel,
})

// Links are minted on the primary CDN domain: without one a proxy deploys fine and still serves
// nobody, which surfaced only at playback as "No node available". Asked each time Proxy is picked,
// so a domain added in another tab meanwhile is seen. Null (unknown) shows nothing.
const hasPrimaryDomain = ref<boolean | null>(null)

watch(
  () => dialogOpen.value && newNode.value.type === 'proxy',
  async (asking) => {
    if (!asking) return
    try {
      const { domains } = await CdnDomainService.list()
      hasPrimaryDomain.value = domains.some((domain) => domain.isPrimary)
    } catch {
      hasPrimaryDomain.value = null
    }
  },
)

const handleCreate = async () => {
  errors.value = {}
  loading.value = true

  try {
    await NodeService.createNode({
      name: newNode.value.name,
      user: newNode.value.user,
      ipAddress: newNode.value.ipAddress,
      type: newNode.value.type,
      accel: newNode.value.type === 'worker' && newNode.value.accel !== 'none' ? newNode.value.accel : null,
      // Only a proxy shares a cache over the private network, and an empty string is no address.
      privateAddress: newNode.value.type === 'proxy' && newNode.value.privateAddress.trim() ? newNode.value.privateAddress.trim() : null,
    })
    newNode.value = { name: '', user: '', ipAddress: '', privateAddress: '', type: 'worker', accel: 'none' }
    dialogOpen.value = false
    emit('created')
  } catch (error) {
    if (error instanceof ValidationException) {
      errors.value = error.errors
    }
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="dialogOpen">
    <DialogTrigger as-child>
      <Button>
        <Plus class="mr-2 h-4 w-4" />
        New node
      </Button>
    </DialogTrigger>
    <DialogContent class="max-w-2xl max-h-[90vh] overflow-y-auto">
      <DialogHeader>
        <DialogTitle>New node</DialogTitle>
        <DialogDescription>Add a new node by providing its SSH connection details.</DialogDescription>
      </DialogHeader>
      <form @submit.prevent="handleCreate" class="grid gap-4">
        <div class="grid gap-2">
          <Label for="node_name">Name</Label>
          <Input id="node_name" v-model="newNode.name" placeholder="e.g. worker-01" required />
          <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name[0] }}</p>
        </div>
        <div class="grid gap-2">
          <Label for="node_ip">IP address</Label>
          <Input id="node_ip" v-model="newNode.ipAddress" placeholder="e.g. 192.168.1.100" required />
          <p v-if="errors.ipAddress" class="text-sm text-destructive">{{ errors.ipAddress[0] }}</p>
        </div>
        <div class="grid gap-2">
          <Label>Type</Label>
          <NodeChoice id="node_type" v-model="newNode.type" :options="nodeTypeOptions" />
          <p v-if="errors.type" class="text-sm text-destructive">{{ errors.type[0] }}</p>
        </div>
        <div
          v-if="newNode.type === 'proxy' && hasPrimaryDomain === false"
          class="flex items-start gap-3 rounded-md border border-yellow-500/30 bg-yellow-500/10 p-3"
        >
          <AlertTriangle class="h-5 w-5 text-yellow-500 mt-0.5 shrink-0" />
          <p class="text-sm">
            There is no primary CDN domain, so a proxy has nothing to serve viewers on and playback
            fails.
            <RouterLink :to="{ name: 'CdnDomains' }" class="font-medium underline">Add one</RouterLink>
            before deploying it.
          </p>
        </div>
        <div v-if="newNode.type === 'worker'" class="grid gap-2">
          <Label>GPU acceleration</Label>
          <NodeChoice id="node_accel" v-model="newNode.accel" :options="nodeAccelOptions" />
          <p class="text-sm text-muted-foreground">GPU renditions only run on nodes with matching hardware.</p>
          <p v-if="errors.accel" class="text-sm text-destructive">{{ errors.accel[0] }}</p>
        </div>
        <div class="grid gap-2">
          <Label for="node_user">User</Label>
          <Input id="node_user" v-model="newNode.user" placeholder="e.g. root" required />
          <p v-if="errors.user" class="text-sm text-destructive">{{ errors.user }}</p>
        </div>
        <div v-if="newNode.type === 'proxy'" class="grid gap-2">
          <Label for="node_private_address">Private address</Label>
          <Input id="node_private_address" v-model="newNode.privateAddress" placeholder="e.g. 10.0.0.5" />
          <p class="text-sm text-muted-foreground">
            Optional. The node's IP on the private network where the proxies share their caches. Leave it
            empty if the proxy has no private network: it then keeps its cache to itself.
          </p>
          <p v-if="errors.privateAddress" class="text-sm text-destructive">{{ errors.privateAddress[0] }}</p>
        </div>
        <DialogFooter>
          <Button type="submit" :disabled="loading">
            {{ loading ? 'Creating...' : 'Create node' }}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
