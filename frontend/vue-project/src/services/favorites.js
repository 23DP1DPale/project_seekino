import { computed, readonly, ref, watch } from 'vue'
import { apiBaseUrl } from './api'
import { useAuth } from './auth'
import { invalidateRecommendations } from './recommendations'

const { token, isAuthenticated, authLoading } = useAuth()
const sessionToken = computed(() => isAuthenticated.value && !authLoading.value ? token.value : '')
const favorites = ref([])
const favoriteIds = computed(() => new Set(favorites.value.map((movie) => String(movie.id))))
const pendingIds = ref(new Set())
const favoritesLoading = ref(false)
const favoritesLoaded = ref(false)
const favoritesError = ref('')
const favoritesNotice = ref('')
let sessionVersion = 0

function requestFavorites(accessToken, path = '', method = 'GET') {
  return fetch(`${apiBaseUrl}/api/profile/favorites${path}`, {
    method,
    cache: 'no-store',
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${accessToken}`,
    },
  })
}

async function loadFavorites() {
  const accessToken = sessionToken.value

  if (!accessToken || favoritesLoading.value || favoritesLoaded.value) return

  const version = sessionVersion
  favoritesLoading.value = true
  if (favoritesNotice.value === favoritesError.value) favoritesNotice.value = ''
  favoritesError.value = ''

  try {
    const response = await requestFavorites(accessToken)
    if (!response.ok) throw new Error()

    const movies = await response.json()
    if (!Array.isArray(movies)) throw new Error()

    if (version === sessionVersion) {
      favorites.value = movies
      favoritesLoaded.value = true
    }
  } catch {
    if (version === sessionVersion) {
      favoritesError.value = 'Neizdevās ielādēt favorītus. Mēģini vēlreiz.'
      favoritesNotice.value = favoritesError.value
    }
  } finally {
    if (version === sessionVersion) favoritesLoading.value = false
  }
}

async function toggleFavorite(movie) {
  const accessToken = sessionToken.value
  const id = String(movie.id)

  if (!accessToken || !favoritesLoaded.value || pendingIds.value.has(id)) return

  const version = sessionVersion
  const removing = favoriteIds.value.has(id)
  pendingIds.value.add(id)

  try {
    const response = await requestFavorites(accessToken, `/${encodeURIComponent(id)}`, removing ? 'DELETE' : 'POST')
    if (!response.ok) throw new Error()

    if (version !== sessionVersion) return

    if (removing) {
      favorites.value = favorites.value.filter((favorite) => String(favorite.id) !== id)
    } else {
      favorites.value = [...favorites.value, movie]
    }
    invalidateRecommendations(accessToken)
  } catch {
    if (version === sessionVersion) {
      favoritesNotice.value = removing
        ? 'Neizdevās noņemt filmu no favorītiem. Mēģini vēlreiz.'
        : 'Neizdevās pievienot filmu favorītiem. Mēģini vēlreiz.'
    }
  } finally {
    if (version === sessionVersion) pendingIds.value.delete(id)
  }
}

// Sesijas maiņas brīdī notīra arī nepabeigto pieprasījumu stāvokli.
// Iepriekšējās sesijas atbildes nedrīkst mainīt jaunās sesijas datus.
watch(sessionToken, (accessToken) => {
  sessionVersion += 1
  favorites.value = []
  pendingIds.value.clear()
  favoritesLoading.value = false
  favoritesLoaded.value = false
  favoritesError.value = ''
  favoritesNotice.value = ''

  if (accessToken) {
    const version = sessionVersion
    queueMicrotask(() => {
      if (version === sessionVersion) loadFavorites()
    })
  }
}, { immediate: true, flush: 'sync' })

export function useFavorites() {
  return {
    favorites: readonly(favorites),
    favoriteIds,
    pendingIds: readonly(pendingIds),
    favoritesLoading: readonly(favoritesLoading),
    favoritesLoaded: readonly(favoritesLoaded),
    favoritesError: readonly(favoritesError),
    favoritesNotice,
    loadFavorites,
    toggleFavorite,
  }
}
