<?php

namespace Tests\Feature;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\Screening;
use App\Models\User;
use App\Services\RecommendationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecommendationServiceTest extends TestCase
{
    use RefreshDatabase;

    private const DELTA = 1e-10;

    private const CATALOG = [
        'A' => [['Horror', 'Thriller'], 10, 40],
        'B' => [['Drama', 'Thriller'], 10, 40],
        'C' => [['Horror'], 10, 35],
        'D' => [['Horror', 'Thriller'], 10, 40],
        'E' => [['Drama'], 10, 45],
        'F' => [['Thriller', 'Horror'], 10, 45],
        'G' => [['Comedy'], 1, 5],
        'H' => [['Horror'], 10, 45],
        'I' => [['Drama', 'Comedy'], 0, 0],
    ];

    private CarbonImmutable $now;

    private RecommendationService $service;

    private int $hall;

    private int $otherHall;

    private int $userNumber = 0;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Europe/Riga']);
        $this->now = CarbonImmutable::parse('2026-12-23 09:00:00', 'UTC');
        $this->service = app(RecommendationService::class);
        $this->hall = DB::table('halls')->insertGetId(['name' => 'Hall 1', 'seat_amount' => 1]);
        $this->otherHall = DB::table('halls')->insertGetId(['name' => 'Hall 2', 'seat_amount' => 1]);
    }

    public static function approvedProfiles(): iterable
    {
        yield 'A=5 B=1 favorites A,C' => [['A' => 5, 'B' => 1], ['A', 'C'], true, [
            'D' => 0.6961719032, 'F' => 0.6410436981, 'G' => 0.5647887324,
        ]];
        yield 'A=1 B=5' => [['A' => 1, 'B' => 5], [], true, [
            'E' => 0.7292488263, 'I' => 0.6644131455, 'G' => 0.5647887324,
        ]];
        yield 'new user' => [[], [], false, [
            'E' => 0.8462441315, 'F' => 0.8462441315, 'G' => 0.8239436620,
            'I' => 0.7887323944, 'A' => 0.7629107981, 'B' => 0.7629107981,
        ]];
        yield 'only A=3' => [['A' => 3], [], false, [
            'E' => 0.8462441315, 'F' => 0.8462441315, 'G' => 0.8239436620,
            'I' => 0.7887323944, 'B' => 0.7629107981, 'D' => 0.7629107981,
        ]];
        yield 'only favorite C' => [[], ['C'], true, [
            'A' => 0.6414710485, 'D' => 0.6414710485, 'F' => 0.6136932707,
            'E' => 0.5692488263, 'G' => 0.5647887324, 'I' => 0.5577464789,
        ]];
    }

    #[DataProvider('approvedProfiles')]
    public function test_approved_catalog_rankings(array $ratings, array $favorites, bool $personalized, array $expectedScores): void
    {
        $user = $this->user();
        $movies = $this->seedCatalog($user, $ratings, $favorites);
        $result = $this->service->recommend($user, $this->now);

        $this->assertSame($personalized, $result['personalized']);
        $this->assertEqualsWithDelta(295 / 71, $result['global_mean'], self::DELTA);
        $this->assertSame(array_keys($expectedScores), array_map(fn (array $row): string => $row['movie']->name, $result['recommendations']));

        foreach ($result['recommendations'] as $row) {
            $name = $row['movie']->name;
            $this->assertEqualsWithDelta($expectedScores[$name], $row['score'], self::DELTA);
            $this->assertSame($movies[$name]->id, $row['movie_id']);
            $this->assertSame(self::CATALOG[$name][1], $row['rating_count']);
            $this->assertEqualsWithDelta(self::CATALOG[$name][2], $row['rating_sum'], self::DELTA);
            $this->assertGreaterThanOrEqual(0, $row['score']);
            $this->assertLessThanOrEqual(1, $row['score']);
        }

        if ($ratings === ['A' => 5, 'B' => 1]) {
            $genres = Genre::query()->pluck('id', 'name');
            $this->assertEqualsWithDelta(7 / 13, $result['profile'][$genres['Horror']], self::DELTA);
            $this->assertEqualsWithDelta(0, $result['profile'][$genres['Thriller']], self::DELTA);
            $this->assertEqualsWithDelta(-0.4, $result['profile'][$genres['Drama']], self::DELTA);
            $this->assertSame('genre_match', $result['recommendations'][0]['reason']['type']);
            $this->assertSame('genre_match', $result['recommendations'][1]['reason']['type']);
            $this->assertSame('upcoming_screenings', $result['recommendations'][2]['reason']['type']);

            // Removing the rated favorite cannot change the profile or scores.
            $user->favorites()->detach($movies['A']->id);
            $again = $this->service->recommend($user, $this->now);
            $this->assertSame($result['profile'], $again['profile']);
            $this->assertSame(array_column($result['recommendations'], 'score'), array_column($again['recommendations'], 'score'));
        }
    }

    public function test_latest_valid_rating_per_user_and_movie_controls_profile_and_all_statistics(): void
    {
        $user = $this->user();
        $other = $this->user();
        $third = $this->user();
        $history = $this->movie('History', ['Horror']);
        $candidate = $this->movie('Candidate', ['Horror']);
        $unrated = $this->movie('Invalid ratings only');
        $this->screening($candidate, '2026-12-24', '12:00');
        $this->screening($unrated, '2026-12-24', '13:00');

        $this->rating($user, $history, 1, '2026-12-01 10:00:00');
        $this->rating($user, $history, 2, '2026-12-02 10:00:00');
        $this->rating($user, $history, 4.5, '2026-12-02 10:00:00');
        $this->rating($user, $history, 5, '2026-12-01 10:00:00');
        $user->favorites()->attach($history->id);

        $this->rating($other, $candidate, 5, '2026-12-01 10:00:00');
        $this->rating($other, $candidate, 1, '2026-12-02 10:00:00');
        $this->rating($other, $candidate, 4.5, '2026-12-02 10:00:00');
        $this->rating($other, $candidate, 2, '2026-12-01 10:00:00');
        $this->rating($third, $candidate, 3);

        // Simulate older data from before the rating-step constraint, in memory only.
        $migration = require database_path('migrations/2026_12_23_000002_enforce_feedbacks_rating_step.php');
        $migration->down();
        $this->rating($user, $history, 4.25, '2026-12-03 10:00:00');
        $this->rating($other, $candidate, 4.25, '2026-12-03 10:00:00');
        $this->rating($third, $unrated, 2.3);
        $before = DB::table('feedbacks')->orderBy('id')->get()->all();

        $result = $this->service->recommend($user, $this->now);
        $horror = Genre::query()->where('name', 'Horror')->value('id');
        $this->assertEqualsWithDelta(0.375, $result['profile'][$horror], self::DELTA);
        $this->assertEqualsWithDelta(4.0, $result['global_mean'], self::DELTA);
        $this->assertSame([$candidate->id, $unrated->id], array_column($result['recommendations'], 'movie_id'));
        $row = $result['recommendations'][0];
        $this->assertSame(2, $row['rating_count']);
        $this->assertEqualsWithDelta(7.5, $row['rating_sum'], self::DELTA);
        $this->assertEqualsWithDelta(3.75, $row['average_rating'], self::DELTA);
        $this->assertEqualsWithDelta((7.5 + 5 * 4) / 7, $row['bayesian_rating'], self::DELTA);
        $this->assertSame(0, $result['recommendations'][1]['rating_count']);
        $this->assertEquals($before, DB::table('feedbacks')->orderBy('id')->get()->all());

        DB::table('feedbacks')->whereIn('rating', [4.25, 2.3])->delete();
        $migration->up();
    }

    public function test_no_ratings_genreless_movies_equal_weights_and_favorites_changes(): void
    {
        $user = $this->user();
        $history = $this->movie('History', ['Horror']);
        $equal = $this->movie('Equal genres', ['Horror', 'Drama'], false);
        $genreless = $this->movie('No genres');
        $this->screening($history, '2026-12-24', '10:00');
        $this->screening($genreless, '2026-12-24', '11:00');
        $this->screening($equal, '2026-12-24', '12:00');

        $user->load('favorites');
        $before = $this->service->recommend($user, $this->now);
        $this->assertFalse($before['personalized']);
        $this->assertSame(3.0, $before['global_mean']);
        $this->assertSame([$history->id, $genreless->id, $equal->id], array_column($before['recommendations'], 'movie_id'));

        $user->favorites()->attach($history->id);
        $after = $this->service->recommend($user, $this->now);
        $this->assertTrue($after['personalized']);
        $this->assertSame([$equal->id, $genreless->id], array_column($after['recommendations'], 'movie_id'));
        $this->assertSame([0.5, 0.5], array_values($after['recommendations'][0]['genre_weights']));
        $this->assertEqualsWithDelta(1 / 6, $after['recommendations'][0]['affinity'], self::DELTA);
        $this->assertSame('genre_match', $after['recommendations'][0]['reason']['type']);
        $this->assertSame(0.0, $after['recommendations'][1]['affinity']);
        $this->assertEqualsWithDelta(0.5, $after['recommendations'][1]['score'], self::DELTA);

        $user->favorites()->detach($history->id);
        $again = $this->service->recommend($user, $this->now);
        $this->assertFalse($again['personalized']);
        $this->assertSame(array_column($before['recommendations'], 'movie_id'), array_column($again['recommendations'], 'movie_id'));
    }

    public function test_all_candidates_can_be_excluded_by_negative_affinity(): void
    {
        $user = $this->user();
        $history = $this->movie('History', ['Horror']);
        $candidate = $this->movie('Candidate', ['Horror']);
        $this->rating($user, $history, 1);
        $this->screening($candidate, '2026-12-24', '10:00');

        $result = $this->service->recommend($user, $this->now);
        $this->assertTrue($result['personalized']);
        $this->assertSame([], $result['recommendations']);
    }

    public function test_strict_screening_boundary_and_earliest_start_in_application_timezone(): void
    {
        $user = $this->user();
        $past = $this->movie('Past');
        $exact = $this->movie('Exact');
        $later = $this->movie('Later');
        $soonest = $this->movie('Soonest');
        $alternativeDate = $this->movie('Alternative date format');
        $this->screening($past, '2026-12-22', '23:59:59');
        $this->screening($past, '12/22/2026', '23:59:59');
        $this->screening($past, '2026-12-23', '10:59:59');
        $this->screening($exact, '2026-12-23', '11:00');
        $this->screening($exact, '2026-12-23', '11:00:00', $this->otherHall);
        $this->assertSame([], $this->service->recommend($user, $this->now)['recommendations']);

        Screening::create(['movie' => $later->id, 'screening_date' => '2026-12-23', 'screening_time' => '11:01', 'hall' => $this->hall, 'cost' => 8]);
        $this->screening($soonest, '2026-12-24', '12:00:00');
        $this->screening($soonest, '2026-12-23', '11:00:01');
        $this->screening($soonest, '2026-12-23', '10:50');
        Screening::create(['movie' => $alternativeDate->id, 'screening_date' => '12/24/2026', 'screening_time' => '12:00', 'hall' => $this->otherHall, 'cost' => 8]);
        $this->travelTo($this->now);
        $result = $this->service->recommend($user);

        $this->assertSame([$soonest->id, $later->id, $alternativeDate->id], array_column($result['recommendations'], 'movie_id'));
        $this->assertSame('2026-12-23 11:00:01 +02:00', $result['recommendations'][0]['next_screening_at']->format('Y-m-d H:i:s P'));
        $this->travelBack();
    }

    public function test_canceling_signals_and_user_data_isolation(): void
    {
        $first = $this->user();
        $second = $this->user();
        $positive = $this->movie('Positive', ['Horror']);
        $negative = $this->movie('Negative', ['Horror']);
        $favorite = $this->movie('Favorite', ['Drama']);
        $candidate = $this->movie('Candidate', ['Horror']);
        $this->rating($first, $positive, 5);
        $this->rating($first, $negative, 1);
        $this->rating($second, $positive, 4.5);
        $second->favorites()->attach($favorite->id);
        foreach ([$positive, $negative, $favorite, $candidate] as $index => $movie) {
            $this->screening($movie, '2026-12-'.(24 + $index), '12:00');
        }

        $firstResult = $this->service->recommend($first, $this->now);
        $secondResult = $this->service->recommend($second, $this->now);
        $horror = Genre::query()->where('name', 'Horror')->value('id');
        $drama = Genre::query()->where('name', 'Drama')->value('id');

        $this->assertFalse($firstResult['personalized']);
        $this->assertEqualsWithDelta(0, $firstResult['profile'][$horror], self::DELTA);
        $this->assertArrayNotHasKey($drama, $firstResult['profile']);
        $this->assertEqualsCanonicalizing([$favorite->id, $candidate->id], array_column($firstResult['recommendations'], 'movie_id'));
        $this->assertTrue($secondResult['personalized']);
        $this->assertEqualsWithDelta(0.375, $secondResult['profile'][$horror], self::DELTA);
        $this->assertEqualsWithDelta(1 / 3, $secondResult['profile'][$drama], self::DELTA);
        $this->assertEqualsCanonicalizing([$negative->id, $candidate->id], array_column($secondResult['recommendations'], 'movie_id'));
        $this->assertSame($firstResult['global_mean'], $secondResult['global_mean']);
    }

    public function test_quality_breaks_equal_final_scores(): void
    {
        $user = $this->user();
        $history = $this->movie('History', ['Horror']);
        $past = $this->movie('Past');
        $low = $this->movie('Low quality', ['Horror']);
        $high = $this->movie('High quality', ['Drama']);
        $this->rating($user, $history, 4);
        $this->rating($user, $past, 2);
        foreach (range(1, 5) as $index) {
            $reviewer = $this->user();
            $this->rating($reviewer, $low, 1);
            $this->rating($reviewer, $high, 5);
        }
        $this->screening($low, '2026-12-24', '10:00');
        $this->screening($high, '2026-12-24', '11:00');

        $result = $this->service->recommend($user, $this->now);
        $this->assertSame(3.0, $result['global_mean']);
        $this->assertSame([$high->id, $low->id], array_column($result['recommendations'], 'movie_id'));
        $this->assertSame($result['recommendations'][0]['score'], $result['recommendations'][1]['score']);
        $this->assertSame('highly_rated', $result['recommendations'][0]['reason']['type']);
    }

    public function test_rating_count_then_screening_then_movie_id_break_remaining_ties(): void
    {
        $user = $this->user();
        $reviewer = $this->user();
        $later = $this->movie('Later');
        $first = $this->movie('Same screening, smaller ID');
        $second = $this->movie('Same screening, larger ID');
        $moreRatings = $this->movie('More ratings');
        foreach ([$later, $first, $second, $moreRatings] as $movie) {
            $this->rating($reviewer, $movie, 3);
        }
        $this->rating($this->user(), $moreRatings, 3);
        $this->screening($later, '2026-12-24', '12:30');
        $this->screening($second, '2026-12-24', '12:00:00');
        $this->screening($first, '2026-12-24', '12:00', $this->otherHall);
        $this->screening($moreRatings, '2026-12-24', '13:00');

        $result = $this->service->recommend($user, $this->now);
        $this->assertSame([$moreRatings->id, $first->id, $second->id, $later->id], array_column($result['recommendations'], 'movie_id'));
        foreach ($result['recommendations'] as $row) {
            $this->assertEqualsWithDelta(0.5, $row['score'], self::DELTA);
        }
    }

    public function test_query_count_does_not_grow_with_catalog_size(): void
    {
        $user = $this->user();
        $movie = $this->movie('First', ['Drama']);
        $this->screening($movie, '2026-12-24', '10:00');
        $this->assertSame(5, $this->countRecommendationQueries($user));

        foreach (range(1, 20) as $index) {
            $movie = $this->movie('Movie '.$index, ['Drama', 'Comedy']);
            $this->screening($movie, '2026-12-24', sprintf('%02d:15', $index));
            $this->rating($this->user(), $movie, 4.5);
        }

        $this->assertSame(5, $this->countRecommendationQueries($user));
    }

    private function countRecommendationQueries(User $user): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $result = $this->service->recommend($user, $this->now);
            foreach ($result['recommendations'] as $row) {
                $this->assertTrue($row['movie']->relationLoaded('genres'));
            }

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function seedCatalog(User $user, array $ratings, array $favorites): array
    {
        $reviewers = [];
        foreach (range(1, 10) as $index) {
            $reviewers[] = $this->user();
        }

        $movies = [];
        foreach (self::CATALOG as $name => [$genres, $count, $sum]) {
            $movie = $movies[$name] = $this->movie($name, $genres);
            $day = $name === 'H' ? 22 : 24;
            $time = sprintf('%02d:00', 10 + ord($name) - ord('A'));
            $this->screening($movie, '2026-12-'.$day, $time);

            if (isset($ratings[$name])) {
                $this->rating($user, $movie, $ratings[$name]);
                $count--;
                $sum -= $ratings[$name];
            }

            // Give each remaining rating to a different reviewer while preserving count and sum.
            for ($index = 0; $index < $count; $index++) {
                $rating = min(5, $sum - ($count - $index - 1));
                $this->rating($reviewers[$index], $movie, $rating);
                $sum -= $rating;
            }
            $this->assertEqualsWithDelta(0, $sum, self::DELTA);

            if (in_array($name, $favorites, true)) {
                $user->favorites()->attach($movie->id);
            }

            $this->assertSame(self::CATALOG[$name][1], DB::table('feedbacks')->where('movie', $movie->id)->count());
            $this->assertEqualsWithDelta(self::CATALOG[$name][2], DB::table('feedbacks')->where('movie', $movie->id)->sum('rating'), self::DELTA);
        }

        $this->assertDatabaseCount('feedbacks', 71);
        $this->assertEqualsWithDelta(295, DB::table('feedbacks')->sum('rating'), self::DELTA);

        return $movies;
    }

    private function user(): User
    {
        $name = 'reviewer-'.++$this->userNumber;

        return User::create(['nickname' => $name, 'email' => $name.'@example.test', 'password' => 'unused']);
    }

    private function movie(string $name, array $genres = [], bool $hasPrimary = true): Movie
    {
        $movie = Movie::create(['name' => $name, 'length' => 100, 'description' => 'Description', 'director' => 'Director']);

        foreach ($genres as $index => $genreName) {
            $genre = Genre::firstOrCreate(['name' => $genreName]);
            $movie->genres()->attach($genre->id, ['primary_genre' => $hasPrimary && $index === 0]);
        }

        return $movie;
    }

    private function screening(Movie $movie, string $date, string $time, ?int $hall = null): void
    {
        DB::table('screenings')->insert(['movie' => $movie->id, 'screening_date' => $date, 'screening_time' => $time, 'hall' => $hall ?? $this->hall, 'cost' => 8]);
    }

    private function rating(User $user, Movie $movie, float $rating, string $createdAt = '2026-12-01 12:00:00'): void
    {
        DB::table('feedbacks')->insert(['user' => $user->id, 'movie' => $movie->id, 'rating' => $rating, 'comment' => 'Test rating', 'created_at' => $createdAt]);
    }
}
