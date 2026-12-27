<script setup>
import FavoriteButton from '@/components/FavoriteButton.vue'
import { useRecommendations } from '@/services/recommendations'

const { isAuthenticated, result, loading, failed, loadRecommendations } = useRecommendations()

const labels = {
    heading: 'Filmu ieteikumi',
    personalizedHeading: 'Filmu ieteikumi tev',
    loading: 'Ielādē filmu ieteikumus...',
    empty: 'Pašlaik nav pieejamu filmu ieteikumu.',
    error: 'Filmu ieteikumus neizdevās ielādēt.',
    retry: 'Mēģināt vēlreiz',
    details: 'Skatīt detaļas',
    screening: 'Nākamais seanss',
    posterUnavailable: 'Plakāts nav pieejams',
    reason: {
        genreMatch: (genres) => `Tavām interesēm atbilstošie žanri: ${genres}`,
        highlyRated: 'Augstu novērtēta citu lietotāju vidū',
        upcomingScreenings: 'Pieejami gaidāmie seansi',
    },
}

function reasonLabel(reason) {
    switch (reason?.type) {
        case 'genre_match': {
            const genres = reason.genres?.map((genre) => genre.name).filter(Boolean).slice(0, 2)
            return genres?.length ? labels.reason.genreMatch(genres.join(', ')) : ''
        }
        case 'highly_rated':
            return labels.reason.highlyRated
        case 'upcoming_screenings':
            return labels.reason.upcomingScreenings
        default:
            return ''
    }
}

function screeningLabel({ date, time }) {
    const [year, month, day] = date.split('-')
    return `${day}.${month}.${year}. ${time.slice(0, 5)}`
}
</script>

<template>
    <section v-if="isAuthenticated" class="mb-10" aria-labelledby="recommendations-title" :aria-busy="loading">
        <h2 id="recommendations-title" class="section-title mb-4">
            {{ result?.personalized ? labels.personalizedHeading : labels.heading }}
        </h2>

        <div v-if="loading && !result" class="py-8 text-center" role="status">
            <v-progress-circular indeterminate color="#E50914" aria-hidden="true" />
            <p class="movie-meta mt-3 mb-0">{{ labels.loading }}</p>
        </div>

        <v-alert v-else-if="failed" type="error" variant="tonal">
            <div class="d-flex align-center justify-space-between flex-wrap ga-3">
                <span>{{ labels.error }}</span>
                <v-btn variant="outlined" rounded="lg" class="text-none" @click="loadRecommendations">
                    {{ labels.retry }}
                </v-btn>
            </div>
        </v-alert>

        <v-alert v-else-if="result?.movies.length === 0" type="info" variant="tonal">
            {{ labels.empty }}
        </v-alert>

        <v-row v-else-if="result">
            <v-col v-for="movie in result.movies" :key="movie.id" cols="12" sm="6" lg="4">
                <v-card class="recommendation-card d-flex flex-column h-100 rounded-xl">
                    <div class="poster-frame">
                        <v-img v-if="movie.poster" :src="movie.poster" alt="" height="100%">
                            <template #error>
                                <div class="poster-placeholder">{{ labels.posterUnavailable }}</div>
                            </template>
                        </v-img>
                        <div v-else class="poster-placeholder">{{ labels.posterUnavailable }}</div>
                        <FavoriteButton :movie="movie" overlay />
                    </div>

                    <v-card-text class="flex-grow-1 pa-5">
                        <h3 class="movie-title mb-2">{{ movie.name }}</h3>
                        <div class="d-flex flex-wrap align-center ga-2 mb-3">
                            <v-chip v-if="movie.genre" size="small" variant="outlined">{{ movie.genre }}</v-chip>
                            <v-chip v-if="movie.age_restriction" size="small" variant="outlined">
                                {{ movie.age_restriction }}
                            </v-chip>
                            <span v-if="movie.length != null" class="movie-meta">{{ movie.length }} min</span>
                        </div>
                        <p v-if="movie.next_screening" class="mb-2">
                            {{ labels.screening }}:
                            <time :datetime="`${movie.next_screening.date}T${movie.next_screening.time}`">
                                {{ screeningLabel(movie.next_screening) }}
                            </time>
                        </p>
                        <p v-if="reasonLabel(movie.reason)" class="movie-meta mb-0">{{ reasonLabel(movie.reason) }}</p>
                    </v-card-text>

                    <v-card-actions class="px-5 pb-5 pt-0">
                        <v-btn
                            color="#E50914"
                            variant="flat"
                            block
                            rounded="lg"
                            class="text-none details-button"
                            append-icon="mdi-arrow-right"
                            :aria-label="`${labels.details} — ${movie.name}`"
                            :to="{ name: 'FilmasDetalizeti', params: { id: movie.id } }"
                        >
                            {{ labels.details }}
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-col>
        </v-row>
    </section>
</template>

<style scoped>
.section-title {
    font-size: clamp(1.2rem, 2vw, 1.8rem);
    font-weight: 700;
}

.recommendation-card {
    border: 1px solid rgba(255, 255, 255, 0.09);
    background: linear-gradient(180deg, #141926, #0f131d);
    color: #f4f6fb;
    overflow-wrap: anywhere;
}

.poster-frame {
    position: relative;
    height: clamp(230px, 30vw, 320px);
    background: #0a0c12;
}

.poster-placeholder {
    display: grid;
    height: 100%;
    place-items: center;
    color: #d6def0;
}

.movie-title {
    font-size: 1.1rem;
    line-height: 1.25;
}

.movie-meta {
    color: #d6def0;
}

.details-button {
    color: #ffffff !important;
    font-weight: 700;
}
</style>
