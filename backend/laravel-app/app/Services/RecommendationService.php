<?php

namespace App\Services;

use App\Models\Feedback;
use App\Models\Movie;
use App\Models\Screening;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class RecommendationService
{
    public function __construct(private readonly RecommendationCalculator $calculator) {}

    /**
     * @return array{personalized: bool, profile: array<int, float>, global_mean: float, recommendations: list<array>}
     */
    public function recommend(User $user, ?DateTimeInterface $now = null): array
    {
        $timezone = config('app.timezone');
        $now = $now === null
            ? CarbonImmutable::now($timezone)
            : CarbonImmutable::instance($now)->setTimezone($timezone);

        // Only the latest valid rating per user and movie contributes to any calculation.
        $rankedRatings = Feedback::query()->whereIn('rating', RecommendationCalculator::VALID_RATINGS)
            ->select('movie', 'user as rating_user', 'rating')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY feedbacks.user, feedbacks.movie ORDER BY feedbacks.created_at DESC, feedbacks.id DESC) AS rating_rank')
            ->toBase();

        $statistics = DB::query()->fromSub($rankedRatings, 'ranked_ratings')
            ->where('rating_rank', 1)
            ->select('movie')
            ->selectRaw('COUNT(*) AS rating_count, SUM(rating) AS rating_sum, MAX(CASE WHEN rating_user = ? THEN rating END) AS user_rating', [$user->id])
            ->groupBy('movie')->get()->keyBy('movie');

        $ratings = $statistics->whereNotNull('user_rating')->map(fn ($stats): float => (float) $stats->user_rating)->all();
        $globalMean = $this->calculator->globalMean(
            (float) $statistics->sum('rating_sum'),
            (int) $statistics->sum('rating_count'),
        );

        $favoriteIds = $user->favorites()->pluck('movies.id')->map(fn ($id): int => (int) $id)->all();
        $excludedIds = array_values(array_unique(array_merge(array_keys($ratings), $favoriteIds)));
        $nextScreenings = $this->nextScreenings($now, $excludedIds);

        // Load the genres for rated, favorited and candidate movies in one eager load.
        $movieIds = array_unique(array_merge($excludedIds, array_keys($nextScreenings)));
        $movies = Movie::query()->with('genres')->whereIntegerInRaw('id', $movieIds)->get()->keyBy('id');
        $weightsByMovie = [];

        foreach ($movies as $movie) {
            $weightsByMovie[$movie->id] = $this->calculator->genreWeights(
                $movie->genres->map(fn ($genre): array => [
                    'genre_id' => (int) $genre->id,
                    'primary' => (bool) $genre->pivot->primary_genre,
                ])
            );
        }

        $profile = $this->calculator->buildProfile($ratings, $favoriteIds, $weightsByMovie);
        $personalized = $this->calculator->isInformative($profile);

        $recommendations = [];

        foreach ($nextScreenings as $movieId => $nextScreening) {
            $movie = $movies->get($movieId);
            if ($movie === null) {
                continue;
            }

            $stats = $statistics->get($movieId);

            $calculation = $this->calculator->scoreMovie(
                $profile,
                $weightsByMovie[$movieId],
                $personalized,
                $globalMean,
                (int) ($stats->rating_count ?? 0),
                (float) ($stats->rating_sum ?? 0),
            );

            if ($personalized && $calculation['affinity'] < -RecommendationCalculator::EPSILON) {
                continue;
            }

            $recommendations[] = [
                'movie' => $movie,
                'movie_id' => $movieId,
                'next_screening_at' => $nextScreening,
                ...$calculation,
            ];
        }

        usort($recommendations, fn (array $a, array $b): int => ($b['score'] <=> $a['score'])
            ?: ($b['quality'] <=> $a['quality'])
            ?: ($b['rating_count'] <=> $a['rating_count'])
            ?: ($a['next_screening_at'] <=> $b['next_screening_at'])
            ?: ($a['movie_id'] <=> $b['movie_id']));

        return [
            'personalized' => $personalized,
            'profile' => $profile,
            'global_mean' => $globalMean,
            'recommendations' => array_slice($recommendations, 0, RecommendationCalculator::MAX_RECOMMENDATIONS),
        ];
    }

    /**
     * @param  list<int>  $excludedIds
     * @return array<int, CarbonImmutable>
     */
    private function nextScreenings(CarbonImmutable $now, array $excludedIds): array
    {
        $screenings = Screening::query()
            ->where(function ($query) use ($now): void {
                // The existing admin API also accepts dates SQLite cannot parse with DATE().
                $query->where('screening_date', '>=', $now->toDateString())
                    ->orWhereRaw('DATE(screening_date) IS NULL');
            })
            ->whereIntegerNotInRaw('movie', $excludedIds)
            ->select(['movie', 'screening_date', 'screening_time'])->cursor();

        $nextScreenings = [];

        foreach ($screenings as $screening) {
            // SQLite stores both HH:MM and HH:MM:SS. Parse both in the cinema's timezone.
            $date = $screening->screening_date->format('Y-m-d');
            $start = CarbonImmutable::parse("{$date} {$screening->screening_time}", $now->getTimezone());

            if ($start->greaterThan($now) && (! isset($nextScreenings[$screening->movie]) || $start->lessThan($nextScreenings[$screening->movie]))) {
                $nextScreenings[$screening->movie] = $start;
            }
        }

        return $nextScreenings;
    }
}
