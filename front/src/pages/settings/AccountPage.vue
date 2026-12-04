<script setup lang="ts">
import PageHeader from '@/components/PageHeader.vue'
import { ref } from 'vue'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { useAuthStore } from '@/stores/auth'
import ProfileService from '@/services/ProfileService'
import { ValidationException } from '@/exceptions/ValidationException'

const authStore = useAuthStore()

const profileForm = ref({
  name: authStore.user?.name ?? '',
  email: authStore.user?.email ?? '',
})

const passwordForm = ref({
  currentPassword: '',
  password: '',
  passwordConfirmation: '',
})

const profileErrors = ref<Record<string, string[]>>({})
const passwordErrors = ref<Record<string, string[]>>({})
const profileLoading = ref(false)
const passwordLoading = ref(false)
const profileSuccess = ref(false)
const passwordSuccess = ref(false)

async function handleUpdateProfile() {
  profileErrors.value = {}
  profileSuccess.value = false
  profileLoading.value = true

  try {
    const updatedUser = await ProfileService.updateProfile(profileForm.value)
    authStore.setUser(updatedUser)
    profileSuccess.value = true
  } catch (error) {
    if (error instanceof ValidationException) {
      profileErrors.value = error.errors
    }
  } finally {
    profileLoading.value = false
  }
}

async function handleUpdatePassword() {
  passwordErrors.value = {}
  passwordSuccess.value = false
  passwordLoading.value = true

  try {
    await ProfileService.updatePassword(passwordForm.value)
    passwordForm.value = { currentPassword: '', password: '', passwordConfirmation: '' }
    passwordSuccess.value = true
  } catch (error) {
    if (error instanceof ValidationException) {
      passwordErrors.value = error.errors
    }
  } finally {
    passwordLoading.value = false
  }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-6">
    <PageHeader title="Account" description="Your profile and password." />

    <Card>
      <CardHeader>
        <CardTitle>Profile</CardTitle>
        <CardDescription>Update your name and email address.</CardDescription>
      </CardHeader>
      <CardContent>
        <form @submit.prevent="handleUpdateProfile" class="grid gap-4">
          <div class="grid gap-2">
            <Label for="name">Name</Label>
            <Input id="name" v-model="profileForm.name" type="text" required />
            <p v-if="profileErrors.name" class="text-sm text-destructive">{{ profileErrors.name[0] }}</p>
          </div>

          <div class="grid gap-2">
            <Label for="email">Email</Label>
            <Input id="email" v-model="profileForm.email" type="email" required />
            <p v-if="profileErrors.email" class="text-sm text-destructive">{{ profileErrors.email[0] }}</p>
          </div>

          <div class="flex items-center justify-end gap-3">
            <p v-if="profileSuccess" class="text-sm text-green-600">Saved.</p>
            <Button type="submit" :disabled="profileLoading">
              {{ profileLoading ? 'Saving...' : 'Save' }}
            </Button>
          </div>
        </form>
      </CardContent>
    </Card>

    <Card>
      <CardHeader>
        <CardTitle>Password</CardTitle>
        <CardDescription>At least 8 characters.</CardDescription>
      </CardHeader>
      <CardContent>
        <form @submit.prevent="handleUpdatePassword" class="grid gap-4">
          <div class="grid gap-2">
            <Label for="current_password">Current password</Label>
            <Input id="current_password" v-model="passwordForm.currentPassword" type="password" required />
            <p v-if="passwordErrors.currentPassword" class="text-sm text-destructive">{{ passwordErrors.currentPassword[0] }}</p>
          </div>

          <div class="grid gap-2">
            <Label for="password">New password</Label>
            <Input id="password" v-model="passwordForm.password" type="password" required />
            <p v-if="passwordErrors.password" class="text-sm text-destructive">{{ passwordErrors.password[0] }}</p>
          </div>

          <div class="grid gap-2">
            <Label for="password_confirmation">Confirm new password</Label>
            <Input id="password_confirmation" v-model="passwordForm.passwordConfirmation" type="password" required />
          </div>

          <div class="flex items-center justify-end gap-3">
            <p v-if="passwordSuccess" class="text-sm text-green-600">Password updated.</p>
            <Button type="submit" :disabled="passwordLoading">
              {{ passwordLoading ? 'Updating...' : 'Update password' }}
            </Button>
          </div>
        </form>
      </CardContent>
    </Card>
  </div>
</template>
