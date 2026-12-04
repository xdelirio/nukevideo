import { ApiException } from '@/exceptions/ApiException'
import { ValidationException } from '@/exceptions/ValidationException'
import axios, { type AxiosInstance } from 'axios'

/**
 * Where the API lives: `/api` on the panel's own origin, which is where the release image serves it
 * and where Traefik routes it in development. Absolute, because Uppy resolves its endpoint itself.
 * There is no setting for an API elsewhere: the session cookie the panel signs in with only works
 * on the API's origin, and hosting the panel apart cost a CORS and cookie-domain setup for nothing.
 */
export const API_URL: string = `${window.location.origin}/api`

const apiClient: AxiosInstance = axios.create({
  baseURL: API_URL,
  withCredentials: true,
  withXSRFToken: true,
  headers: {
    'Content-Type': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'Accept': 'application/json',
  },
})


apiClient.interceptors.request.use((config) => {
  const projectUlid = localStorage.getItem('nv:current-project-ulid')
  if (projectUlid && !config.headers['X-Project-Ulid']) {
    config.headers['X-Project-Ulid'] = projectUlid
  }
  return config
})

apiClient.interceptors.response.use(
  response => response,
  (error) => {
    const status = error.response?.status
    const data = error.response?.data
    const message = data?.message || error.message || 'Unknown Error'
    const rawError = data?.error || error.code || 'Error'

    // Expired session: send the user back to login instead of leaving every view broken.
    // A hard navigation (not the router) keeps this module free of circular imports. Not from the
    // setup page either: it is signed out by definition, and its first `/me` answers 401. Nor for
    // `/me` itself, which is how the router asks whether there is a session at all: it sends a
    // signed-out visitor on (to setup, on a fresh install) without the page reloading on the way.
    const signedOutPage = ['/login', '/setup'].some((path) =>
      window.location.pathname.startsWith(path),
    )
    if (status === 401 && !signedOutPage && error.config?.url !== '/me') {
      window.location.assign('/login')
    }

    if (status === 422) {
      return Promise.reject(new ValidationException(message, data.errors, rawError))
    }

    return Promise.reject(new ApiException(message, status, rawError))
  }
)

export default apiClient
