<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Movie;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FeedbackRatingTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_RATINGS = [1, 1.5, 2, 2.5, 3, 3.5, 4, 4.5, 5];

    private int $movieId;

    private int $userId;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->movieId = Movie::query()->create([
            'name' => 'Testa filma',
            'length' => 100,
            'description' => 'Apraksts',
            'director' => 'Režisors',
        ])->id;

        $this->userId = User::query()->create([
            'nickname' => 'Testa lietotājs',
            'email' => 'rating@example.test',
            'password' => 'unused',
        ])->id;

        ApiToken::query()->create([
            'user_id' => $this->userId,
            'token_hash' => hash('sha256', 'feedback-test-token'),
        ]);
    }

    public static function validRatings(): iterable
    {
        foreach (self::VALID_RATINGS as $rating) {
            yield "rating $rating" => [$rating];
        }
    }

    public static function invalidNumbers(): iterable
    {
        foreach ([0, 0.5, 1.1, 2.3, 4.25, 4.51, 5.5] as $rating) {
            yield "rating $rating" => [$rating];
        }
    }

    public static function invalidApiRatings(): iterable
    {
        yield from self::invalidNumbers();
        yield 'null' => [null];
        yield 'text' => ['abc'];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'array' => [[4.5]];
        yield 'numeric string off step' => ['4.51'];
        yield 'precise numeric string' => ['4.50000000000000000001'];
        yield 'float close to valid rating' => [4.500000000000001];
    }

    #[DataProvider('validRatings')]
    public function test_api_accepts_each_allowed_rating(int|float $rating): void
    {
        $this->postRating($rating)
            ->assertCreated()
            ->assertJsonPath('feedback.rating', $rating)
            ->assertJsonPath('average_rating', $rating);

        $this->assertDatabaseHas('feedbacks', [
            'movie' => $this->movieId,
            'user' => $this->userId,
            'rating' => $rating,
        ]);
    }

    #[DataProvider('invalidApiRatings')]
    public function test_api_rejects_invalid_ratings_without_saving(mixed $rating): void
    {
        $this->postRating($rating)
            ->assertUnprocessable()
            ->assertJsonPath('ziņa', 'Ievadītie dati nav derīgi.')
            ->assertJsonStructure(['kļūdas' => ['rating']]);

        $this->assertDatabaseCount('feedbacks', 0);
    }

    public function test_numeric_strings_and_non_half_step_averages_are_supported(): void
    {
        $this->postRating('4.0')->assertCreated()->assertJsonPath('feedback.rating', 4);
        $this->postRating('4.50')->assertCreated()->assertJsonPath('feedback.rating', 4.5);
        $this->postRating(4)->assertCreated()->assertJsonPath('average_rating', 4.2);

        $this->getJson("/api/movies/{$this->movieId}")
            ->assertOk()
            ->assertJsonPath('rating', 4.2);
    }

    public function test_rating_requires_authentication_and_a_rating_field(): void
    {
        $url = "/api/movies/{$this->movieId}/feedbacks";
        $this->postJson($url, ['rating' => 4.5, 'comment' => 'Atsauksme'])->assertUnauthorized();

        $this->withToken('feedback-test-token')
            ->postJson($url, ['comment' => 'Atsauksme'])
            ->assertUnprocessable()
            ->assertJsonStructure(['kļūdas' => ['rating']]);

        $this->assertDatabaseCount('feedbacks', 0);
    }

    #[DataProvider('validRatings')]
    public function test_database_accepts_allowed_insert_and_update(int|float $rating): void
    {
        $id = $this->insertRating($rating);
        $this->assertDatabaseHas('feedbacks', ['id' => $id, 'rating' => $rating]);

        DB::table('feedbacks')->where('id', $id)->update(['rating' => 3]);
        DB::table('feedbacks')->where('id', $id)->update(['rating' => $rating]);
        $this->assertDatabaseHas('feedbacks', ['id' => $id, 'rating' => $rating]);
    }

    public static function invalidDatabaseRatings(): iterable
    {
        yield from self::invalidNumbers();
        yield 'null' => [null];
        yield 'text' => ['abc'];
    }

    #[DataProvider('invalidDatabaseRatings')]
    public function test_database_rejects_invalid_insert_and_update(mixed $rating): void
    {
        $id = $this->insertRating(4.5);

        $this->assertRejectedWrite(fn () => $this->insertRating($rating));
        $this->assertDatabaseCount('feedbacks', 1);

        $this->assertRejectedWrite(fn () => DB::table('feedbacks')->where('id', $id)->update(['rating' => $rating]));
        $this->assertDatabaseHas('feedbacks', ['id' => $id, 'rating' => 4.5]);
    }

    public function test_migration_rollback_and_reapply_preserve_existing_valid_data(): void
    {
        $migration = require database_path('migrations/2026_12_23_000002_enforce_feedbacks_rating_step.php');

        foreach (self::VALID_RATINGS as $rating) {
            $this->insertRating($rating);
        }
        $before = DB::table('feedbacks')->orderBy('id')->get()->toArray();

        $migration->down();
        $this->assertEquals($before, DB::table('feedbacks')->orderBy('id')->get()->toArray());

        // The old range triggers still reject out-of-range inserts and updates.
        $this->assertRejectedWrite(fn () => $this->insertRating(0));
        $this->assertRejectedWrite(fn () => DB::table('feedbacks')->where('id', $before[0]->id)->update(['rating' => 5.5]));

        $temporaryId = $this->insertRating(2.3);
        DB::table('feedbacks')->where('id', $temporaryId)->update(['rating' => 4.25]);
        $this->assertDatabaseHas('feedbacks', ['id' => $temporaryId, 'rating' => 4.25]);
        DB::table('feedbacks')->where('id', $temporaryId)->delete();

        $migration->up();
        $this->assertEquals($before, DB::table('feedbacks')->orderBy('id')->get()->toArray());
        $this->assertRejectedWrite(fn () => $this->insertRating(2.3));
        $this->assertRejectedWrite(fn () => DB::table('feedbacks')->where('id', $before[0]->id)->update(['rating' => 4.25]));
    }

    public function test_migration_fails_with_invalid_existing_ratings_without_changing_data(): void
    {
        $migration = require database_path('migrations/2026_12_23_000002_enforce_feedbacks_rating_step.php');
        $migration->down();

        $this->insertRating(4.5);
        $id = $this->insertRating(4.25);
        $before = DB::table('feedbacks')->orderBy('id')->get()->toArray();

        try {
            $migration->up();
            $this->fail('The migration should reject existing invalid ratings.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('existing ratings', $exception->getMessage());
        }

        $this->assertEquals($before, DB::table('feedbacks')->orderBy('id')->get()->toArray());
        $this->assertDatabaseMissing('sqlite_master', ['type' => 'trigger', 'name' => 'feedbacks_rating_step_insert']);
        $this->assertDatabaseMissing('sqlite_master', ['type' => 'trigger', 'name' => 'feedbacks_rating_step_update']);
        $this->assertRejectedWrite(fn () => $this->insertRating(5.5));

        // Correct only the deliberately invalid fixture in the in-memory database.
        DB::table('feedbacks')->where('id', $id)->update(['rating' => 4]);
        $migration->up();
        $this->assertDatabaseHas('feedbacks', ['id' => $id, 'rating' => 4]);
        $this->assertRejectedWrite(fn () => $this->insertRating(4.25));
    }

    private function postRating(mixed $rating): \Illuminate\Testing\TestResponse
    {
        return $this->withToken('feedback-test-token')->postJson("/api/movies/{$this->movieId}/feedbacks", [
            'rating' => $rating,
            'comment' => 'Atsauksme',
        ]);
    }

    private function insertRating(mixed $rating): int
    {
        return DB::table('feedbacks')->insertGetId([
            'movie' => $this->movieId,
            'user' => $this->userId,
            'rating' => $rating,
            'comment' => 'Atsauksme',
        ]);
    }

    private function assertRejectedWrite(callable $write): void
    {
        try {
            $write();
            $this->fail('The database should reject the invalid rating.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('feedbacks.rating', $exception->getMessage());
        }
    }
}
