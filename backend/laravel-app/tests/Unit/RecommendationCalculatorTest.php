<?php

namespace Tests\Unit;

use App\Services\RecommendationCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecommendationCalculatorTest extends TestCase
{
    private const DELTA = 1e-10;

    private RecommendationCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new RecommendationCalculator;
    }

    public static function ratings(): iterable
    {
        yield [1, -1.0];
        yield [1.5, -0.75];
        yield [2, -0.5];
        yield [2.5, -0.25];
        yield [3, 0.0];
        yield [3.5, 0.25];
        yield [4, 0.5];
        yield [4.5, 0.75];
        yield [5, 1.0];
    }

    #[DataProvider('ratings')]
    public function test_rating_normalization(float $rating, float $normalized): void
    {
        $this->assertEqualsWithDelta($normalized, $this->calculator->normalizeRating($rating), self::DELTA);
    }

    public function test_genre_weights_are_normalized_over_unique_genres(): void
    {
        $weights = $this->calculator->genreWeights([
            ['genre_id' => 1, 'primary' => false],
            ['genre_id' => 2, 'primary' => false],
            ['genre_id' => 1, 'primary' => true],
            ['genre_id' => 2, 'primary' => false],
        ]);

        $this->assertCount(2, $weights);
        $this->assertEqualsWithDelta(2 / 3, $weights[1], self::DELTA);
        $this->assertEqualsWithDelta(1 / 3, $weights[2], self::DELTA);
        $this->assertEqualsWithDelta(1, array_sum($weights), self::DELTA);
        $this->assertSame([1 => 0.5, 2 => 0.5], $this->calculator->genreWeights([
            ['genre_id' => 1, 'primary' => false],
            ['genre_id' => 2, 'primary' => false],
        ]));
        $this->assertSame([], $this->calculator->genreWeights([]));
    }

    public function test_approved_profile_and_candidate_scores(): void
    {
        $weights = [1 => [1 => 2 / 3, 2 => 1 / 3], 2 => [3 => 2 / 3, 2 => 1 / 3], 3 => [1 => 1.0]];
        $profile = $this->calculator->buildProfile([1 => 5, 2 => 1], [1, 3], $weights);

        $this->assertEqualsWithDelta(7 / 13, $profile[1], self::DELTA);
        $this->assertEqualsWithDelta(0, $profile[2], self::DELTA);
        $this->assertEqualsWithDelta(-0.4, $profile[3], self::DELTA);
        $this->assertTrue($this->calculator->isInformative($profile));
        $this->assertSame($profile, $this->calculator->buildProfile([1 => 5, 2 => 1], [3], $weights));

        $mean = $this->calculator->globalMean(295, 71);
        $this->assertEqualsWithDelta(295 / 71, $mean, self::DELTA);

        $d = $this->calculator->scoreMovie($profile, [1 => 2 / 3, 2 => 1 / 3], true, $mean, 10, 40);
        $f = $this->calculator->scoreMovie($profile, [2 => 2 / 3, 1 => 1 / 3], true, $mean, 10, 45);
        $g = $this->calculator->scoreMovie($profile, [4 => 1.0], true, $mean, 1, 5);

        $this->assertEqualsWithDelta(14 / 39, $d['affinity'], self::DELTA);
        $this->assertEqualsWithDelta((14 / 39 + 1) / 2, $d['similarity'], self::DELTA);
        $this->assertEqualsWithDelta((40 + 5 * $mean) / 15, $d['bayesian_rating'], self::DELTA);
        $this->assertEqualsWithDelta(($d['bayesian_rating'] - 1) / 4, $d['quality'], self::DELTA);
        $this->assertEqualsWithDelta(0.6961719032, $d['score'], self::DELTA);
        $this->assertEqualsWithDelta(0.6410436981, $f['score'], self::DELTA);
        $this->assertEqualsWithDelta(0.5647887324, $g['score'], self::DELTA);
    }

    public function test_neutral_ratings_contribute_to_denominator_and_canceling_signals_are_uninformative(): void
    {
        $weights = [1 => [1 => 1.0], 2 => [1 => 1.0]];
        $profile = $this->calculator->buildProfile([1 => 5, 2 => 3], [2], $weights);
        $this->assertEqualsWithDelta(1 / 3, $profile[1], self::DELTA);

        $canceled = $this->calculator->buildProfile([1 => 5, 2 => 1], [], $weights);
        $this->assertEqualsWithDelta(0, $canceled[1], self::DELTA);
        $this->assertFalse($this->calculator->isInformative($canceled));
        $this->assertFalse($this->calculator->isInformative([1 => RecommendationCalculator::EPSILON]));
        $this->assertTrue($this->calculator->isInformative([1 => -2 * RecommendationCalculator::EPSILON]));
    }

    public function test_no_ratings_no_genres_and_uninformative_scoring(): void
    {
        $this->assertSame(3.0, $this->calculator->globalMean(0, 0));
        $this->assertSame([], $this->calculator->buildProfile([1 => 5], [2], []));
        $score = $this->calculator->scoreMovie([1 => 0.5], [], true, 3, 0, 0);
        $this->assertSame(0.0, $score['affinity']);
        $this->assertEqualsWithDelta(0.5, $score['similarity'], self::DELTA);
        $this->assertEqualsWithDelta(0.5, $score['score'], self::DELTA);
        $this->assertNull($score['average_rating']);

        $coldScore = $this->calculator->scoreMovie([], [1 => 1.0], false, 4, 5, 25);
        $this->assertEqualsWithDelta(0.875, $coldScore['score'], self::DELTA);
        $this->assertSame($coldScore['quality'], $coldScore['score']);
    }

    public function test_reasons_use_positive_contribution_threshold_and_actual_average(): void
    {
        $reason = $this->calculator->scoreMovie([1 => 0.2, 2 => 0.6, 3 => 0.4, 4 => -0.2], [1 => 0.25, 2 => 0.25, 3 => 0.25, 4 => 0.25], true, 3, 5, 25)['reason'];
        $this->assertSame('genre_match', $reason['type']);
        $this->assertSame([2, 3], array_column($reason['genres'], 'genre_id'));
        $this->assertEqualsWithDelta(0.15, $reason['genres'][0]['contribution'], self::DELTA);

        $threshold = $this->calculator->scoreMovie([1 => 0.1], [1 => 0.5, 2 => 0.5], true, 3, 0, 0)['reason'];
        $this->assertSame('genre_match', $threshold['type']);
        $this->assertEqualsWithDelta(0.05, $threshold['genres'][0]['contribution'], self::DELTA);

        $this->assertSame(['type' => 'highly_rated'], $this->calculator->scoreMovie([1 => 0.049], [1 => 1.0], true, 1, 5, 20)['reason']);
        $this->assertSame(['type' => 'highly_rated'], $this->calculator->scoreMovie([1 => 0.2, 2 => -0.4], [1 => 0.5, 2 => 0.5], true, 3, 5, 20)['reason']);
        $this->assertSame(['type' => 'upcoming_screenings'], $this->calculator->scoreMovie([], [], false, 5, 5, 19.5)['reason']);
        $this->assertSame(['type' => 'upcoming_screenings'], $this->calculator->scoreMovie([], [], false, 5, 4, 20)['reason']);
    }

    public function test_score_stays_in_unit_interval(): void
    {
        foreach ([-1, 0, 1] as $interest) {
            foreach ([1, 3, 5] as $mean) {
                foreach ([1, 5] as $rating) {
                    foreach ([true, false] as $personalized) {
                        $score = $this->calculator->scoreMovie([1 => $interest], [1 => 1.0], $personalized, $mean, 10, 10 * $rating)['score'];
                        $this->assertGreaterThanOrEqual(0, $score);
                        $this->assertLessThanOrEqual(1, $score);
                    }
                }
            }
        }
    }
}
