<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import AuthService from '@/services/AuthService'
import { ApiException } from '@/exceptions/ApiException'
import { ValidationException } from '@/exceptions/ValidationException'
import { useAuthStore } from '@/stores/auth'

const router = useRouter()
const auth = useAuthStore()

const form = ref<App.Data.Auth.SetupData>({
  name: '',
  email: '',
  password: '',
})

const errors = ref<Record<string, string[]>>({})
const loading = ref(false)

async function handleSetup() {
  errors.value = {}
  loading.value = true

  try {
    await AuthService.setup(form.value)
    // Closed for good now: a later sign-out must land on the login page, not back here.
    auth.setupRequired = false
    await auth.fetchUser()
    router.push('/')
  } catch (error) {
    if (error instanceof ValidationException) {
      errors.value = error.errors
    } else if (error instanceof ApiException && error.status === 403) {
      // Someone else finished setup first: what is left is signing in.
      auth.setupRequired = false
      router.push({ name: 'Login' })
    }
    console.error(error)
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center px-4">
    <Card class="w-full max-w-md">
      <CardHeader class="text-center">
        <img src="/logo.svg" alt="NukeVideo" class="mx-auto mb-2 size-12 dark:hidden" />
        <img src="/logo-dark.svg" alt="NukeVideo" class="mx-auto mb-2 hidden size-12 dark:block" />
        <CardTitle class="text-2xl">Welcome to NukeVideo</CardTitle>
        <CardDescription>Create the administrator account to finish setting up</CardDescription>
      </CardHeader>
      <CardContent>
        <form @submit.prevent="handleSetup" class="grid gap-4">
          <div class="grid gap-2">
            <Label for="name">Name</Label>
            <Input id="name" v-model="form.name" placeholder="Admin" required />
            <p v-if="errors.name" class="text-sm text-destructive">{{ errors.name[0] }}</p>
          </div>

          <div class="grid gap-2">
            <Label for="email">Email</Label>
            <Input id="email" v-model="form.email" type="email" placeholder="email@example.com" required />
            <p v-if="errors.email" class="text-sm text-destructive">{{ errors.email[0] }}</p>
          </div>

          <div class="grid gap-2">
            <Label for="password">Password</Label>
            <Input
              id="password"
              v-model="form.password"
              type="password"
              placeholder="8+ characters"
              minlength="8"
              required
            />
            <p v-if="errors.password" class="text-sm text-destructive">{{ errors.password[0] }}</p>
          </div>

          <Button type="submit" class="w-full" :disabled="loading">
            {{ loading ? 'Creating...' : 'Create admin account' }}
          </Button>
        </form>
      </CardContent>
    </Card>
  </div>
</template>
