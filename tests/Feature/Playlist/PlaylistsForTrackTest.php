<?php

namespace Tests\Feature\Playlist;

use App\Http\Middleware\JwtAuthMiddleware;
use App\Http\Resources\Playlists\PlaylistResource;
use App\Models\Playlist;
use App\Shared\Fields\Fields;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlaylistsForTrackTest extends TestCase
{
    private const TRACK_UUID = '00000000-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        Schema::create('playlist_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('playlists', function (Blueprint $table) {
            $table->id();
            $table->string('uuid');
            $table->string('name');
            $table->string('image')->nullable();
            $table->integer('type');
            $table->integer('user_id');
            $table->timestamps();
        });
        Schema::create('tracks', function (Blueprint $table) {
            $table->id();
            $table->string('uuid');
            $table->string('image')->nullable();
        });
        Schema::create('track_playlists', function (Blueprint $table) {
            $table->id();
            $table->integer('track_id');
            $table->integer('playlist_id');
            $table->integer('order');
        });
        DB::table('playlist_types')->insert([
            ['id' => 1, 'name' => 'public'],
            ['id' => 2, 'name' => 'favourite'],
        ]);
        DB::table('tracks')->insert(['id' => 1, 'uuid' => self::TRACK_UUID, 'image' => 'one.webp']);
        $this->addPlaylist(1);
        $this->addPlaylist(2);
        $this->addPlaylist(3, 99);
        $this->addPlaylist(4, 42, 2);
        foreach ([1, 3, 4] as $playlistId) {
            DB::table('track_playlists')->insert(['playlist_id' => $playlistId, 'track_id' => 1, 'order' => 1]);
        }

        // Keep the real route, controller and service; replace authentication only.
        $this->mock(JwtAuthMiddleware::class)->shouldReceive('handle')->andReturnUsing(function ($request, $next) {
            $request->attributes->set(Fields::USER_ID, 42);
            return $next($request);
        });
    }

    public function test_unknown_track_returns_not_found(): void
    {
        $this->getJson('/api/playlist/track/00000000-0000-4000-8000-000000000099')
            ->assertNotFound()
            ->assertJsonPath('data', 'Track not found');
    }

    public function test_malformed_uuid_is_rejected_without_querying_database(): void
    {
        DB::enableQueryLog();
        $this->getJson('/api/playlist/track/not-a-uuid')
            ->assertNotFound()
            ->assertJsonPath('data', 'Track not found');
        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_response_lists_owned_playlists_with_membership_and_preserves_covers(): void
    {
        DB::table('playlists')->where('id', 4)->update(['created_at' => '2026-10-01 00:00:00']);
        $response = $this->getJson('/api/playlist/track/'.self::TRACK_UUID)->assertOk();
        $response->assertJsonCount(3, 'data.items');
        $this->assertSame(['playlist-4', 'playlist-1', 'playlist-2'], array_column($response->json('data.items'), 'id'));
        $this->assertSame([true, true, false], array_column($response->json('data.items'), 'hasTrack'));
        $items = collect($response->json('data.items'))->keyBy('id');
        $this->assertSame([], $items['playlist-2']['image']);
        $this->assertSame(['/image/track/one.webp'], $items['playlist-1']['image']);
        $this->assertSame([], $items['playlist-4']['image']);
        $this->assertTrue($items['playlist-1']['isOwner']);
    }

    public function test_eager_loading_limits_covers_per_playlist_and_avoids_resource_queries(): void
    {
        foreach (range(2, 6) as $trackId) {
            DB::table('tracks')->insert(['id' => $trackId, 'uuid' => 'track-'.$trackId, 'image' => $trackId.'.webp']);
            foreach ([1, 2] as $playlistId) {
                DB::table('track_playlists')->insert(['playlist_id' => $playlistId, 'track_id' => $trackId, 'order' => 7 - $trackId]);
            }
        }
        foreach (range(5, 20) as $playlistId) {
            $this->addPlaylist($playlistId);
        }

        DB::enableQueryLog();
        $response = $this->getJson('/api/playlist/track/'.self::TRACK_UUID)->assertOk();
        // Track existence, playlists with membership, types and cover tracks.
        $this->assertCount(4, DB::getQueryLog());
        $items = collect($response->json('data.items'))->keyBy('id');
        $this->assertSame([
            '/image/track/6.webp', '/image/track/5.webp', '/image/track/4.webp', '/image/track/3.webp',
        ], $items['playlist-2']['image']);
        $this->assertCount(4, $items['playlist-1']['image']);
    }

    public function test_playlist_with_own_cover_keeps_it(): void
    {
        DB::table('playlists')->where('id', 1)->update(['image' => 'custom.webp']);
        $response = $this->getJson('/api/playlist/track/'.self::TRACK_UUID)->assertOk();
        $items = collect($response->json('data.items'))->keyBy('id');
        $this->assertSame(['/image/playlist/custom.webp'], $items['playlist-1']['image']);
    }

    public function test_resource_also_supports_playlists_without_eager_loading(): void
    {
        $request = \Illuminate\Http\Request::create('/');
        $request->attributes->set(Fields::USER_ID, 42);
        $playlist = Playlist::query()->findOrFail(1);
        $result = PlaylistResource::make($playlist)->resolve($request);
        $this->assertSame(['/image/track/one.webp'], $result['image']);
        $this->assertSame(['id' => 1, 'name' => 'public'], $result['type']);
        $this->assertArrayNotHasKey('hasTrack', $result);
    }

    private function addPlaylist(int $id, int $userId = 42, int $type = 1): void
    {
        DB::table('playlists')->insert([
            'id' => $id, 'uuid' => 'playlist-'.$id, 'name' => 'Playlist '.$id,
            'user_id' => $userId, 'type' => $type,
            'created_at' => sprintf('2026-11-%02d 00:00:00', $id),
        ]);
    }
}
