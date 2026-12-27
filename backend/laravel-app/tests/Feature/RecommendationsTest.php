<?php

namespace Tests\Feature;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RecommendationsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/profile/recommendations';

    private int $hall;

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
        $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00:00', 'UTC'));
        $this->hall = DB::table('halls')->insertGetId(['name' => 'Testa zāle', 'seat_amount' => 1]);
    }

    public function test_missing_and_invalid_tokens_return_the_existing_unauthorized_response(): void
    {
        $error = ['ziņa' => 'Autentifikācijas tokens nav derīgs vai nav norādīts.'];

        $this->getJson(self::ENDPOINT)
            ->assertUnauthorized()
            ->assertExactJson($error);

        $this->withToken('invalid-token')->getJson(self::ENDPOINT)
            ->assertUnauthorized()
            ->assertExactJson($error);
    }

    public function test_personalized_response_contains_only_public_fields_and_all_three_reason_types(): void
    {
        $user = $this->createUser();
        $drama = Genre::create(['name' => 'Drāma']);
        $comedy = Genre::create(['name' => 'Komēdija']);
        $thriller = Genre::create(['name' => 'Trilleris']);

        foreach ([$drama, $comedy, $thriller] as $genre) {
            $history = $this->createMovie("Vērtēta filma: {$genre->name}", $genre);
            $this->rate($user, $history, 5);
        }

        $matching = $this->createMovie('Žanru sakritība', $thriller, $drama, $comedy);
        $highlyRated = $this->createMovie('Augsti vērtēta filma');
        $upcoming = $this->createMovie('Filma ar gaidāmu seansu');
        $this->screen($matching, '14:00');
        $this->screen($matching, '12:00');
        $this->screen($matching, '10:59');
        $this->screen($highlyRated, '13:00');
        $this->screen($upcoming, '11:30');

        for ($index = 0; $index < 5; $index++) {
            $this->rate($this->createUser(), $highlyRated, 5);
        }

        $this->withToken($this->login($user))->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertExactJson([
                'personalized' => true,
                'recommendations' => [
                    $this->expectedCard($matching, '12:00:00', [
                        'type' => 'genre_match',
                        'genres' => [
                            ['id' => $thriller->id, 'name' => $thriller->name],
                            ['id' => $drama->id, 'name' => $drama->name],
                        ],
                    ], $thriller->name),
                    $this->expectedCard($highlyRated, '13:00:00', ['type' => 'highly_rated']),
                    $this->expectedCard($upcoming, '11:30:00', ['type' => 'upcoming_screenings']),
                ],
            ]);
    }

    public function test_non_informative_profile_returns_the_first_six_in_service_order(): void
    {
        $user = $this->createUser();
        $genre = Genre::create(['name' => 'Piedzīvojumi']);
        $history = $this->createMovie('Neitrāls vērtējums', $genre);
        $this->rate($user, $history, 3);

        $movies = [];
        foreach (range(7, 1) as $hourOffset) {
            $movie = $movies[$hourOffset] = $this->createMovie("Filma {$hourOffset}", $genre);
            $this->screen($movie, sprintf('%02d:00', 11 + $hourOffset));
        }

        $this->rate($this->createUser(), $movies[7], 5);
        $this->rate($this->createUser(), $movies[1], 1);

        $this->withToken($this->login($user))->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('personalized', false)
            ->assertJsonCount(6, 'recommendations')
            ->assertJsonPath('recommendations.*.id', [
                $movies[7]->id, $movies[2]->id, $movies[3]->id,
                $movies[4]->id, $movies[5]->id, $movies[6]->id,
            ]);
    }

    public function test_informative_profile_with_no_upcoming_screenings_returns_an_empty_array(): void
    {
        $user = $this->createUser();
        $genre = Genre::create(['name' => 'Animācija']);
        $user->favorites()->attach($this->createMovie('Favorīts', $genre));
        $past = $this->createMovie('Pagājis seanss', $genre);
        $this->screen($past, '10:59');
        $this->screen($past, '11:00');

        $response = $this->withToken($this->login($user))->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertExactJson(['personalized' => true, 'recommendations' => []]);

        $this->assertSame([], json_decode($response->getContent())->recommendations);
    }

    public function test_exclusions_and_recommendations_use_only_the_token_users_profile(): void
    {
        $firstUser = $this->createUser();
        $secondUser = $this->createUser();
        $genre = Genre::create(['name' => 'Fantāzija']);
        $rated = $this->createMovie('Vērtēta filma', $genre);
        $favorite = $this->createMovie('Favorīts', $genre);
        $unseen = $this->createMovie('Neredzēta filma', $genre);
        $this->screen($rated, '12:00');
        $this->screen($favorite, '13:00');
        $this->screen($unseen, '14:00');
        $this->rate($firstUser, $rated, 5);
        $firstUser->favorites()->attach($favorite);
        $secondUser->favorites()->attach($unseen);

        $firstToken = $this->login($firstUser);
        $secondToken = $this->login($secondUser);

        $this->withToken($firstToken)->getJson(self::ENDPOINT."?user_id={$secondUser->id}")
            ->assertOk()
            ->assertJsonPath('personalized', true)
            ->assertJsonPath('recommendations.*.id', [$unseen->id]);

        $this->withToken($secondToken)->getJson(self::ENDPOINT."?user_id={$firstUser->id}")
            ->assertOk()
            ->assertJsonPath('personalized', true)
            ->assertJsonPath('recommendations.*.id', [$rated->id, $favorite->id]);
    }

    private function createUser(): User
    {
        $name = 'viewer-'.++$this->userNumber;

        return User::create([
            'nickname' => $name,
            'email' => "{$name}@example.test",
            'password' => Hash::make('test-password'),
            'role' => 'user',
        ]);
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertOk()->json('tokens.access_token');
    }

    private function createMovie(string $name, Genre ...$genres): Movie
    {
        $movie = Movie::create([
            'name' => $name,
            'length' => 100,
            'description' => 'Filmas apraksts',
            'director' => 'Režisors',
            'age_restriction' => 'U',
            'image' => 'https://example.com/poster.jpg',
        ]);

        foreach ($genres as $index => $genre) {
            $movie->genres()->attach($genre, ['primary_genre' => $index === 0]);
        }

        return $movie;
    }

    private function screen(Movie $movie, string $time): void
    {
        DB::table('screenings')->insert([
            'movie' => $movie->id,
            'screening_date' => '2026-12-23',
            'screening_time' => $time,
            'hall' => $this->hall,
            'cost' => 8,
        ]);
    }

    private function rate(User $user, Movie $movie, float $rating): void
    {
        DB::table('feedbacks')->insert([
            'user' => $user->id,
            'movie' => $movie->id,
            'rating' => $rating,
            'comment' => 'Testa vērtējums',
            'created_at' => '2026-12-01 12:00:00',
        ]);
    }

    private function expectedCard(Movie $movie, string $time, array $reason, ?string $genre = null): array
    {
        return [
            'id' => $movie->id,
            'name' => $movie->name,
            'length' => 100,
            'genre' => $genre,
            'age_restriction' => 'U',
            'poster' => 'https://example.com/poster.jpg',
            'next_screening' => ['date' => '2026-12-23', 'time' => $time, 'datetime' => "2026-12-23 {$time}"],
            'reason' => $reason,
        ];
    }
}
