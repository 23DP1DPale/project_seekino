<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class FavoritesTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Favorites tests require an in-memory SQLite database.');
        }
    }

    public function test_empty_favorites_list(): void
    {
        $this->withToken($this->login($this->createUser()))
            ->getJson('/api/profile/favorites')
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_movie_can_be_added_to_favorites(): void
    {
        $user = $this->createUser();
        $movie = $this->createMovie();

        $this->withToken($this->login($user))
            ->postJson("/api/profile/favorites/{$movie->id}")
            ->assertCreated()
            ->assertJsonPath('movie_id', $movie->id);

        $this->assertDatabaseHas('favorites', ['user' => $user->id, 'movie' => $movie->id]);
        $this->assertDatabaseCount('favorites', 1);
    }

    public function test_favorites_list_matches_movie_catalog_format_and_orders_newest_first(): void
    {
        $this->freezeTime();
        $first = $this->createMovie('A filma');
        $second = $this->createMovie('B filma');
        $this->createMovie('C filma');
        $this->withToken($this->login($this->createUser()));

        $this->postJson("/api/profile/favorites/{$first->id}")->assertCreated();
        $this->postJson("/api/profile/favorites/{$second->id}")->assertCreated();

        $catalog = $this->getJson('/api/movies')->assertOk()->json();

        $this->getJson('/api/profile/favorites')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $second->id)
            ->assertJsonPath('1.id', $first->id)
            ->assertExactJson([$catalog[1], $catalog[0]]);
    }

    public function test_adding_the_same_movie_twice_is_idempotent(): void
    {
        $user = $this->createUser();
        $movie = $this->createMovie();
        $this->withToken($this->login($user));

        $this->postJson("/api/profile/favorites/{$movie->id}")->assertCreated();
        $favorite = DB::table('favorites')->first();
        $this->travel(1)->minute();

        $this->postJson("/api/profile/favorites/{$movie->id}")
            ->assertOk()
            ->assertJsonPath('movie_id', $movie->id);

        $this->assertDatabaseCount('favorites', 1);
        $this->assertDatabaseHas('favorites', (array) $favorite);
    }

    public function test_movie_can_be_removed_from_favorites(): void
    {
        $user = $this->createUser();
        $movie = $this->createMovie();
        $this->withToken($this->login($user));
        $this->postJson("/api/profile/favorites/{$movie->id}")->assertCreated();

        $this->deleteJson("/api/profile/favorites/{$movie->id}")
            ->assertOk()
            ->assertJsonPath('movie_id', $movie->id);

        $this->assertDatabaseMissing('favorites', ['user' => $user->id, 'movie' => $movie->id]);
        $this->getJson('/api/profile/favorites')->assertOk()->assertExactJson([]);
    }

    public function test_removing_an_absent_favorite_is_idempotent(): void
    {
        $movie = $this->createMovie();
        $this->withToken($this->login($this->createUser()));

        $this->deleteJson("/api/profile/favorites/{$movie->id}")->assertOk();
        $this->postJson("/api/profile/favorites/{$movie->id}")->assertCreated();
        $this->deleteJson("/api/profile/favorites/{$movie->id}")->assertOk();
        $this->deleteJson("/api/profile/favorites/{$movie->id}")
            ->assertOk()
            ->assertJsonPath('movie_id', $movie->id);

        $this->assertDatabaseCount('favorites', 0);
    }

    public function test_nonexistent_movie_returns_not_found(): void
    {
        $this->withToken($this->login($this->createUser()));

        $this->postJson('/api/profile/favorites/999999')
            ->assertNotFound()
            ->assertExactJson(['ziņa' => 'Filma netika atrasta.']);
        $this->deleteJson('/api/profile/favorites/999999')
            ->assertNotFound()
            ->assertExactJson(['ziņa' => 'Filma netika atrasta.']);

        $this->assertDatabaseCount('favorites', 0);
    }

    public function test_all_favorites_endpoints_require_a_valid_token(): void
    {
        $movie = $this->createMovie();

        foreach (['', 'invalid-token'] as $token) {
            if ($token !== '') {
                $this->withToken($token);
            }

            $this->getJson('/api/profile/favorites')->assertUnauthorized();
            $this->postJson("/api/profile/favorites/{$movie->id}")->assertUnauthorized();
            $this->deleteJson("/api/profile/favorites/{$movie->id}")->assertUnauthorized();
            $this->postJson('/api/profile/favorites/999999')->assertUnauthorized();
            $this->deleteJson('/api/profile/favorites/999999')->assertUnauthorized();
        }

        $this->assertDatabaseCount('favorites', 0);
    }

    public function test_favorites_are_isolated_between_users(): void
    {
        $firstUser = $this->createUser();
        $secondUser = $this->createUser();
        $sharedMovie = $this->createMovie();
        $privateMovie = $this->createMovie();
        $firstToken = $this->login($firstUser);
        $secondToken = $this->login($secondUser);

        $this->withToken($firstToken)
            ->postJson("/api/profile/favorites/{$sharedMovie->id}", ['user' => $secondUser->id])
            ->assertCreated();
        $this->postJson("/api/profile/favorites/{$privateMovie->id}")->assertCreated();

        $this->withToken($secondToken)
            ->getJson("/api/profile/favorites?user={$firstUser->id}")
            ->assertOk()
            ->assertExactJson([]);
        $this->postJson("/api/profile/favorites/{$sharedMovie->id}")->assertCreated();
        $this->getJson('/api/profile/favorites')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $sharedMovie->id);
        $this->deleteJson("/api/profile/favorites/{$privateMovie->id}", ['user' => $firstUser->id])
            ->assertOk();
        $this->deleteJson("/api/profile/favorites/{$sharedMovie->id}")->assertOk();

        $this->assertDatabaseCount('favorites', 2);
        $this->assertDatabaseHas('favorites', ['user' => $firstUser->id, 'movie' => $sharedMovie->id]);
        $this->assertDatabaseHas('favorites', ['user' => $firstUser->id, 'movie' => $privateMovie->id]);
        $this->getJson('/api/profile/favorites')->assertOk()->assertExactJson([]);
        $this->withToken($firstToken)->getJson('/api/profile/favorites')
            ->assertOk()
            ->assertJsonCount(2);
    }

    private function createUser(): User
    {
        $nickname = 'user-'.Str::random(12);

        return User::create([
            'nickname' => $nickname,
            'email' => "{$nickname}@example.com",
            'password' => Hash::make('test-password'),
            'role' => 'user',
        ]);
    }

    private function createMovie(string $name = 'Testa filma'): Movie
    {
        return Movie::create([
            'name' => $name,
            'length' => 100,
            'description' => 'Filmas apraksts',
            'director' => 'Režisors',
            'age_restriction' => 'U',
            'image' => 'https://example.com/poster.jpg',
        ]);
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertOk()->json('tokens.access_token');
    }
}
