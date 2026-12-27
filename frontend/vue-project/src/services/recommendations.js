import { computed, onScopeDispose, ref, watch } from 'vue'
import { apiBaseUrl } from './api'
import { useAuth } from './auth'

const { token, user, isAuthenticated, authLoading, clearSession } = useAuth()
const sessionToken = computed(() => isAuthenticated.value && !authLoading.value ? token.value : '')
const revision = ref(0)

export function invalidateRecommendations(accessToken) {
  if (accessToken && accessToken === token.value) revision.value += 1
}

export function useRecommendations() {
  const result = ref(null)
  const loading = ref(false)
  const failed = ref(false)
  const sessionVersion = ref(0)
  let request

  async function loadRecommendations() {
    const accessToken = sessionToken.value
    if (!accessToken) return

    request?.abort()
    const controller = new AbortController()
    request = controller
    loading.value = true
    failed.value = false

    try {
      const response = await fetch(`${apiBaseUrl}/api/profile/recommendations`, {
        cache: 'no-store',
        headers: {
          Accept: 'application/json',
          Authorization: `Bearer ${accessToken}`,
        },
        signal: controller.signal,
      })

      if (controller.signal.aborted) return
      if (response.status === 401) {
        clearSession()
        return
      }
      if (!response.ok) throw new Error()

      const payload = await response.json()
      if (controller.signal.aborted) return
      if (typeof payload?.personalized !== 'boolean' || !Array.isArray(payload.recommendations)) {
        throw new Error()
      }

      result.value = {
        personalized: payload.personalized,
        movies: payload.recommendations.slice(0, 6),
      }
    } catch {
      if (!controller.signal.aborted) {
        result.value = null
        failed.value = true
      }
    } finally {
      if (!controller.signal.aborted) {
        request = undefined
        loading.value = false
      }
    }
  }

  watch([sessionToken, () => user.value?.id], () => {
    request?.abort()
    request = undefined
    result.value = null
    failed.value = false
    loading.value = false
    sessionVersion.value += 1
  }, { flush: 'sync' })

  watch([sessionVersion, revision], loadRecommendations, { immediate: true })
  onScopeDispose(() => request?.abort())

  return { isAuthenticated, result, loading, failed, loadRecommendations }
}
