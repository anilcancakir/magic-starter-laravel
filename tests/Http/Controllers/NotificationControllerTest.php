<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Controllers\NotificationController;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

final class NotificationControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();

        \call_user_func('config', ['database.default' => 'testing']);
        \call_user_func('config', ['database.connections.testing' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);
        \call_user_func('config', [
            'magic-starter.models.user' => NotifControllerTestUser::class,
        ]);

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'users', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'notifications', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        $router = \call_user_func('app', 'router');
        $router->get('/notifications', [NotificationController::class, 'index']);
        $router->get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        $router->post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        $router->post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        $router->delete('/notifications/{id}', [NotificationController::class, 'destroy']);
    }

    public function test_index_returns_paginated_notifications(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        $this->insertNotification($user);
        $this->insertNotification($user);

        $this->actingAs($user)
            ->getJson('/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure([
                'data' => [
                    ['id', 'type', 'data', 'read_at', 'created_at'],
                ],
            ]);
    }

    public function test_index_bounds_the_page_size(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);
        $this->insertNotification($user);
        $this->insertNotification($user);
        $this->actingAs($user);

        foreach ([
            '' => 15,
            'per_page=20' => 20,
            'per_page=50' => 50,
            'per_page=51' => 50,
            'per_page=99999999999999999999999' => 50,
            'per_page=1' => 1,
            'per_page=0' => 1,
            'per_page=-1' => 1,
            'per_page=abc' => 15,
            'per_page=' => 15,
            'per_page[]=5' => 15,
        ] as $query => $expected) {
            $response = $this->getJson("/notifications?{$query}")->assertOk();

            $this->assertSame($expected, $response->json('meta.per_page'), $query);
            $this->assertCount(min($expected, 2), $response->json('data'), $query);
        }
    }

    public function test_index_past_the_last_page_is_empty_however_far(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);
        $this->insertNotification($user);
        $this->actingAs($user);

        foreach (['9223372036854775807', '99999999999999999999999'] as $page) {
            $this->getJson("/notifications?per_page=50&page={$page}")->assertOk()->assertJsonCount(0, 'data');
        }

        foreach (['0', '-1', 'abc', ''] as $page) {
            $this->getJson("/notifications?page={$page}")
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.current_page', 1);
        }

        $this->getJson('/notifications?page[]=2')->assertOk()->assertJsonPath('meta.current_page', 1);
    }

    public function test_unread_count_returns_correct_count(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        $this->insertNotification($user);
        $this->insertNotification($user);
        $this->insertNotification($user);

        $this->actingAs($user)
            ->getJson('/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 3);
    }

    /**
     * Every released magic_notifications reads the top-level key and takes a missing one for 0; other clients
     * of this package read `data.count`, so neither key may go.
     */
    public function test_unread_count_answers_the_top_level_key_beside_the_wrapped_one(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);
        $this->actingAs($user);

        $this->getJson('/notifications/unread-count')->assertOk()->assertExactJson([
            'count' => 0,
            'data' => ['count' => 0],
        ]);

        $this->insertNotification($user);
        $this->insertNotification($user);

        $this->getJson('/notifications/unread-count')->assertOk()->assertExactJson([
            'count' => 2,
            'data' => ['count' => 2],
        ]);
    }

    public function test_mark_as_read_updates_notification(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        $notificationId = $this->insertNotification($user);

        $this->actingAs($user)
            ->postJson("/notifications/{$notificationId}/read")
            ->assertOk()
            ->assertJsonPath('message', 'Notification marked as read.');

        $this->assertNotNull(
            \call_user_func('app', 'db')
                ->table('notifications')
                ->where('id', $notificationId)
                ->value('read_at'),
        );
    }

    public function test_mark_all_as_read_updates_all_notifications(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        $this->insertNotification($user);
        $this->insertNotification($user);
        $this->insertNotification($user);

        $this->actingAs($user)
            ->postJson('/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('message', 'All notifications marked as read.');

        $unreadCount = \call_user_func('app', 'db')
            ->table('notifications')
            ->where('notifiable_id', $user->getKey())
            ->whereNull('read_at')
            ->count();

        $this->assertSame(0, $unreadCount);
    }

    public function test_destroy_deletes_notification(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        $notificationId = $this->insertNotification($user);

        $this->actingAs($user)
            ->deleteJson("/notifications/{$notificationId}")
            ->assertOk()
            ->assertJsonPath('message', 'Notification deleted.');

        $this->assertNull(
            \call_user_func('app', 'db')
                ->table('notifications')
                ->where('id', $notificationId)
                ->first(),
        );
    }

    public function test_destroy_returns_404_for_nonexistent(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        $this->actingAs($user)
            ->deleteJson('/notifications/00000000-0000-0000-0000-000000000000')
            ->assertStatus(404);
    }

    public function test_a_malformed_id_is_not_found_without_a_query(): void
    {
        $user = NotifControllerTestUser::query()->create([
            'name' => 'Notif User',
            'email' => 'notif@example.test',
        ]);

        // PostgreSQL rejects a value that is not a uuid against the uuid column; SQLite does not, so the query log
        // is what shows the id never reached the database.
        \call_user_func('app', 'db')->enableQueryLog();

        $this->actingAs($user)->postJson('/notifications/not-a-uuid/read')->assertNotFound();
        $this->actingAs($user)->deleteJson('/notifications/not-a-uuid')->assertNotFound();

        foreach (\call_user_func('app', 'db')->getQueryLog() as $entry) {
            $this->assertNotContains('not-a-uuid', $entry['bindings'], 'The malformed id reached a query: ' . $entry['query']);
        }
    }

    /**
     * Insert a notification record and return its UUID.
     */
    private function insertNotification(NotifControllerTestUser $user): string
    {
        $id = (string) Str::uuid();

        \call_user_func('app', 'db')->table('notifications')->insert([
            'id' => $id,
            'type' => 'test_notification',
            'notifiable_type' => NotifControllerTestUser::class,
            'notifiable_id' => $user->getKey(),
            'data' => json_encode([
                'title' => 'Test',
                'body' => 'Test Body',
                'data' => ['type' => 'test'],
            ]),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}

/**
 * @internal Test stub only.
 */
final class NotifControllerTestUser extends Authenticatable
{
    use HasUuids;
    use Notifiable;

    protected $table = 'users';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
