import HomePage from '@/pages/home/HomePage.vue'
import ProjectsPage from '@/pages/projects/ProjectsPage.vue'
import TemplatesPage from '@/pages/templates/TemplatesPage.vue'
import EditTemplatePage from '@/pages/templates/EditTemplatePage.vue'
import VideoPage from '@/pages/videos/VideoPage.vue'
import VideosPage from '@/pages/videos/VideosPage.vue'
import NodesPage from '@/pages/nodes/NodesPage.vue'
import UsersPage from '@/pages/users/UsersPage.vue'
import AccountPage from '@/pages/settings/AccountPage.vue'
import ActivityLogPage from '@/pages/settings/ActivityLogPage.vue'
import ApiKeysPage from '@/pages/settings/ApiKeysPage.vue'
import NodeAccessPage from '@/pages/nodes/NodeAccessPage.vue'
import CdnDomainsPage from '@/pages/cdn/CdnDomainsPage.vue'
import CdnDeliveryPage from '@/pages/cdn/CdnDeliveryPage.vue'
import CloudflarePage from '@/pages/cdn/CloudflarePage.vue'
import SectionLayout from '@/components/SectionLayout.vue'
import LoginPage from '@/pages/auth/LoginPage.vue'
import SetupPage from '@/pages/auth/SetupPage.vue'
import NotFoundPage from '@/pages/errors/NotFoundPage.vue'
import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    { name: 'Login', path: '/login', component: LoginPage, meta: { guest: true } },
    { name: 'Setup', path: '/setup', component: SetupPage, meta: { guest: true } },
    // Instance-wide analytics: bandwidth totals, viewer IPs and top videos across every tenant.
    // The API backing it is admin-only, so the page is too.
    { name: 'Home', path: '/', component: HomePage, meta: { admin: true, title: 'Home' } },
    { name: 'Videos', path: '/videos', component: VideosPage },
    { name: 'Video', path: '/videos/:id', component: VideoPage, meta: { title: 'Video' } },
    { name: 'Templates', path: '/templates', component: TemplatesPage },
    { name: 'CreateTemplate', path: '/templates/create', component: EditTemplatePage, meta: { title: 'New template' } },
    { name: 'EditTemplate', path: '/templates/:id', component: EditTemplatePage, meta: { title: 'Edit template' } },
    { name: 'Projects', path: '/projects', component: ProjectsPage },
    {
      path: '/nodes',
      component: SectionLayout,
      meta: { admin: true, title: 'Nodes' },
      props: {
        title: 'Nodes',
        description: 'Workers encode videos; proxies deliver them.',
        width: 'max-w-7xl',
        tabs: [
          { label: 'Nodes', to: { name: 'Nodes' } },
          { label: 'Access', to: { name: 'NodeAccess' } },
        ],
      },
      children: [
        { name: 'Nodes', path: '', component: NodesPage },
        { name: 'NodeAccess', path: 'access', component: NodeAccessPage },
      ],
    },
    { name: 'Users', path: '/users', component: UsersPage, meta: { admin: true } },
    { name: 'Account', path: '/settings/account', component: AccountPage },
    { name: 'ActivityLog', path: '/settings/activity-log', component: ActivityLogPage, meta: { title: 'Activity log' } },
    { name: 'ApiKeys', path: '/settings/api-keys', component: ApiKeysPage, meta: { title: 'API keys' } },
    {
      path: '/cdn',
      component: SectionLayout,
      meta: { admin: true, title: 'CDN' },
      props: {
        title: 'CDN',
        description: 'How playback links reach viewers: the domains, the links themselves, and the DNS behind them.',
        tabs: [
          { label: 'Domains', to: { name: 'CdnDomains' } },
          { label: 'Delivery', to: { name: 'CdnDelivery' } },
          { label: 'Cloudflare', to: { name: 'Cloudflare' } },
        ],
      },
      children: [
        { path: '', redirect: { name: 'CdnDomains' } },
        { name: 'CdnDomains', path: 'domains', component: CdnDomainsPage },
        { name: 'CdnDelivery', path: 'delivery', component: CdnDeliveryPage },
        { name: 'Cloudflare', path: 'cloudflare', component: CloudflarePage },
      ],
    },
    // Where these pages were before the admin area was grouped into sections.
    { path: '/settings/app', redirect: { name: 'NodeAccess' } },
    { path: '/settings/cdn', redirect: { name: 'CdnDelivery' } },
    { path: '/settings/cdn-domains', redirect: { name: 'CdnDomains' } },
    // Last: any path no route above matches. The server answers every unknown path with the
    // panel (it cannot know the panel's routes), so the panel has to say it is not a page.
    { name: 'Not found', path: '/:pathMatch(.*)*', component: NotFoundPage, meta: { title: 'Not found' } },
  ],
})

/** Where a signed-in user belongs when they have no particular destination. Home is admin-only,
 *  so it cannot double as the fallback — that would bounce a non-admin between the two forever. */
const landingRoute = (isAdmin: boolean) => ({ name: isAdmin ? 'Home' : 'Videos' })

router.beforeEach(async (to) => {
  const authStore = useAuthStore()
  if (!authStore.isAuthenticated && !authStore.loaded) {
    await authStore.fetchUser()
  }

  // A fresh install has no account to sign in with: until one exists, every signed-out visit goes
  // to setup, and once it does, setup is not a page anymore.
  if (!authStore.isAuthenticated) {
    if (authStore.setupRequired === null) {
      await authStore.fetchSetupStatus()
    }
    if (authStore.setupRequired !== (to.name === 'Setup')) {
      return { name: authStore.setupRequired ? 'Setup' : 'Login' }
    }
  }

  const isGuest = to.meta.guest === true

  if (isGuest && authStore.isAuthenticated) {
    return landingRoute(authStore.isAdmin)
  }

  if (!isGuest && !authStore.isAuthenticated) {
    return { name: 'Login' }
  }

  if (to.meta.admin && !authStore.isAdmin) {
    return landingRoute(authStore.isAdmin)
  }
})

export default router
