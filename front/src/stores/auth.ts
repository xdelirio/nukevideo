import { ref, computed } from 'vue'
import { defineStore } from 'pinia'
import AuthService from '@/services/AuthService'
import { useProjectsStore } from '@/stores/projects'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<App.Data.UserData | null>(null)
  const loaded = ref(false)
  /** Null until asked. Only a signed-out visitor asks, and once false it stays false. */
  const setupRequired = ref<boolean | null>(null)

  const isAuthenticated = computed(() => !!user.value)
  const isAdmin = computed(() => user.value?.isAdmin ?? false)
  function hydrateProjects() {
    const projects = user.value?.projects
    if (projects && projects.length > 0) {
      useProjectsStore().hydrate(projects)
    }
  }

  async function fetchUser() {
    try {
      user.value = await AuthService.getUser()
      hydrateProjects()
    } catch {
      user.value = null
    } finally {
      loaded.value = true
    }
  }

  async function fetchSetupStatus() {
    try {
      setupRequired.value = (await AuthService.getSetupStatus()).required
    } catch {
      // Unreachable or failing API: the login page is the safer place to land.
      setupRequired.value = false
    }
  }

  function setUser(newUser: App.Data.UserData) {
    user.value = newUser
    loaded.value = true
    hydrateProjects()
  }

  async function clearUser() {
    await AuthService.logout()
    user.value = null
    useProjectsStore().reset()
  }

  return {
    user,
    loaded,
    setupRequired,
    isAuthenticated,
    isAdmin,
    fetchUser,
    fetchSetupStatus,
    setUser,
    clearUser,
  }
})
