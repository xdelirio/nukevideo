<script setup lang="ts">
import PageHeader from '@/components/PageHeader.vue'
import Spinner from '@/components/ui/spinner/Spinner.vue'
import Badge from '@/components/ui/badge/Badge.vue'
import { Button } from '@/components/ui/button'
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
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { ref, onMounted } from 'vue'
import UserService from '@/services/UserService'
type User = App.Data.UserData
import { useAuthStore } from '@/stores/auth'
import { EllipsisVertical, Pencil, Trash2 } from '@lucide/vue'
import CreateUserDialog from './CreateUserDialog.vue'
import EditUserDialog from './EditUserDialog.vue'

const authStore = useAuthStore()
const users = ref<User[]>([])
const loading = ref(true)
const userToDelete = ref<User | null>(null)

const editDialog = ref<InstanceType<typeof EditUserDialog> | null>(null)

const fetchUsers = async () => {
  try {
    users.value = await UserService.getUsers()
  } catch (error) {
    console.error('Error fetching users:', error)
  } finally {
    loading.value = false
  }
}

const onUserUpdated = (updated: User) => {
  const idx = users.value.findIndex(u => u.id === updated.id)
  if (idx !== -1) {
    users.value[idx] = updated
  }
}

const confirmDeleteUser = async () => {
  if (!userToDelete.value) return
  try {
    await UserService.deleteUser(userToDelete.value.id)
    users.value = users.value.filter(u => u.id !== userToDelete.value!.id)
  } catch (error) {
    console.error('Error deleting user:', error)
  } finally {
    userToDelete.value = null
  }
}

onMounted(fetchUsers)
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-6 p-6">
    <PageHeader title="Users" description="Everyone who can sign in to this instance.">
      <template #actions>
        <CreateUserDialog @created="fetchUsers" />
      </template>
    </PageHeader>

    <div v-if="loading" class="flex items-center justify-center py-12">
      <Spinner />
    </div>

    <div v-else-if="users.length === 0" class="text-center text-muted-foreground py-12">
      No users found.
    </div>

    <div v-else class="overflow-hidden rounded-lg border">
      <Table>
        <TableHeader class="bg-muted">
          <TableRow>
            <TableHead>Name</TableHead>
            <TableHead>Email</TableHead>
            <TableHead>Role</TableHead>
            <TableHead class="w-12"></TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow v-for="user in users" :key="user.id">
            <TableCell class="font-medium">{{ user.name }}</TableCell>
            <TableCell>{{ user.email }}</TableCell>
            <TableCell>
              <Badge :variant="user.isAdmin ? 'default' : 'outline'">
                {{ user.isAdmin ? 'Admin' : 'User' }}
              </Badge>
            </TableCell>
            <TableCell>
              <DropdownMenu>
                <DropdownMenuTrigger as-child>
                  <Button variant="ghost" size="icon">
                    <EllipsisVertical class="h-4 w-4" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem @click="editDialog?.show(user)">
                    <Pencil class="mr-2 h-4 w-4" />
                    Edit
                  </DropdownMenuItem>
                  <template v-if="user.id !== authStore.user?.id">
                    <DropdownMenuSeparator />
                    <DropdownMenuItem class="text-destructive" @click="userToDelete = user">
                      <Trash2 class="mr-2 h-4 w-4" />
                      Delete
                    </DropdownMenuItem>
                  </template>
                </DropdownMenuContent>
              </DropdownMenu>
            </TableCell>
          </TableRow>
        </TableBody>
      </Table>
    </div>

    <EditUserDialog ref="editDialog" @updated="onUserUpdated" />
  </div>

  <AlertDialog :open="!!userToDelete" @update:open="(v) => { if (!v) userToDelete = null }">
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>Delete user</AlertDialogTitle>
        <AlertDialogDescription>
          Are you sure you want to delete "{{ userToDelete?.name }}"? This action cannot be undone.
        </AlertDialogDescription>
      </AlertDialogHeader>
      <AlertDialogFooter>
        <AlertDialogCancel>Cancel</AlertDialogCancel>
        <AlertDialogAction @click="confirmDeleteUser">Delete</AlertDialogAction>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
