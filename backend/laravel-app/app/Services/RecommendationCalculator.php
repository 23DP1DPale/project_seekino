<?php

namespace App\Services;

class RecommendationCalculator
{
    public const LAMBDA = 1;

    public const ALPHA = 0.5;

    public const K = 5;

    public const BETA = 0.8;

    public const EPSILON = 1e-9;

    public const MIN_REASON_CONTRIBUTION = 0.05;

    public const MAX_RECOMMENDATIONS = 6;

    public const VALID_RATINGS = [1, 1.5, 2, 2.5, 3, 3.5, 4, 4.5, 5];

    public function normalizeRating(float $rating): float
    {
        return ($rating - 3) / 2;
    }

    /**
     * @param  iterable<array{genre_id: int, primary: bool}>  $genres
     * @return array<int, float> Weights indexed by unique genre ID.
     */
    public function genreWeights(iterable $genres): array
    {
        $baseWeights = [];

        foreach ($genres as $genre) {
            $id = $genre['genre_id'];
            $baseWeights[$id] = max($baseWeights[$id] ?? 0, $genre['primary'] ? 2 : 1);
        }

        ksort($baseWeights);
        $total = array_sum($baseWeights);

        return array_map(fn (int $weight): float => $weight / $total, $baseWeights);
    }

    /**
     * @param  array<int, float>  $ratings  Individual ratings indexed by movie ID.
     * @param  list<int>  $favoriteMovieIds
     * @param  array<int, array<int, float>>  $weightsByMovie
     * @return array<int, float> Interests indexed by genre ID.
     */
    public function buildProfile(array $ratings, array $favoriteMovieIds, array $weightsByMovie): array
    {
        $signals = [];

        foreach ($ratings as $movieId => $rating) {
            $signals[$movieId] = ['value' => $this->normalizeRating($rating), 'strength' => 1];
        }

        foreach ($favoriteMovieIds as $movieId) {
            $signals[$movieId] ??= ['value' => 1, 'strength' => self::ALPHA];
        }

        ksort($signals);
        $numerators = [];
        $denominators = [];

        foreach ($signals as $movieId => $signal) {
            foreach ($weightsByMovie[$movieId] ?? [] as $genreId => $weight) {
                $weightedStrength = $signal['strength'] * $weight;
                $numerators[$genreId] = ($numerators[$genreId] ?? 0) + $signal['value'] * $weightedStrength;
                $denominators[$genreId] = ($denominators[$genreId] ?? self::LAMBDA) + $weightedStrength;
            }
        }

        $profile = [];

        foreach ($numerators as $genreId => $numerator) {
            $profile[$genreId] = $numerator / $denominators[$genreId];
        }

        return $profile;
    }

    public function isInformative(array $profile): bool
    {
        foreach ($profile as $interest) {
            if (abs($interest) > self::EPSILON) {
                return true;
            }
        }

        return false;
    }

    public function globalMean(float $ratingSum, int $ratingCount): float
    {
        return $ratingCount > 0 ? $ratingSum / $ratingCount : 3.0;
    }

    /**
     * @param  array<int, float>  $profile
     * @param  array<int, float>  $genreWeights
     */
    public function scoreMovie(array $profile, array $genreWeights, bool $personalized, float $globalMean, int $ratingCount, float $ratingSum): array
    {
        $contributions = [];

        foreach ($genreWeights as $genreId => $weight) {
            $contributions[$genreId] = ($profile[$genreId] ?? 0) * $weight;
        }

        $affinity = (float) array_sum($contributions);
        $similarity = ($affinity + 1) / 2;
        $bayesianRating = ($ratingSum + self::K * $globalMean) / ($ratingCount + self::K);
        $quality = ($bayesianRating - 1) / 4;
        $score = $personalized ? self::BETA * $similarity + 0.2 * $quality : $quality;
        $averageRating = $ratingCount > 0 ? $ratingSum / $ratingCount : null;

        return [
            'genre_weights' => $genreWeights,
            'contributions' => $contributions,
            'affinity' => $affinity,
            'similarity' => $similarity,
            'bayesian_rating' => $bayesianRating,
            'quality' => $quality,
            'score' => $score,
            'rating_count' => $ratingCount,
            'rating_sum' => $ratingSum,
            'average_rating' => $averageRating,
            'reason' => $this->reason($affinity, $contributions, $averageRating, $ratingCount),
        ];
    }

    private function reason(float $affinity, array $contributions, ?float $averageRating, int $ratingCount): array
    {
        if ($affinity > 0) {
            $genres = [];

            foreach ($contributions as $genreId => $contribution) {
                if ($contribution >= self::MIN_REASON_CONTRIBUTION) {
                    $genres[] = ['genre_id' => $genreId, 'contribution' => $contribution];
                }
            }

            usort($genres, fn (array $a, array $b): int => ($b['contribution'] <=> $a['contribution'])
                ?: ($a['genre_id'] <=> $b['genre_id']));

            if ($genres !== []) {
                return ['type' => 'genre_match', 'genres' => array_slice($genres, 0, 2)];
            }
        }

        if ($ratingCount >= 5 && $averageRating >= 4) {
            return ['type' => 'highly_rated'];
        }

        return ['type' => 'upcoming_screenings'];
    }
}
