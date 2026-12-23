<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from '@/services/auth'
import { useFavorites } from '@/services/favorites'

const props = defineProps({
    movie: { type: Object, required: true },
    overlay: Boolean,
})
const route = useRoute()
const router = useRouter()
const { isAuthenticated, authLoading } = useAuth()
const { favoriteIds, pendingIds, favoritesLoading, favoritesLoaded, loadFavorites, toggleFavorite } = useFavorites()
const isFavorite = computed(() => favoriteIds.value.has(String(props.movie.id)))
const busy = computed(() => favoritesLoading.value || pendingIds.value.has(String(props.movie.id)))
const label = computed(() => {
    if (!isAuthenticated.value) return 'Pieslēdzies, lai pievienotu filmu favorītiem'
    if (busy.value) return 'Favorīti tiek atjaunoti'
    if (!favoritesLoaded.value) return 'Mēģināt vēlreiz ielādēt favorītus'
    return isFavorite.value ? 'Noņemt no favorītiem' : 'Pievienot favorītiem'
})

function handleClick() {
    if (busy.value || authLoading.value) return

    if (!isAuthenticated.value) {
        router.push({ path: '/login', query: { redirect: route.fullPath } })
        return
    }

    if (!favoritesLoaded.value) {
        loadFavorites()
        return
    }

    toggleFavorite(props.movie)
}
</script>

<template>
    <span class="favorite-control" :class="{ 'favorite-control--overlay': overlay }">
        <v-tooltip :text="label" location="top">
            <template #activator="{ props: tooltipProps }">
                <v-btn
                    v-bind="tooltipProps"
                    :icon="isFavorite ? 'mdi-heart' : 'mdi-heart-outline'"
                    :class="{ 'favorite-button--active': isFavorite }"
                    :aria-label="`${label} — ${movie.title || movie.name || 'Filma'}`"
                    :aria-pressed="isAuthenticated && favoritesLoaded ? isFavorite : undefined"
                    :loading="busy"
                    :disabled="busy || authLoading"
                    class="favorite-button"
                    variant="flat"
                    size="44"
                    @click.stop="handleClick"
                />
            </template>
        </v-tooltip>
    </span>
</template>

<style scoped>
.favorite-control {
    display: inline-flex;
    flex: 0 0 auto;
}

.favorite-control--overlay {
    position: absolute;
    top: 12px;
    right: 12px;
    z-index: 1;
}

.favorite-button {
    background: #141926;
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.3);
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.35);
}

.favorite-button--active {
    color: #ff5a64;
}

.favorite-button:focus-visible {
    outline: 2px solid #ffffff;
    outline-offset: 2px;
}
</style>
