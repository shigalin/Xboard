<?php

namespace Tests\Feature\Server;

use App\Jobs\TrafficFetchJob;
use App\Models\Server;
use App\Models\User;
use App\Services\DeviceBanService;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use App\Utils\Helper;
use App\WebSocket\NodeEventHandlers;
use App\WebSocket\NodeWorker;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Monolog\Handler\NullHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;

class DeviceBanTest extends TestCase
{
    use RefreshDatabase;

    private string $redisPrefix;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        config([
            'logging.default' => 'device-ban-test',
            'logging.channels.device-ban-test' => [
                'driver' => 'monolog',
                'handler' => NullHandler::class,
                'level' => 'debug',
            ],
        ]);
        admin_setting(['server_token' => 'test-node-token']);
        $this->redisPrefix = 'device_ban_test:' . bin2hex(random_bytes(8)) . ':';
        config(['database.redis.options.prefix' => $this->redisPrefix]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }

    protected function tearDown(): void
    {
        try {
            foreach (Redis::keys('*') as $key) {
                if (str_starts_with($key, $this->redisPrefix)) {
                    Redis::del(substr($key, strlen($this->redisPrefix)));
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_rejected_connection_starts_one_shared_ban_and_retry_does_not_extend_it(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $unrelated = $this->makeServer(2);
        foreach ([$a, $b, $unrelated] as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }
        $pushes = [];
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });
        $now = (int) floor(microtime(true) * 1000);
        $deadline = $now + 179000;

        $this->postJson('/api/v2/server/device-bans', $this->auth($unrelated) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath('device_bans', []);
        $this->postJson('/api/v2/server/device-bans', $this->auth($a) + [
            'device_bans' => [$user->id => $now - 1000],
        ])->assertOk()->assertJsonPath('device_bans', []);

        $this->postJson('/api/v2/server/device-bans', $this->auth($a) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $this->postJson('/api/v2/server/device-bans', $this->auth($b) + [
            'device_bans' => [$user->id => $deadline + 10000],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($b)))
            ->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $snapshot = app(DeviceBanService::class)->getDeviceSnapshot([$user->id]);
        $this->assertSame([], $snapshot['users']);
        $this->assertSame([$user->id => $deadline], (array) $snapshot['device_bans']);

        $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($unrelated)))
            ->assertOk()->assertJsonPath('device_bans', []);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($pushes, 'node_id'));
        foreach ($pushes as $push) {
            $this->assertSame('sync.devices', $push['event']);
            $this->assertSame([$user->id => $deadline], $push['data']['device_bans']);
        }
        $this->assertSame(0, (int) $user->fresh()->banned);

        // A delayed report generated during the expired window cannot restart it.
        Redis::zadd('device:bans', $now - 1000, $user->id);
        $this->postJson('/api/v2/server/device-bans', $this->auth($b) + [
            'device_bans' => [$user->id => $now + 178000],
        ])->assertOk()->assertJsonPath('device_bans', []);
    }

    public function test_unchanged_sequenced_and_legacy_reports_skip_extra_device_checks(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $key = "user_devices:{$user->id}";
        $ip = '192.0.2.1';
        $reads = 0;
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$reads): void {
            if (strtolower($command->command) === 'zrangebyscore' && str_ends_with($command->parameters[0], 'device:bans')) {
                ++$reads;
            }
        });
        $legacyQuery = http_build_query($this->auth($b) + ['node_type' => 'vmess']);
        $report = function (int $sequence) use ($a, $user, $ip): void {
            $this->postJson('/api/v2/server/report', $this->auth($a) + [
                'alive' => [$user->id => [$ip]],
                'device_sequence' => $sequence,
                'device_full_snapshot' => true,
            ])->assertOk();
        };
        $report(1);
        $this->postJson('/api/v1/server/UniProxy/alive?' . $legacyQuery, [
            $user->id => [$ip],
        ])->assertOk();
        $this->assertSame(2, $reads);

        $previous = time() - 60;
        Redis::hset($key, "{$a->id}:{$ip}", $previous);
        Redis::hset($key, "{$b->id}:{$ip}", $previous);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $report(2);
        $this->postJson('/api/v1/server/UniProxy/alive?' . $legacyQuery, [
            $user->id => ["{$ip}:443", $ip],
        ])->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame(2, $reads);
        $this->assertSame([], array_values(array_filter($queries, static fn ($sql) => str_contains($sql, 'v2_user'))));
        $this->assertGreaterThan($previous, (int) Redis::hget($key, "{$a->id}:{$ip}"));
        $this->assertGreaterThan($previous, (int) Redis::hget($key, "{$b->id}:{$ip}"));

        Redis::del("device:online_touch_due:{$user->id}");
        $report(3);
        $this->assertSame(3, $reads);
        $this->postJson('/api/v1/server/UniProxy/alive?' . $legacyQuery, [
            $user->id => ['198.51.100.2'],
        ])->assertOk();
        $this->assertSame(4, $reads);
        $this->getJson('/api/v1/server/UniProxy/user?' . $legacyQuery)
            ->assertOk()->assertJsonPath('users.0.id', $user->id);
        $this->assertIsInt($this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($a)))
            ->assertOk()->json("device_bans.{$user->id}"));
    }

    public function test_combined_reports_trigger_ban_for_connections_already_on_two_nodes(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $report = function (Server $node, array $ips, int $sequence) use ($user): void {
            $this->postJson('/api/v2/server/report', $this->auth($node) + [
                'alive' => [$user->id => $ips],
                'device_sequence' => $sequence,
                'device_full_snapshot' => true,
            ])->assertOk();
        };
        $report($a, ['192.0.2.1'], 2);
        $report($b, ['192.0.2.1'], 2);
        $report($b, ['198.51.100.2'], 1);
        $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($a)))
            ->assertOk()->assertJsonPath('device_bans', []);

        $before = (int) floor(microtime(true) * 1000);
        $report($b, ['198.51.100.2'], 3);
        $after = (int) floor(microtime(true) * 1000);
        $deadline = $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($a)))
            ->assertOk()->json("device_bans.{$user->id}");
        $this->assertIsInt($deadline);
        $this->assertGreaterThanOrEqual($before + 300000, $deadline);
        $this->assertLessThanOrEqual($after + 300000, $deadline);
        $snapshot = app(DeviceBanService::class)->getDeviceSnapshot([$user->id]);
        $this->assertEqualsCanonicalizing(['192.0.2.1', '198.51.100.2'], $snapshot['users'][$user->id]);
        $this->assertSame([$user->id => $deadline], (array) $snapshot['device_bans']);
        $legacyIps = $this->getJson('/api/v2/server/devices?' . http_build_query($this->auth($b)))
            ->assertOk()->json("users.{$user->id}");
        $this->assertEqualsCanonicalizing(['192.0.2.1', '198.51.100.2'], $legacyIps);
        $report($a, [], 3);
        $report($b, [], 4);
        $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($b)))
            ->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);

        // An IP observation before a previous ban ended must not trigger another ban.
        Redis::zadd('device:bans', $before - 1000, $user->id);
        Redis::hset("user_devices:{$user->id}", "{$a->id}:192.0.2.1", time() - 120);
        $report($b, ['198.51.100.2'], 5);
        $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($b)))
            ->assertOk()->assertJsonPath('device_bans', []);
        $this->getJson('/api/v2/server/devices?' . http_build_query($this->auth($b)))
            ->assertOk()->assertJsonPath("users.{$user->id}", ['198.51.100.2']);
    }

    public function test_device_snapshot_distinguishes_ips_reported_only_by_the_receiver(): void
    {
        $user = $this->makeUser();
        $node = $this->makeServer(1);
        $other = $this->makeServer(1);
        $key = "user_devices:{$user->id}";
        $now = time();
        Redis::hmset($key, [
            "{$node->id}:192.0.2.1" => $now,
            "{$other->id}:192.0.2.1" => $now,
            "{$node->id}:2001:db8::1" => $now,
            "{$other->id}:2001:db8::1" => $now - 310,
            "{$other->id}:198.51.100.2" => $now,
            "{$node->id}:198.51.100.3" => $now,
            "{$other->id}:::ffff:198.51.100.3" => $now,
            "{$node->id}:2001:db8::2" => $now,
            "{$other->id}:2001:0db8:0:0:0:0:0:2" => $now,
        ]);

        $check = function (array $data) use ($user): void {
            $this->assertEqualsCanonicalizing([
                '192.0.2.1', '2001:db8::1', '198.51.100.2',
                '198.51.100.3', '::ffff:198.51.100.3', '2001:db8::2', '2001:0db8:0:0:0:0:0:2',
            ], $data['users'][$user->id]);
            $this->assertSame([$user->id => ['2001:db8::1']], $data['local_only'] ?? null);
        };
        $endpoint = '/api/v2/server/devices?' . http_build_query($this->auth($node));
        $response = $this->getJson($endpoint . '&device_sources_v1=1')->assertOk();
        $check($response->json());
        $legacy = $this->getJson($endpoint)->assertOk()->json();
        $this->assertSame(['users' => $response->json('users')], $legacy);

        [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($peer, false);
        $connection = new TcpConnection(new Select(), $socket);
        NodeRegistry::add($node->id, $connection);
        try {
            NodeEventHandlers::handleDeviceRequest($connection, $node->id);
            $legacy = json_decode(stream_get_contents($peer), true, flags: JSON_THROW_ON_ERROR)['data'];
            $this->assertSame(['users' => $response->json('users')], $legacy);
            $connection->deviceSourcesV1 = true;
            NodeEventHandlers::handleDeviceRequest($connection, $node->id);
            $check(json_decode(stream_get_contents($peer), true, flags: JSON_THROW_ON_ERROR)['data']);
            NodeEventHandlers::pushDeviceStateToNode($node->id);
            $check(json_decode(stream_get_contents($peer), true, flags: JSON_THROW_ON_ERROR)['data']);
        } finally {
            NodeRegistry::remove($node->id, $connection);
            $connection->destroy();
            fclose($peer);
        }
    }

    public function test_device_snapshot_falls_back_to_rest_at_the_websocket_buffer_limit(): void
    {
        $node = $this->makeServer(1);
        $connection = \Mockery::mock(TcpConnection::class);
        $devices = [
            'users' => (object) [1 => ['192.0.2.1', '198.51.100.2']],
            'local_only' => (object) [1 => ['192.0.2.1']],
            'device_bans' => (object) [2 => 1800000000000],
            'node_id' => $node->id,
        ];
        // Workerman's send buffer counts frame bytes as well as the JSON.
        $json = json_encode(['event' => 'sync.devices', 'data' => $devices, 'timestamp' => time()], JSON_THROW_ON_ERROR);
        $connection->maxSendBufferSize = strlen($json) + 10;
        $connection->deviceSourcesV1 = true;
        $connection->shouldReceive('getSendBufferQueueSize')->times(3)->andReturn(0, 1, 0);
        $sent = [];
        $connection->shouldReceive('send')->times(4)->andReturnUsing(function (string $wire) use (&$sent): bool {
            $sent[] = json_decode($wire, true, flags: JSON_THROW_ON_ERROR)['data'];
            return count($sent) < 4;
        });
        NodeRegistry::add($node->id, $connection);
        try {
            NodeRegistry::send($node->id, 'sync.devices', $devices);
            NodeRegistry::send($node->id, 'sync.devices', $devices);
            unset($devices['local_only']);
            $connection->maxSendBufferSize = 1;
            NodeRegistry::send($node->id, 'sync.devices', $devices);
            NodeEventHandlers::pushDeviceStateToNode($node->id);
        } finally {
            NodeRegistry::remove($node->id, $connection);
        }
        $this->assertSame([1 => ['192.0.2.1']], $sent[0]['local_only']);
        $this->assertSame(['device_bans' => [2 => 1800000000000], 'node_id' => $node->id, 'fetch_devices' => true], $sent[1]);
        $this->assertSame(json_decode(json_encode($devices), true), $sent[2]);
        $this->assertSame(['fetch_devices' => true], $sent[3]);
        $this->assertTrue(Redis::sismember('device:push_pending_nodes', $node->id));
    }

    public function test_ban_duration_setting_falls_back_to_five_minutes_when_invalid(): void
    {
        $node = $this->makeServer(1);
        $delivered = function (string $method) use ($node): int {
            $response = $method === 'GET'
                ? $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($node)))
                : $this->postJson('/api/v2/server/device-bans', $this->auth($node) + ['device_bans' => [999 => now()->getTimestampMs()]]);
            return $response->assertOk()->json('device_ban_duration_ms');
        };
        $this->assertSame([300000, 300000], [$delivered('GET'), $delivered('POST')]);
        foreach ([
            [1, 1], ['10', 10], [1440, 1440], [0, 5], [1441, 5], [-1, 5], ['', 5], [null, 5], ['x', 5], ['5.5', 5], [[], 5], [['10'], 5], [['a' => 10], 5], ['true', 5], ['false', 5], ['null', 5], ['10.0', 5],
        ] as [$stored, $minutes]) {
            admin_setting(['device_ban_minutes' => $stored]);
            $this->assertSame([$minutes * 60000, $minutes * 60000], [$delivered('GET'), $delivered('POST')], json_encode($stored));
        }
    }

    public function test_ban_duration_setting_applies_to_bans_from_the_panel_and_from_nodes(): void
    {
        $now = fn () => (int) floor(microtime(true) * 1000);
        foreach ([1, 30] as $minutes) {
            admin_setting(['device_ban_minutes' => $minutes]);
            $duration = $minutes * 60000;
            // The setting in force when the node banned can be older than the panel's.
            foreach ([
                'panel' => [null, null, $duration], 'same' => [$duration, 0, $duration], 'node was shorter' => [20000, 0, $duration],
                'node was longer' => [7200000, 0, $duration], 'reported late' => [300000, 10000, $duration - 10000],
                'clock ahead' => [300000, -90000, $duration],
                'legacy' => [null, 0, min($duration, 180000)], 'legacy, reported late' => [null, 10000, min($duration, 170000)],
            ] as $case => [$reported, $age, $expected]) {
                $user = $this->makeUser("duration-{$minutes}-" . crc32($case) . '@example.com');
                $node = $this->makeServer(1);
                $before = $now();
                if ($case === 'panel') {
                    app(DeviceBanService::class)->banConfirmedDevices($user->id, $node->id, 1, ['192.0.2.1', '192.0.2.2']);
                } else {
                    $this->postJson('/api/v2/server/device-bans', $this->auth($node) + [
                        'device_bans' => [$user->id => $before - $age + ($reported ?? 180000)],
                    ] + ($reported === null ? [] : ['device_ban_duration_ms' => $reported]))->assertOk();
                }
                $until = (int) app(DeviceBanService::class)->activeDeadline($user->id);
                $this->assertEqualsWithDelta($before + $expected, $until, $now() - $before + 1, "{$minutes} minutes, {$case}");
            }
        }
    }

    public function test_ban_report_older_than_the_last_ban_is_not_a_new_violation(): void
    {
        admin_setting(['device_ban_minutes' => 1]);
        $node = $this->makeServer(1);
        $now = (int) floor(microtime(true) * 1000);
        foreach ([['before', 1001, false], ['after', 999, true]] as [$case, $age, $banned]) {
            foreach ([300000, null] as $duration) {
                $user = $this->makeUser("{$case}-" . (int) $duration . '@example.com');
                Redis::zadd('device:bans', $now - 1000, $user->id);
                $this->postJson('/api/v2/server/device-bans', $this->auth($node) + [
                    'device_bans' => [$user->id => $now - $age + ($duration ?? 180000)],
                ] + ($duration ? ['device_ban_duration_ms' => $duration] : []))->assertOk();
                $this->assertSame($banned, app(DeviceBanService::class)->activeDeadline($user->id) !== null, "{$case} {$duration}");
            }
        }
        // A violation that the panel sees itself is always a new one.
        $user = $this->makeUser('panel-again@example.com');
        Redis::zadd('device:bans', $now - 1000, $user->id);
        app(DeviceBanService::class)->banConfirmedDevices($user->id, $node->id, 1, ['192.0.2.1', '192.0.2.2']);
        $this->assertNotNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_shorter_ban_setting_keeps_longer_bans_stored(): void
    {
        [$long, $short] = [$this->makeUser('long@example.com'), $this->makeUser('short@example.com')];
        $node = $this->makeServer(1);
        $bans = app(DeviceBanService::class);
        admin_setting(['device_ban_minutes' => 1440]);
        $bans->banConfirmedDevices($long->id, $node->id, 1, ['192.0.2.1', '192.0.2.2']);
        admin_setting(['device_ban_minutes' => 1]);
        $bans->banConfirmedDevices($short->id, $node->id, 1, ['192.0.2.1', '192.0.2.2']);
        // Ended bans are kept a day longer than the last one.
        $this->assertEqualsWithDelta(86400000 + 86400000, Redis::pttl('device:bans'), 5000);
        $this->assertGreaterThan(80000000, $bans->activeDeadline($long->id) - (int) floor(microtime(true) * 1000));
    }

    public function test_late_report_of_a_punished_violation_does_not_start_another_ban(): void
    {
        admin_setting(['device_ban_minutes' => 1440]);
        $node = $this->makeServer(1);
        $bans = app(DeviceBanService::class);
        // A node keeps a report that could not be delivered for a day.
        foreach ([6, 60, 23 * 60] as $minutes) {
            $user = $this->makeUser("late-{$minutes}@example.com");
            $ended = (int) floor(microtime(true) * 1000) - $minutes * 60000;
            Redis::zadd('device:bans', $ended, $user->id);
            // Other bans start meanwhile.
            $bans->banConfirmedDevices($this->makeUser("other-{$minutes}@example.com")->id, $node->id, 1, ['192.0.2.1', '192.0.2.2']);
            $this->postJson('/api/v2/server/device-bans', $this->auth($node) + [
                'device_bans' => [$user->id => $ended - 1 + 86400000], 'device_ban_duration_ms' => 86400000,
            ])->assertOk();
            $this->assertNull($bans->activeDeadline($user->id), "{$minutes} minutes");
            // An ended ban has no other effect.
            $this->assertArrayNotHasKey($user->id, $this->handoffBans($node));
            $this->assertArrayNotHasKey($user->id, (array) ($bans->getDeviceSnapshot([$user->id])['device_bans'] ?? []));
        }
        // Nothing reports a violation from longer ago.
        $user = $this->makeUser('ancient@example.com');
        Redis::zadd('device:bans', (int) floor(microtime(true) * 1000) - 86400001, $user->id);
        $bans->banConfirmedDevices($this->makeUser('last@example.com')->id, $node->id, 1, ['192.0.2.1', '192.0.2.2']);
        $this->assertFalse(is_numeric(Redis::zscore('device:bans', $user->id)));
    }

    public function test_websocket_process_uses_settings_changed_after_it_started(): void
    {
        $reflection = new \ReflectionClass(NodeWorker::class);
        $worker = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('handlers')->setValue($worker, ['report.devices' => [NodeEventHandlers::class, 'handleDeviceReport']]);
        [$user, $a, $b] = [$this->makeUser(), $this->makeServer(1), $this->makeServer(1)];
        $open = function (Server $node): array {
            [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($peer, false);
            $connection = new TcpConnection(new Select(), $socket);
            $connection->nodeId = $node->id;
            return [$connection, $peer];
        };
        // The admin's request runs in another process.
        $change = fn (array $settings) => (new \App\Support\Setting())->save($settings);

        admin_setting(['device_ban_minutes' => 1440]);
        $this->assertSame(1440, (int) admin_setting('device_ban_minutes'));
        $change(['device_ban_minutes' => 1]);
        [[$connA], [$connB]] = [$open($a), $open($b)];
        foreach ([[$connA, '192.0.2.1'], [$connB, '198.51.100.2']] as [$connection, $ip]) {
            $worker->onMessage($connection, json_encode(['event' => 'report.devices', 'data' => ['device_sequence' => 1, 'devices' => [$user->id => [$ip]]]]));
        }
        $this->assertEqualsWithDelta(60000, app(DeviceBanService::class)->activeDeadline($user->id) - microtime(true) * 1000, 5000);

        foreach (['test-node-token' => false, 'changed-node-token' => true] as $token => $accepted) {
            admin_setting('server_token');
            $change(['server_token' => 'changed-node-token']);
            [$connection, $peer] = $open($a);
            unset($connection->nodeId);
            $worker->onWebSocketConnect($connection, '/?' . http_build_query(['token' => $token, 'node_id' => $a->id]));
            $this->assertSame($accepted, str_contains((string) stream_get_contents($peer), 'auth.success'), $token);
            NodeRegistry::remove($a->id, $connection);
            admin_setting(['server_token' => 'test-node-token']);
        }
    }

    public function test_ban_report_duration_must_be_plausible(): void
    {
        $node = $this->makeServer(1);
        foreach ([[999, 422], [1000, 200], [86400000, 200], [86400001, 422], ['x', 422], [-1, 422], [null, 422]] as [$duration, $status]) {
            $this->postJson('/api/v2/server/device-bans', $this->auth($node) + [
                'device_bans' => [1 => now()->getTimestampMs()], 'device_ban_duration_ms' => $duration,
            ])->assertStatus($status);
        }
    }

    public function test_handoff_waits_two_seconds_then_grants_only_one_extra_ip(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $c = $this->makeServer(1);
        $this->enableHandoff($a, $b, $c);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->freezeTime();
        $admit = fn (Server $node, string $ip) => $this->postJson('/api/v2/server/device-handoff', $this->auth($node) + [
            'user_id' => $user->id, 'ip' => $ip, 'local_ips' => [],
        ])->assertOk();

        $admit($b, '198.51.100.2')->assertJsonPath('decision', 'wait')->assertJsonPath('remaining_ms', 2000);
        $this->travel(1999)->milliseconds();
        $admit($b, '198.51.100.2')->assertJsonPath('decision', 'wait')->assertJsonPath('remaining_ms', 1);
        $this->travel(1)->milliseconds();
        $admit($b, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $admit($c, '203.0.113.3')->assertJsonPath('decision', 'deny');
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);

        $this->travel(30)->seconds();
        $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($a)))
            ->assertOk()->assertJsonPath('checks.0.next_ms', 33000);
        $admit($b, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $admit($c, '203.0.113.3')->assertJsonPath('decision', 'deny');
        $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($b)))
            ->assertOk()->assertJsonPath('device_bans', []);

        Redis::hset("user_devices:{$user->id}", "{$a->id}:192.0.2.1", time() - 301);
        $check = $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($b)))
            ->assertOk()->json('checks.0.id');
        $this->answerHandoff($b, $user, $check, 2, ['198.51.100.2'], []);
        $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($b)))
            ->assertOk()->assertJsonPath('checks', []);
    }

    public function test_handoff_orders_only_admissions_that_it_checked(): void
    {
        $user = $this->makeUser();
        [$earlier, $incoming] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($earlier, $incoming);
        $this->reportHandoffIPs($earlier, $user, ['192.0.2.1'], 1);
        $this->freezeTime();
        $ask = fn (bool $ordered) => $this->postJson('/api/v2/server/device-handoff', $this->auth($incoming) + [
            'user_id' => $user->id, 'ip' => '198.51.100.2', 'local_ips' => [], 'ordered' => $ordered,
        ])->assertOk();
        $ask(false)->assertJsonMissingPath('order');
        $first = $ask(true)->assertJsonPath('decision', 'wait')->json('order');
        $this->assertIsInt($first);

        $lock = Cache::store('redis')->lock("device:handoff:lock:{$user->id}", 10);
        $this->assertTrue($lock->get());
        try {
            $ask(true)->assertJsonPath('decision', 'wait')->assertJsonPath('busy', true)->assertJsonMissingPath('order');
        } finally {
            $lock->release();
        }

        $this->travel(2)->seconds();
        $second = $ask(true)->assertJsonPath('decision', 'allow')->json('order');
        $this->assertGreaterThan($first, $second);
    }

    public function test_handoff_clears_old_ip_without_accepting_a_late_report(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->freezeTime();
        $payload = $this->auth($b) + ['user_id' => $user->id, 'ip' => '198.51.100.2', 'local_ips' => []];
        $this->postJson('/api/v2/server/device-handoff', $payload)->assertOk()->assertJsonPath('decision', 'wait');
        $check = $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($a)))
            ->assertOk()->json('checks.0.id');
        $this->answerHandoff($a, $user, $check, 3, [], []);
        $other = $this->makeUser('another-handoff-user@example.com');
        $this->postJson('/api/v2/server/report', $this->auth($a) + [
            'alive' => [$user->id => ['192.0.2.1'], $other->id => ['203.0.113.3']],
            'device_sequence' => 2, 'device_full_snapshot' => true,
        ])->assertOk();
        $this->postJson('/api/v2/server/device-handoff', $payload)->assertOk()->assertJsonPath('decision', 'allow');
        $this->assertFalse(Redis::hexists("user_devices:{$user->id}", "{$a->id}:192.0.2.1"));
        $this->assertTrue(Redis::hexists("user_devices:{$other->id}", "{$a->id}:203.0.113.3"));
    }

    public function test_handoff_bans_only_after_fresh_activity_from_both_nodes(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $this->enableHandoff($a, $b);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        // Also exercise the path where B admits before seeing A's cached IP.
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $both = [[$a, ['192.0.2.1'], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2']]];
        $this->checkHandoff($user, 65, [[$a, ['192.0.2.1'], []], $both[1]]);
        $this->checkHandoff($user, 95, [[$a, ['192.0.2.1'], []], $both[1]]);
        // One check with both in use is not enough.
        $this->checkHandoff($user, 125, $both);
        $this->assertSame([], $this->handoffBans($b));
        $before = (int) floor(microtime(true) * 1000);
        $this->checkHandoff($user, 155, $both);
        $this->assertGreaterThanOrEqual($before + 300000, $this->handoffBans($b)[$user->id]);
    }

    public function test_handoff_extra_slot_does_not_stack_on_an_unresolved_conflict(): void
    {
        $pushes = $this->capturePushes();
        $user = $this->makeUser();
        [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b, $c);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        foreach ([$a, $b, $c] as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }
        $woken = fn () => array_column(array_filter($pushes->getArrayCopy(), fn ($push) => isset($push['data']['device_review'])), 'node_id');

        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'deny');
        $this->travel(2)->seconds();
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'deny');
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'deny');
        // Retries within two seconds share one wake-up of the reporting nodes.
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $woken());
        $this->assertSame([], $this->handoffBans($c));

        // The refused IP reserved nothing, so a device already online can reconnect.
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'wait');
        $this->travel(2)->seconds();
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'allow');
    }

    public function test_handoff_slot_opens_after_the_conflicting_ips_are_cleared(): void
    {
        $user = $this->makeUser();
        [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b, $c);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'deny');
        $this->answerHandoff($a, $user, $this->handoffCheck($a)['id'], 2, [], []);
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'wait');
        $this->travel(2)->seconds();
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'allow');
    }

    public function test_handoff_answer_waits_for_a_held_lock_or_fails_visibly(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'wait');
        $check = $this->handoffCheck($a)['id'];
        $answer = fn () => $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => [[
            'id' => $check, 'user_id' => $user->id, 'sequence' => 2, 'ips' => [], 'active' => [], 'live' => [],
        ]]]);
        $lock = Cache::store('redis')->lock("device:handoff:lock:{$user->id}", 10);

        $this->assertTrue($lock->acquire());
        $this->beforeApplicationDestroyed(fn () => $lock->forceRelease());
        $answer()->assertStatus(503);
        $this->assertTrue((bool) Redis::hexists("user_devices:{$user->id}", "{$a->id}:192.0.2.1"));

        // The holder finishes while the answer is waiting.
        $store = Cache::store('redis')->getStore();
        $this->assertTrue((bool) $store->lockConnection()->pexpire($store->getPrefix() . "device:handoff:lock:{$user->id}", 200));
        $answer()->assertOk();
        $this->assertFalse((bool) Redis::hexists("user_devices:{$user->id}", "{$a->id}:192.0.2.1"));
    }

    public function test_handoff_review_skipped_by_a_held_lock_starts_on_the_next_unchanged_report(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $lock = Cache::store('redis')->lock("device:handoff:lock:{$user->id}", 10);
        $this->assertTrue($lock->acquire());
        $this->beforeApplicationDestroyed(fn () => $lock->forceRelease());
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $lock->release();
        $this->assertNull($this->handoffCheck($a));
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 2);
        $this->assertNotNull($this->handoffCheck($a));
        $this->assertSame([], $this->handoffBans($a));
    }

    public function test_handoff_moves_from_a_legacy_node_like_from_any_other(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($new);
        $this->freezeTime();
        $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
        $this->admitHandoff($new, $user, '198.51.100.2')->assertJsonPath('decision', 'wait');
        $this->travel(2)->seconds();
        $this->admitHandoff($new, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($new, $user, ['198.51.100.2'], 1);
        $this->reportHandoffIPs($legacy, $user, [], 2);
        $this->answerHandoff($new, $user, $this->handoffCheck($new)['id'], 2, ['198.51.100.2'], ['198.51.100.2']);
        $this->assertNull($this->handoffCheck($new));
        $this->assertSame([], $this->handoffBans($new));
    }

    public function test_handoff_legacy_node_reporting_a_new_conflicting_ip_is_banned_as_before(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($new);
        // A move to the legacy node has no handoff.
        $this->reportHandoffIPs($new, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($legacy, $user, ['198.51.100.2'], 1);
        $this->assertArrayHasKey($user->id, $this->handoffBans($new));

        // Nor does one that begins while an earlier move is under review.
        $other = $this->makeUser('second-handoff-user@example.com');
        $this->reportHandoffIPs($legacy, $other, ['192.0.2.1'], 2);
        $this->reportHandoffIPs($new, $other, ['198.51.100.2'], 2);
        $this->assertArrayNotHasKey($other->id, $this->handoffBans($new));
        $this->reportHandoffIPs($legacy, $other, ['203.0.113.3'], 3);
        $this->assertArrayHasKey($other->id, $this->handoffBans($new));
    }

    public function test_handoff_connection_left_on_a_legacy_node_is_not_banned_by_any_recheck(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $sequence = 3;
        foreach ([$legacy, $new, $legacy, $new] as $first) {
            // The recheck runs once the 300-second touch key expires.
            Redis::del("device:online_touch_due:{$user->id}");
            foreach ([$first, $first === $new ? $legacy : $new] as $node) {
                $this->reportHandoffIPs($node, $user, [$node === $new ? '198.51.100.2' : '192.0.2.1'], ++$sequence);
            }
            $this->assertSame([], $this->handoffBans($new));
        }
        // Downlink still being sent to the dead connection proves nothing.
        foreach ([20, 60, 60] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->confirmHandoffActivity($new, $user, ++$sequence);
            $this->reportHandoffTraffic($legacy, $user, 0, 100);
        }
        $this->assertSame([], $this->handoffBans($new));
    }

    public function test_handoff_disconnects_the_user_only_on_the_legacy_node(): void
    {
        $pushes = $this->capturePushes();
        foreach ([[true, 60000], [false, 120000]] as $index => [$online, $duration]) {
            $user = $this->makeUser("disconnect-{$index}@example.com");
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->startLegacyConflict($legacy, $new, $user);
            Cache::put("node_ws_alive:{$legacy->id}", $online);
            Cache::put("node_ws_alive:{$new->id}", $online);
            $pushes->exchangeArray([]);
            $this->confirmHandoffActivity($new, $user, 2);

            $until = now()->getTimestampMs() + $duration;
            $this->assertSame([$user->id => $until], $this->handoffBans($legacy));
            $this->assertSame([], $this->handoffBans($new));
            $sent = array_values(array_filter($pushes->getArrayCopy(), fn ($push) => isset($push['data']['device_bans'])));
            $this->assertSame($online ? [[$legacy->id, [$user->id => $until]]] : [],
                array_map(fn ($push) => [$push['node_id'], $push['data']['device_bans']], $sent));
            // It is not an account ban: the newcomer stays admitted.
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            $this->admitHandoff($new, $user, '198.51.100.2', ['198.51.100.2'])->assertJsonMissingPath('ban_until');
            $this->travel($duration)->milliseconds();
            $this->assertSame([], $this->handoffBans($legacy));
        }
    }

    public function test_handoff_disconnect_clears_a_leftover_connection_without_a_ban(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->confirmHandoffActivity($new, $user, 2);
        $this->reportHandoffIPs($legacy, $user, [], 2);
        $this->confirmHandoffActivity($new, $user, 3);
        $this->assertNull($this->handoffCheck($new));
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_bans_a_device_that_returns_after_the_disconnect(): void
    {
        // The IP disappears in a REST tombstone or by omission from a full
        // snapshot, with or without an answer before it returns.
        foreach ([[[], true], [null, true], [[], false], [null, false]] as $index => [$gone, $answered]) {
            $user = $this->makeUser("returns-{$index}@example.com");
            $bystander = $this->makeUser("bystander-{$index}@example.com");
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->startLegacyConflict($legacy, $new, $user);
            $this->confirmHandoffActivity($new, $user, 2);
            $this->postJson('/api/v2/server/report', $this->auth($legacy) + [
                'alive' => ($gone === null ? [] : [$user->id => $gone]) + [$bystander->id => ['203.0.113.7']],
                'device_sequence' => 2, 'device_full_snapshot' => $gone === null,
            ])->assertOk();
            if ($answered) {
                $this->confirmHandoffActivity($new, $user, 3);
            }
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 3);
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), "case {$index}");
        }
    }

    public function test_handoff_disconnect_that_had_no_effect_is_retried_but_never_bans(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->startLegacyConflict($legacy, $new, $user);
        $sent = [];
        for ($sequence = 2; $sequence < 42; $sequence++) {
            $this->confirmHandoffActivity($new, $user, $sequence);
            $sent[] = $this->handoffState($user)['disconnects'][$legacy->id]['until'];
            // The node keeps reporting the IP, for example because its clock is ahead.
            Redis::del("device:online_touch_due:{$user->id}");
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], $sequence);
            $this->travel(20)->seconds();
        }
        $sent = array_values(array_unique($sent));
        $this->assertCount(3, $sent);
        $this->assertGreaterThanOrEqual(60000 + 120000, $sent[1] - $sent[0]);
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_disconnects_every_legacy_node_the_earlier_device_uses(): void
    {
        $user = $this->makeUser();
        [$first, $second, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->reportHandoffIPs($first, $user, ['192.0.2.1'], 1);
        $this->startLegacyConflict($second, $new, $user);
        $this->confirmHandoffActivity($new, $user, 2);
        $this->assertArrayHasKey($user->id, $this->handoffBans($first));
        $this->assertArrayHasKey($user->id, $this->handoffBans($second));
    }

    public function test_handoff_disconnect_spares_users_it_cannot_judge(): void
    {
        $spared = function (User $user, Server $legacy, string $case): void {
            $this->assertSame([], array_intersect_key($this->handoffBans($legacy), [$user->id => true]), $case);
        };

        // The newcomer is connected but has sent nothing.
        $user = $this->makeUser('idle@example.com');
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->answerHandoff($new, $user, $this->handoffState($user)['id'], 2, ['198.51.100.2'], []);
        $spared($user, $legacy, 'idle newcomer');

        // It has not sent anything for two minutes.
        $user = $this->makeUser('stale@example.com');
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->answerHandoff($new, $user, $this->handoffState($user)['id'], 2, ['198.51.100.2'], ['198.51.100.2' => 120001]);
        $spared($user, $legacy, 'stale newcomer');

        // Another device of the account is on the legacy node.
        $user = $this->makeUser('two@example.com');
        $user->update(['device_limit' => 2]);
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user, ['192.0.2.1', '192.0.2.9']);
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'two devices');

        // So it is if the other device is on another legacy node.
        $user = $this->makeUser('apart@example.com');
        $user->update(['device_limit' => 2]);
        [$legacy, $second, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->reportHandoffIPs($second, $user, ['192.0.2.9'], 1);
        $this->startLegacyConflict($legacy, $new, $user);
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'devices apart');
        $spared($user, $second, 'devices apart');

        // Or if one of two nodes with the same device also has the other one.
        $user = $this->makeUser('partly@example.com');
        $user->update(['device_limit' => 2]);
        [$legacy, $second, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->reportHandoffIPs($second, $user, ['192.0.2.1', '192.0.2.9'], 1);
        $this->startLegacyConflict($legacy, $new, $user);
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'devices partly apart');
        $spared($user, $second, 'devices partly apart');

        // The conflict would remain without the legacy node.
        $user = $this->makeUser('remains@example.com');
        [$legacy, $other, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($other);
        $this->reportHandoffIPs($other, $user, ['192.0.2.1'], 1);
        $this->startLegacyConflict($legacy, $new, $user);
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'conflict remains');

        // No conflict is left.
        $user = $this->makeUser('within@example.com');
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $user->update(['device_limit' => 2]);
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'within limit');

        // Within the limit while a third device waits for its connection.
        $user = $this->makeUser('waiting@example.com');
        [$legacy, $new, $next] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->enableHandoff($next);
        $user->update(['device_limit' => 2]);
        $this->admitHandoff($next, $user, '203.0.113.3')->assertJsonPath('decision', 'wait');
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'waiting candidate');

        // The active IP is the earlier device itself, using both kinds of node.
        $user = $this->makeUser('same@example.com');
        $user->update(['device_limit' => 2]);
        [$legacy, $second, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($new);
        $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($second, $user, ['192.0.2.9'], 1);
        $this->reportHandoffIPs($new, $user, ['192.0.2.1', '198.51.100.2'], 1);
        $this->answerHandoff($new, $user, $this->handoffState($user)['id'], 2, ['192.0.2.1', '198.51.100.2'], ['192.0.2.1']);
        $spared($user, $legacy, 'same device');

        // The legacy node's IP arrived after the conflict began.
        $user = $this->makeUser('later@example.com');
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $state = $this->handoffState($user);
        $state['origin'][$legacy->id] = [];
        Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'later IP');

        // Handoff nodes are never asked.
        $user = $this->makeUser('capable@example.com');
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a);
        $this->startLegacyConflict($a, $b, $user);
        $this->confirmHandoffActivity($b, $user, 2);
        $spared($user, $a, 'handoff node');
    }

    public function test_handoff_held_lock_while_an_ip_disappears_does_not_cause_a_ban(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $lock = Cache::store('redis')->lock("device:handoff:lock:{$user->id}", 10);
        $this->assertTrue($lock->acquire());
        $this->beforeApplicationDestroyed(fn () => $lock->forceRelease());
        $this->reportHandoffIPs($legacy, $user, [], 2);
        $lock->release();
        $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 3);
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_panel_losing_a_legacy_nodes_records_is_not_a_disappearance(): void
    {
        // A WebSocket reconnect clears the node's records; a missed report lets them expire.
        foreach (['reconnect', 'expire'] as $cause) {
            $user = $this->makeUser("{$cause}@example.com");
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->startLegacyConflict($legacy, $new, $user);
            if ($cause === 'reconnect') {
                $devices = app(DeviceStateService::class);
                $devices->clearAllNodeDevices($legacy->id, $devices->getNodeSequence($legacy->id));
            } else {
                Redis::hset("user_devices:{$user->id}", "{$legacy->id}:192.0.2.1", time() - 301);
            }
            $this->confirmHandoffActivity($new, $user, 2);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 2);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $cause);

            // A report without the IP still counts, and ends the review.
            $this->reportHandoffIPs($legacy, $user, [], 3);
            $this->confirmHandoffActivity($new, $user, 3);
            $this->assertNull($this->handoffCheck($new), $cause);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 4);
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), $cause);
        }
    }

    public function test_handoff_review_of_a_silent_legacy_node_ends_with_the_residual_time(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        Redis::hdel("user_devices:{$user->id}", "{$legacy->id}:192.0.2.1");
        $this->confirmHandoffActivity($new, $user, 2);
        $this->assertNotNull($this->handoffCheck($new));
        $this->ageHandoffConflict($user, 1200);
        $this->confirmHandoffActivity($new, $user, 3);
        $this->assertNull($this->handoffCheck($new));
    }

    public function test_handoff_ip_disappearing_affects_only_its_own_user(): void
    {
        [$gone, $kept] = [$this->makeUser('gone@example.com'), $this->makeUser('kept@example.com')];
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($new);
        $alive = fn (Server $node, array $alive, int $sequence) => $this->postJson('/api/v2/server/report', $this->auth($node) + [
            'alive' => $alive, 'device_sequence' => $sequence, 'device_full_snapshot' => true,
        ])->assertOk();
        $alive($legacy, [$gone->id => ['192.0.2.1'], $kept->id => ['192.0.2.2']], 1);
        $alive($new, [$gone->id => ['198.51.100.1'], $kept->id => ['198.51.100.2']], 1);
        $alive($legacy, [$kept->id => ['192.0.2.2']], 2);
        Redis::del("device:online_touch_due:{$kept->id}");
        $alive($legacy, [$kept->id => ['192.0.2.2']], 3);
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($kept->id));
        $alive($legacy, [$gone->id => ['192.0.2.1'], $kept->id => ['192.0.2.2']], 4);
        $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($gone->id));
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($kept->id));
    }

    public function test_handoff_candidate_change_keeps_the_disconnect_count(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->confirmHandoffActivity($new, $user, 2);
        $before = $this->handoffState($user);
        $this->admitHandoff($new, $user, '198.51.100.2', ['198.51.100.2']);
        $after = $this->handoffState($user);
        $this->assertNotSame($before['id'], $after['id']);
        $this->assertSame($before['disconnects'], $after['disconnects']);
    }

    public function test_handoff_does_not_take_a_move_between_handoff_nodes_for_one_from_the_legacy_node(): void
    {
        // Limit 2. One device stays on the legacy node, another moves from A to B.
        // Seconds since, IPs with uplink as IP => idle seconds, IPs with a connected client.
        $old = '198.51.100.1';
        $new = '203.0.113.2';
        foreach ([
            // Uplink from before the change, or until shortly after, proves nothing.
            'left behind' => [[7, 17, 65, 95, 125], fn ($t) => [$old => $t], fn ($t) => [], false],
            'lingering' => [[7, 17, 36, 65, 95, 125], fn ($t) => [$old => max(0, $t - 35)], fn ($t) => [], false],
            // A dead client is noticed late.
            'dead client' => [[7, 17, 40, 89.4], fn ($t) => [], fn ($t) => [$old], false],
            // A third device really uses A, so the legacy node's can be left behind.
            'uplink' => [[7, 17, 36], fn ($t) => [$old => 0.5], fn ($t) => [], true],
            'connected' => [[7, 17, 65, 89.6], fn ($t) => [], fn ($t) => [$old], true],
            // The newcomer counts from the start.
            'newcomer quiet since' => [[7, 36], fn ($t) => [$old => 0.5], fn ($t) => [], true, 30],
            // It did, but stopped.
            'stopped' => [[36.001], fn ($t) => [$old => 1.002], fn ($t) => [], false],
        ] as $case => $row) {
            [$checks, $uplink, $live, $asked] = $row;
            $user = $this->makeUser('elsewhere-' . crc32($case) . '@example.com');
            $user->update(['device_limit' => 2]);
            [$legacy, $a, $b] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($a, $user, [$old], 1);
            $this->admitHandoff($b, $user, $new)->assertJsonPath('decision', 'wait');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, $new)->assertJsonPath('decision', 'allow');
            $this->reportHandoffIPs($b, $user, [$new], 1);
            foreach ($checks as $at) {
                $this->assertArrayNotHasKey($user->id, $this->handoffBans($legacy), "{$case}, before {$at}");
                $idle = array_map(fn ($seconds) => (int) round($seconds * 1000), $uplink($at));
                $this->checkHandoff($user, $at, [[$a, [$old], $idle, $live($at)], [$b, [$new], [$new => 1000 * ($row[4] ?? 0)]]]);
            }
            $this->assertSame($asked, isset($this->handoffBans($legacy)[$user->id]), $case);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $case);
        }
    }

    public function test_handoff_answer_that_arrives_late_does_not_make_earlier_uplink_settle(): void
    {
        // Limit 2. One device stays on the legacy node, another moves from A to B and
        // last sends over A 34.9 seconds later.
        foreach ([0, 0.3, 2, 20] as $late) {
            $user = $this->makeUser('late-' . ($late * 10) . '@example.com');
            $user->update(['device_limit' => 2]);
            [$legacy, $a, $b] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($a, $user, ['198.51.100.1'], 1);
            $this->admitHandoff($b, $user, '203.0.113.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '203.0.113.2');
            $this->reportHandoffIPs($b, $user, ['203.0.113.2'], 1);
            $this->checkHandoff($user, 65, [[$b, ['203.0.113.2'], ['203.0.113.2']]]);
            $this->travelHandoff($user, 65 + $late);
            $this->answerHandoff($a, $user, $this->handoffState($user)['id'], 9, ['198.51.100.1'], ['198.51.100.1' => 30100], [], $late);
            $this->assertArrayNotHasKey($user->id, $this->handoffBans($legacy), "{$late} seconds");
            $this->assertSame(['203.0.113.2'], array_keys($this->handoffState($user)['settled']));
        }
    }

    public function test_handoff_does_not_disconnect_a_device_over_its_own_other_address(): void
    {
        // The legacy node has the device's IPv4 address and A its IPv6 address. The
        // newcomer on B is open but sends nothing.
        foreach ([false, true] as $used) {
            $user = $this->makeUser('own-' . (int) $used . '@example.com');
            [$legacy, $a, $b] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($a, $user, ['2001:db8::1'], 1);
            $this->admitHandoff($b, $user, '203.0.113.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '203.0.113.2');
            $this->reportHandoffIPs($b, $user, ['203.0.113.2'], 1);
            foreach ([7, 17, 65] as $at) {
                $this->checkHandoff($user, $at, [[$a, ['2001:db8::1'], ['2001:db8::1']], [$b, ['203.0.113.2'], $used ? ['203.0.113.2'] : []]]);
            }
            $this->assertSame($used, isset($this->handoffBans($legacy)[$user->id]));
        }
    }

    public function test_handoff_legacy_uplink_does_not_count_the_ip_another_device_left(): void
    {
        $old = '198.51.100.1';
        $new = '203.0.113.2';
        foreach (['left behind' => false, 'in use' => true] as $case => $used) {
            $user = $this->makeUser('uplink-' . crc32($case) . '@example.com');
            $user->update(['device_limit' => 2]);
            [$legacy, $a, $b] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($a, $user, [$old], 1);
            $this->admitHandoff($b, $user, $new);
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, $new);
            $this->reportHandoffIPs($b, $user, [$new], 1);
            // The legacy node's own device sends all the time.
            foreach ([7, 36, 65, 95] as $at) {
                $this->checkHandoff($user, $at, [[$a, [$old], [$old => $used ? 0 : $at * 1000]], [$b, [$new], [$new]]]);
                if (!Redis::exists("device:handoff:user:{$user->id}")) {
                    break;
                }
                $this->reportHandoffTraffic($legacy, $user, 100, 0);
            }
            $this->assertSame($used, app(DeviceBanService::class)->activeDeadline($user->id) !== null, $case);
        }
    }

    public function test_handoff_new_candidate_forgets_what_had_settled_before(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$legacy, $a, $b] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        foreach ([[$legacy, '192.0.2.1'], [$a, '198.51.100.1'], [$b, '203.0.113.2']] as [$node, $ip]) {
            $this->reportHandoffIPs($node, $user, [$ip], 1);
        }
        $this->checkHandoff($user, 40, [[$a, ['198.51.100.1'], ['198.51.100.1']], [$b, ['203.0.113.2'], []]]);
        $before = $this->handoffState($user);
        $this->assertSame(['198.51.100.1'], array_keys($before['settled']));
        // The device seen on A can be the one that now moved to B.
        $this->admitHandoff($b, $user, '203.0.113.2', ['203.0.113.2']);
        $after = $this->handoffState($user);
        $this->assertNotSame($before['id'], $after['id']);
        $this->assertSame($before['active'], $after['active']);
        $this->assertSame([], $after['settled']);
    }

    public function test_handoff_state_stored_before_settled_activity_was_recorded_is_accepted(): void
    {
        [$user, $a, $b] = $this->startHandoff('stored');
        $state = $this->handoffState($user);
        unset($state['settled']);
        Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
        $this->checkHandoff($user, 7, [[$a, ['192.0.2.1'], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2']]]);
        $this->assertSame([], $this->handoffState($user)['settled']);
    }

    public function test_handoff_does_not_take_resent_traffic_for_continued_uplink(): void
    {
        // Seconds after the move, uplink, downlink. Banned or not.
        foreach ([
            'resent' => [[[40, 100, 5], [100, 100, 5]], false],
            'resent with downlink since' => [[[40, 100, 5], [100, 100, 50]], false],
            'resent with uplink since' => [[[40, 100, 5], [100, 101, 5]], true],
            'less uplink' => [[[40, 100, 5], [100, 1, 5]], true],
            'resent twice' => [[[40, 100, 5], [100, 100, 5], [160, 100, 5]], false],
            'resent twice, then uplink' => [[[40, 100, 5], [100, 100, 5], [160, 130, 5]], true],
            'first before the settle time' => [[[34, 100, 5], [94, 100, 5], [154, 100, 5]], false],
            'first before the settle time, then uplink' => [[[34, 100, 5], [94, 130, 5], [154, 7, 5]], true],
            'first before the settle time, resent, then uplink' => [[[34, 100, 5], [94, 100, 5], [154, 30, 5]], false],
            'too long ago' => [[[40, 100, 5], [100, 100, 5], [230, 130, 5]], false],
            'no uplink' => [[[40, 100, 5], [100, 0, 50]], false],
            'fresh equal uplink after a downlink-only report' => [[[40, 100, 5], [100, 0, 50], [160, 100, 5]], true],
            'local snapshot briefly missing at the downlink report' => [[[40, 100, 5], [100, 0, 50, true], [160, 100, 5]], true],
            'same uplink after a report without any traffic' => [[[40, 100, 5], [100, 0, 0], [160, 100, 5]], false],
            'same uplink after an invalid fractional downlink report' => [[[40, 100, 5], [100, 0, 0.5], [160, 100, 5]], false],
            'same uplink after an invalid fractional uplink report' => [[[40, 100, 5], [100, 0.5, 50], [160, 100, 5]], false],
        ] as $case => [$reports, $banned]) {
            foreach (['report', 'push'] as $api) {
                $user = $this->makeUser(md5($case . $api) . '@example.com');
                $user->update(['transfer_enable' => 1 << 30]);
                [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
                $this->startLegacyConflict($legacy, $new, $user);
                $at = 0;
                foreach ($reports as $index => $report) {
                    [$second, $uplink, $downlink] = $report;
                    $this->travel($second - $at)->seconds();
                    $at = $second;
                    $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 2 + $index);
                    $this->confirmHandoffActivity($new, $user, 9 + $index);
                    if ($report[3] ?? false) {
                        Redis::hdel("user_devices:{$user->id}", "{$new->id}:198.51.100.2");
                    }
                    $this->reportExactTraffic($legacy, $user, $uplink, $downlink, $api);
                }
                $this->assertSame($banned, isset($this->handoffBans($new)[$user->id]), "{$case}, {$api}");
            }
        }
    }

    public function test_handoff_remembers_resent_traffic_per_node_and_across_a_change_of_limit(): void
    {
        $user = $this->makeUser();
        $user->update(['transfer_enable' => 1 << 30]);
        [$legacy, $other, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->travel(40)->seconds();
        $this->reportExactTraffic($other, $user, 100, 0);
        $this->assertSame([], $this->handoffState($user)['reported']);
        $this->reportExactTraffic($legacy, $user, 100, 0);
        $this->assertSame([$legacy->id => 100], $this->handoffState($user)['reported']);
        $user->update(['device_limit' => 2]);
        $this->reportExactTraffic($legacy, $user, 100, 0);
        $this->assertSame([], $this->handoffState($user)['uplink']);
        $user->update(['device_limit' => 1]);
        $this->travel(10)->seconds();
        $this->reportExactTraffic($legacy, $user, 100, 0);
        $state = $this->handoffState($user);
        $this->assertSame([[], [$legacy->id => 100]], [$state['uplink'], $state['reported']]);

        // A new newcomer starts the checks over, but not what nodes reported.
        $this->admitHandoff($new, $user, '198.51.100.2', ['198.51.100.2'])->assertOk();
        $this->assertNotSame($state['id'], $this->handoffState($user)['id']);
        $this->assertSame([$legacy->id => 100], $this->handoffState($user)['reported']);

    }

    public function test_handoff_tells_the_same_uplink_of_two_legacy_nodes_apart(): void
    {
        $user = $this->makeUser();
        $user->update(['transfer_enable' => 1 << 30]);
        [$first, $second, $new] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($new);
        $this->reportHandoffIPs($first, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($second, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($new, $user, ['198.51.100.2'], 1);
        $this->travel(40)->seconds();
        $this->reportExactTraffic($first, $user, 100, 0);
        $this->reportExactTraffic($second, $user, 100, 0);
        $state = $this->handoffState($user);
        $this->assertSame([$first->id, $second->id], array_keys($state['uplink']));
        $this->assertSame([$first->id => 100, $second->id => 100], $state['reported']);
    }

    public function test_handoff_malformed_resent_record_affects_only_its_user(): void
    {
        $logged = $this->captureBanLogs();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $users = [$this->makeUser('first@example.com'), $this->makeUser('second@example.com')];
        $this->enableHandoff($new);
        foreach ([[$legacy, '192.0.2.1'], [$new, '198.51.100.2']] as [$node, $ip]) {
            $this->postJson('/api/v2/server/report', $this->auth($node) + [
                'alive' => [$users[0]->id => [$ip], $users[1]->id => [$ip]], 'device_sequence' => 1, 'device_full_snapshot' => true,
            ])->assertOk();
        }
        $this->travel(40)->seconds();
        foreach (['text', 5, true, ['x' => 5], [5 => 'x'], [5 => null], [5 => []], [5 => 1.5]] as $bytes => $value) {
            $state = $this->handoffState($users[0]);
            Redis::set("device:handoff:user:{$users[0]->id}", json_encode(['reported' => $value] + $state, JSON_THROW_ON_ERROR));
            $this->postJson('/api/v2/server/report', $this->auth($legacy) + [
                'traffic' => [$users[0]->id => [$bytes + 1, 0], $users[1]->id => [$bytes + 1, 0]],
            ])->assertOk();
            $this->assertSame([$legacy->id => $bytes + 1], $this->handoffState($users[1])['reported'], json_encode($value));
            Redis::set("device:handoff:user:{$users[0]->id}", json_encode($state, JSON_THROW_ON_ERROR));
        }
        $this->assertSame([], $logged->getArrayCopy());
    }

    public function test_handoff_bans_continued_uplink_on_a_legacy_node(): void
    {
        $logged = $this->captureBanLogs();
        foreach (['report', 'push'] as $index => $api) {
            $user = $this->makeUser("uplink-{$api}@example.com");
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->startLegacyConflict($legacy, $new, $user);
            $this->confirmHandoffActivity($new, $user, 9);
            // Reports within 35 seconds, and the first one after, can predate the move.
            $this->travel(10)->seconds();
            $this->reportHandoffTraffic($legacy, $user, 100, 0, $api);
            $this->travel(20)->seconds();
            $this->reportHandoffTraffic($legacy, $user, 100, 0, $api);
            $this->travel(10)->seconds();
            $this->reportHandoffTraffic($legacy, $user, 100, 0, $api);
            $this->travel(20)->seconds();
            $this->confirmHandoffActivity($new, $user, 10);
            $this->assertArrayNotHasKey($user->id, $this->handoffBans($new));
            $this->travel(40)->seconds();
            $this->reportHandoffTraffic($legacy, $user, 100, 0, $api);
            $this->assertArrayHasKey($user->id, $this->handoffBans($new));
            $this->assertSame(['panel', $legacy->id, 2], [$logged[$index]['source'], $logged[$index]['node_id'], $logged[$index]['device_count']]);
            $this->assertEqualsCanonicalizing(['192.0.2.1', '198.51.100.2'], $logged[$index]['ips']);
            $this->assertNull($this->handoffCheck($new));
        }
    }

    public function test_handoff_legacy_uplink_alone_or_with_a_long_gap_is_not_enough(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        // The new IP is never active.
        foreach ([20, 60, 60] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->reportHandoffTraffic($legacy, $user, 100, 0);
        }
        $this->assertSame([], $this->handoffBans($new));
        // An earlier uplink report too old to mark the start of this interval.
        $this->travel(181)->seconds();
        $this->confirmHandoffActivity($new, $user, 10);
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        $this->assertSame([], $this->handoffBans($new));
        // Activity on the new IP that has gone stale.
        $this->travel(121)->seconds();
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        $this->assertSame([], $this->handoffBans($new));
    }

    public function test_handoff_legacy_uplink_counts_one_device_for_all_of_the_nodes_ips(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user, ['192.0.2.1', '192.0.2.9']);
        $this->assertNotNull($this->handoffCheck($new));
        $this->confirmHandoffActivity($new, $user, 9);
        foreach ([20, 60, 60] as $index => $seconds) {
            $this->travel($seconds)->seconds();
            $this->confirmHandoffActivity($new, $user, 10 + $index);
            $this->reportHandoffTraffic($legacy, $user, 100, 0);
        }
        // One of the two IPs on the legacy node may have moved to the new one.
        $this->assertSame([], $this->handoffBans($new));
    }

    public function test_handoff_bans_an_ip_a_legacy_node_reports_past_the_residual_time(): void
    {
        foreach ([[1199, time(), false], [1260, time() - 100, false], [1260, time(), true]] as $index => [$age, $seen, $banned]) {
            $user = $this->makeUser("residual-{$index}@example.com");
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->startLegacyConflict($legacy, $new, $user);
            $this->ageHandoffConflict($user, $age);
            // Seen before or after the 1200-second mark; both are still fresh.
            Redis::hset("user_devices:{$user->id}", "{$legacy->id}:192.0.2.1", $seen);
            $this->confirmHandoffActivity($new, $user, 10);
            $this->assertSame($banned, isset($this->handoffBans($new)[$user->id]), "case {$index}");
        }
    }

    public function test_handoff_residual_time_does_not_ban_idle_ips_on_handoff_nodes(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->ageHandoffConflict($user, 1260);
        $this->confirmHandoffActivity($b, $user, 2);
        $this->assertSame([], $this->handoffBans($a));
        $this->assertNotNull($this->handoffCheck($a));
    }

    public function test_handoff_ignores_legacy_traffic_once_the_conflict_is_cleared(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->reportHandoffIPs($legacy, $user, [], 2);
        $before = $this->handoffState($user);
        $this->travel(40)->seconds();
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        $this->assertSame($before, $this->handoffState($user));
    }

    public function test_handoff_new_candidate_does_not_restart_an_unresolved_legacy_conflict(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        // Opened by a report, so no candidate holds the slot yet.
        $this->startLegacyConflict($legacy, $new, $user);
        $this->ageHandoffConflict($user, 600);
        $before = $this->handoffState($user);
        $this->admitHandoff($new, $user, '198.51.100.2', ['198.51.100.2'])->assertJsonPath('decision', 'wait');
        $after = $this->handoffState($user);
        $this->assertNotSame($before['id'], $after['id']);
        $this->assertSame([$before['conflict_at'], $before['origin']], [$after['conflict_at'], $after['origin']]);
    }

    public function test_handoff_failure_does_not_reject_accepted_traffic(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        Bus::fake();
        Redis::set("device:handoff:user:{$user->id}", '{malformed');
        $this->travel(20)->seconds();
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        Bus::assertDispatchedTimes(TrafficFetchJob::class, 1);
    }

    public function test_handoff_legacy_node_joining_a_review_or_a_downgrade_is_banned(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->assertNotNull($this->handoffCheck($a));
        $this->assertSame([], $this->handoffBans($a));
        $this->postJson('/api/v2/server/handshake', $this->auth($b))->assertOk()->assertJsonMissingPath('device_handoff_v1');
        $this->reportHandoffIPs($b, $user, ['203.0.113.3'], 2);
        $this->assertArrayHasKey($user->id, $this->handoffBans($a));
    }

    public function test_handoff_bans_sharing_that_starts_late(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        // Both stay idle at first. Regular polls are not aligned, but every node
        // is told the same instant, however late it polls.
        foreach ([0 => 7, 6 => 7, 7 => 17, 16 => 17, 17 => 65, 40 => 65, 64 => 65, 65 => 95, 94 => 95, 95 => 125, 500 => 515] as $at => $next) {
            $this->travelHandoff($user, $at);
            $this->assertSame([($next - $at) * 1000, ($next - $at) * 1000], [$this->handoffCheck($a)['next_ms'], $this->handoffCheck($b)['next_ms']]);
        }
        // A timer that fires slightly early does not repeat its instant.
        $this->travelHandoff($user, 514.6);
        $this->assertSame(30400, $this->handoffCheck($a)['next_ms']);

        $both = [[$a, ['192.0.2.1'], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2']]];
        $this->checkHandoff($user, 515, $both);
        $this->assertSame([], $this->handoffBans($a));
        $this->checkHandoff($user, 545, $both);
        $this->assertArrayHasKey($user->id, $this->handoffBans($a));
    }

    public function test_handoff_ignores_uplink_from_the_35_seconds_after_the_change(): void
    {
        // The earlier network keeps carrying traffic until $last, in seconds.
        foreach ([[7, false], [35, false], [35.001, true]] as $index => [$last, $counts]) {
            [$user, $a, $b] = $this->startHandoff("settle-{$index}");
            foreach ([7, 17, 34, 65] as $at) {
                $this->checkHandoff($user, $at, [
                    [$a, ['192.0.2.1'], ['192.0.2.1' => (int) round(max(0, $at - $last) * 1000)]],
                    [$b, ['198.51.100.2'], ['198.51.100.2']],
                ]);
            }
            $this->assertSame($counts, isset($this->handoffState($user)['checks'][0]['uplink'][$a->id]), "until {$last}");
            $this->checkHandoff($user, 95, [
                [$a, ['192.0.2.1'], ['192.0.2.1' => (int) round((95 - $last) * 1000)]], [$b, ['198.51.100.2'], ['198.51.100.2']],
            ]);
            $this->assertSame([], $this->handoffBans($a));
        }
    }

    public function test_handoff_check_that_is_slightly_early_still_ignores_the_first_35_seconds(): void
    {
        foreach ([false, true] as $later) {
            [$user, $a, $b] = $this->startHandoff('early-' . (int) $later);
            if ($later) {
                // Counted from the newer move, not from the start of the conflict.
                $this->checkHandoff($user, 100, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], []]]);
                $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'wait');
            }
            $this->checkHandoff($user, 64.5, [[$a, ['192.0.2.1'], ['192.0.2.1' => 29600]], [$b, ['198.51.100.2'], ['198.51.100.2']]]);
            $this->assertSame([$b->id], array_keys($this->handoffState($user)['checks'][0]['uplink']));
        }
    }

    public function test_handoff_regular_polls_that_coincide_outside_the_checks_do_not_count(): void
    {
        foreach ([
            // Seconds of the polls, the last uplink of the earlier network, banned.
            [[42, 72, 102], 50, false], [[64.499, 94], 1000, false], [[64.5, 94.5], 1000, true],
            [[42, 65, 72, 95], 64, false], [[42, 72, 102], 1000, false],
        ] as $index => [$polls, $last, $banned]) {
            [$user, $a, $b] = $this->startHandoff("poll-{$index}");
            foreach ($polls as $at) {
                $this->checkHandoff($user, $at, [
                    [$a, ['192.0.2.1'], ['192.0.2.1' => (int) round(max(0, $at - $last) * 1000)]],
                    [$b, ['198.51.100.2'], ['198.51.100.2']],
                ]);
            }
            $this->assertSame($banned, isset($this->handoffBans($a)[$user->id]), "case {$index}");
        }
    }

    public function test_handoff_bans_two_connected_clients_after_90_seconds_without_uplink(): void
    {
        $old = ['192.0.2.1'];
        $new = ['198.51.100.2'];
        foreach ([
            // Checks in seconds, the IPs with connected clients on each node, banned.
            'just before' => [[7, 17, 65, 94.499], $old, $new, false],
            'at once' => [[94.5], $old, $new, true],
            'end of the check' => [[99.5], $old, $new, true],
            'between checks' => [[99.501, 110, 124.499], $old, $new, false],
            'scheduled' => [[65, 95], $old, $new, true],
            'earlier client gone' => [[95, 125, 155], [], $new, false],
            'new client gone' => [[95, 125, 155], $old, [], false],
            'unknown' => [[95, 125, 155], [], [], false],
            'not its own' => [[95, 125], ['192.0.2.9'], $new, false],
        ] as $case => [$checks, $oldLive, $newLive, $banned]) {
            [$user, $a, $b] = $this->startHandoff('connected-' . crc32($case));
            foreach ($checks as $at) {
                $this->checkHandoff($user, $at, [[$a, $old, [], $oldLive], [$b, $new, [], $newLive]]);
            }
            $this->assertSame($banned, isset($this->handoffBans($a)[$user->id]), $case);
        }
    }

    public function test_handoff_lists_every_user_to_every_node_in_the_same_order(): void
    {
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $users = [];
        for ($i = 0; $i < 260; $i++) {
            $users[] = $this->makeUser("many-{$i}@example.com")->id;
        }
        $alive = fn (array $ids, string $ip) => ['device_sequence' => 1, 'device_full_snapshot' => true, 'alive' => array_fill_keys($ids, [$ip])];
        $this->postJson('/api/v2/server/report', $this->auth($a) + $alive($users, '192.0.2.1'))->assertOk();
        $this->postJson('/api/v2/server/report', $this->auth($b) + $alive(array_reverse($users), '198.51.100.2'))->assertOk();
        $checks = fn (Server $node) => $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($node)))->assertOk()->json('checks');
        $this->assertSame($users, array_column($checks($a), 'user_id'));
        $this->assertSame($checks($a), $checks($b));

        // Saving a state does not move its user to another place.
        $state = $this->handoffState(User::find($users[0]));
        $answer = ['id' => $state['id'], 'user_id' => $users[0], 'sequence' => 2, 'ips' => ['192.0.2.1'], 'active' => [], 'live' => []];
        $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => [$answer]])->assertOk()->assertJsonPath('checks', []);
        $this->assertSame($users, array_column($checks($a), 'user_id'));

        // Nodes answer in requests of at most 128 users each.
        $this->travel(95)->seconds();
        $states = array_column($checks($a), 'id', 'user_id');
        foreach (array_chunk($users, 128) as $batch) {
            foreach ([[$a, '192.0.2.1'], [$b, '198.51.100.2']] as [$node, $ip]) {
                $this->postJson('/api/v2/server/device-handoff', $this->auth($node) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => array_map(fn (int $id) => [
                    'id' => $states[$id], 'user_id' => $id, 'sequence' => 3, 'ips' => [$ip], 'active' => [], 'live' => [$ip],
                ], $batch)])->assertOk();
            }
        }
        $this->assertEqualsCanonicalizing($users, array_keys($this->handoffBans($a)));
        $this->assertSame([], $checks($a));
    }

    public function test_handoff_ignores_answers_about_users_the_node_does_not_serve(): void
    {
        [$user, $a, $b] = $this->startHandoff('moved');
        $other = $this->makeUser('unlimited@example.com');
        $user->update(['group_id' => 2]);
        $answers = fn (Server $node, string $ip) => $this->postJson('/api/v2/server/device-handoff', $this->auth($node) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => [
            ['id' => $this->handoffState($user)['id'], 'user_id' => $user->id, 'sequence' => 5, 'ips' => [$ip], 'active' => [], 'live' => [$ip]],
            ['id' => 'x', 'user_id' => $other->id, 'sequence' => 6, 'ips' => [], 'active' => [], 'live' => []],
            ['id' => 'x', 'user_id' => 999999, 'sequence' => 7, 'ips' => [], 'active' => [], 'live' => []],
        ]])->assertOk();
        $this->travelHandoff($user, 95);
        $answers($a, '192.0.2.1');
        $answers($b, '198.51.100.2');
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
        $user->update(['group_id' => 1]);
        $answers($a, '192.0.2.1');
        $answers($b, '198.51.100.2');
        $this->assertNotNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_connected_client_and_uplink_elsewhere_are_two_devices(): void
    {
        // One node cannot tell whether its client is connected.
        foreach ([[[65, 95], false], [[95, 125], false], [[65, 95, 125, 155], true], [[65, 95, 155, 185], false]] as $index => [$checks, $banned]) {
            [$user, $a, $b] = $this->startHandoff("mixed-{$index}");
            foreach ($checks as $at) {
                $this->checkHandoff($user, $at, [[$a, ['192.0.2.1'], [], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2']]]);
            }
            $this->assertSame($banned, isset($this->handoffBans($a)[$user->id]), "case {$index}");
        }
    }

    public function test_handoff_connected_clients_need_intersecting_sample_times_or_an_earlier_observation(): void
    {
        foreach ([[0, false, true], [3, false, false], [3, true, true], [4.501, true, false]] as $index => [$gap, $earlier, $banned]) {
            [$user, $a, $b] = $this->startHandoff("connected-together-{$index}");
            $first = [$a, ['192.0.2.1'], [], ['192.0.2.1']];
            $second = [$b, ['198.51.100.2'], [], ['198.51.100.2']];
            if ($earlier) {
                $this->checkHandoff($user, 65, [$first, $second]);
            }
            $this->checkHandoff($user, 95, [$first]);
            $this->checkHandoff($user, 95 + $gap, [$second]);
            $this->assertSame($banned, isset($this->handoffBans($a)[$user->id]), "gap {$gap}, earlier " . (int) $earlier);
        }
    }

    public function test_handoff_device_reports_preserve_capability_when_the_checker_is_unavailable(): void
    {
        foreach ([false, true] as $websocket) {
            $user = $this->makeUser('capability-' . (int) $websocket . '@example.com');
            [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($b, $user, [], 1);
            $key = "device:handoff:capability:{$b->id}";
            Redis::del($key);
            $report = function (int $sequence) use ($websocket, $user, $b): void {
                $ips = [$user->id => ['198.51.100.2']];
                $meta = ['device_sequence' => $sequence, 'device_handoff_v1' => true];
                if ($websocket) {
                    [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                    $connection = new TcpConnection(new Select(), $socket);
                    try {
                        NodeEventHandlers::handleDeviceReport($connection, $b->id, $meta + ['devices' => $ips]);
                    } finally {
                        $connection->destroy();
                        fclose($peer);
                    }
                } else {
                    $this->postJson('/api/v2/server/report', $this->auth($b) + $meta + ['alive' => $ips, 'device_full_snapshot' => true])->assertOk();
                }
            };
            $report(1);
            $this->assertFalse((bool) Redis::get($key));
            $report(2);
            $this->assertSame('1', Redis::get($key));
            $this->assertArrayNotHasKey($user->id, $this->handoffBans($a));
            $this->assertNotNull($this->handoffCheck($a));
        }
    }

    public function test_handoff_answers_count_by_when_the_node_sampled(): void
    {
        [$old, $new] = ['192.0.2.1', '198.51.100.2'];
        // Seconds after the change, when each node sampled and how long its answer took, banned.
        $together = fn (float ...$times) => array_map(fn ($at) => [$at, 0, $at, 0], $times);
        foreach ([
            // Connected clients.
            'late' => [true, [[95, 0, 95, 20]], true], 'both late' => [true, [[95, 25, 95, 29]], true],
            'after the check' => [true, [[99.5, 0, 99.501, 0]], false], 'at its end' => [true, [[99.5, 0, 99.5, 0]], true],
            'before the check' => [true, [[94.499, 3, 94.5, 3]], false], 'at its beginning' => [true, [[94.5, 3, 94.5, 3]], true],
            'same sample time, different arrivals' => [true, [[95, 0, 95, 6]], true], 'in the next check' => [true, [[125, 0, 95, 30]], false],
            // The check ended 99.5 seconds after the change.
            'just in time' => [true, [[95, 49.5, 95, 49.5]], true], 'too late' => [true, [[95, 49.501, 95, 49.501]], false],
            'only one too late' => [true, [[95, 0, 95, 49.501]], false],
            // Uplink, in two checks.
            'uplink' => [false, $together(65, 95), true], 'uplink late' => [false, [[65, 0, 65, 8], [95, 0, 95, 12]], true],
            'uplink, one after the check' => [false, [[65, 0, 69.501, 0], [95, 0, 99.501, 0]], false],
            'uplink, one before the check' => [false, [[64.499, 4, 65, 4], [95, 0, 95, 0]], false],
            'uplink, both very late' => [false, [[65, 49, 65, 49], [95, 49.5, 95, 49.5]], true],
            'uplink, second too late' => [false, [[65, 0, 65, 0], [95, 49.501, 95, 49.501]], false],
        ] as $case => [$connected, $checks, $banned]) {
            [$user, $a, $b] = $this->startHandoff('sampled-' . crc32($case));
            foreach ($checks as [$atA, $lateA, $atB, $lateB]) {
                $answers = [[$atA + $lateA, $a, $old, $lateA], [$atB + $lateB, $b, $new, $lateB]];
                usort($answers, fn ($x, $y) => $x[0] <=> $y[0]);
                foreach ($answers as [$arrives, $node, $ip, $late]) {
                    if (Redis::exists("device:handoff:user:{$user->id}")) {
                        $this->travelHandoff($user, $arrives);
                        $this->answerHandoff($node, $user, $this->handoffState($user)['id'], ++$this->checkSequence, [$ip], $connected ? [] : [$ip], $connected ? [$ip] : [], $late);
                    }
                }
            }
            $this->assertSame($banned, isset($this->handoffBans($a)[$user->id]), $case);
        }
    }

    /** @param list<array{0: int, 1: float, 2?: float, 3?: bool}> $samples node, when it sampled, how much later that can have been, whether it shows its IP in use; in order of arrival */
    private function banAfterSamples(string $name, int $limit, array $samples, bool $connected): bool
    {
        $this->travelBack();
        $user = $this->makeUser("{$name}@example.com");
        $user->update(['device_limit' => $limit]);
        $ips = ['192.0.2.1', '198.51.100.2', '203.0.113.3'];
        $nodes = array_map(fn () => $this->makeServer(1), range(0, $limit));
        $this->freezeTime();
        $this->enableHandoff(...$nodes);
        foreach (array_slice($nodes, 0, $limit) as $n => $node) {
            $this->reportHandoffIPs($node, $user, [$ips[$n]], 1);
        }
        $this->admitHandoff($nodes[$limit], $user, $ips[$limit]);
        $this->travel(2)->seconds();
        $this->admitHandoff($nodes[$limit], $user, $ips[$limit]);
        $this->reportHandoffIPs($nodes[$limit], $user, [$ips[$limit]], 1);
        $end = max(array_column($samples, 1)) + 8;
        foreach ($samples as $index => $sample) {
            if (Redis::exists("device:handoff:user:{$user->id}")) {
                [$n, $at] = $sample;
                $this->travelHandoff($user, $end);
                $this->answerHandoff($nodes[$n], $user, $this->handoffState($user)['id'], 100 + $index, [$ips[$n]],
                    $connected || !($sample[3] ?? true) ? [] : [$ips[$n]], $connected && ($sample[3] ?? true) ? [$ips[$n]] : [], $end - $at, $sample[2] ?? 0);
            }
        }
        return app(DeviceBanService::class)->activeDeadline($user->id) !== null;
    }

    public function test_handoff_result_does_not_depend_on_the_order_in_which_samples_arrive(): void
    {
        $permutations = function (array $items) use (&$permutations): array {
            if (count($items) < 2) {
                return [$items];
            }
            $all = [];
            foreach ($items as $i => $item) {
                foreach ($permutations(array_values(array_diff_key($items, [$i => true]))) as $rest) {
                    $all[] = [$item, ...$rest];
                }
            }
            return $all;
        };
        foreach ([
            // Connected clients: limit, samples, banned. A sample is the node, its time
            // and, if it shows something else, whether its client was connected.
            'all together' => [2, [[0, 95], [1, 95], [2, 95]], true, true],
            'all in the check, at disjoint times' => [2, [[0, 95], [1, 97.5], [2, 99.5]], true, false],
            'one after the check' => [2, [[0, 95], [1, 97.5], [2, 99.501]], true, false],
            'one too early' => [1, [[0, 94.499], [1, 95]], true, false],
            'one node answers again' => [1, [[0, 95], [0, 101], [1, 95]], true, true],
            'one node answers again at once' => [1, [[0, 95], [0, 96], [1, 95]], true, true],
            'it no longer knows' => [1, [[0, 95], [0, 96, 0, false], [1, 95]], true, true],
            'it knows only later' => [1, [[0, 95, 0, false], [0, 96], [1, 95]], true, false],
            'both change' => [1, [[0, 95], [0, 96, 0, false], [1, 95, 0, false], [1, 96]], true, false],
            'never together' => [1, [[0, 95], [0, 125, 0, false], [1, 95, 0, false], [1, 125]], true, false],
            // Uplink, in two checks.
            'two checks' => [1, [[0, 65], [1, 65], [0, 95], [1, 95]], false, true],
            'two checks, shifted' => [1, [[0, 65], [1, 69], [0, 96], [1, 95]], false, true],
            'one check' => [1, [[0, 65], [1, 65], [0, 95]], false, false],
            'not in a row' => [1, [[0, 65], [1, 65], [0, 95, 0, false], [1, 95]], false, false],
            'first check incomplete' => [1, [[0, 64.4], [1, 65], [0, 95], [1, 95]], false, false],
        ] as $case => [$limit, $samples, $connected, $banned]) {
            foreach ($permutations($samples) as $order => $permutation) {
                $this->assertSame($banned, $this->banAfterSamples('order-' . crc32($case) . "-{$order}", $limit, $permutation, $connected), "{$case}: " . json_encode($permutation));
            }
        }
    }

    /**
     * The rules of device-limit.md, written down directly: whether the samples
     * that count show that the limit is exceeded. Times are milliseconds since
     * the request, and every choice of one sample per node is tried.
     *
     * @param list<array{node: int, at: int, until: int, live: list<string>, uplink: array<string, int>}> $samples
     */
    private function evidenceExceeds(array $samples, array $sources, ?array $candidate, int $limit, int $since, int $now): bool
    {
        $begin = fn (int $check) => 64500 + 30000 * $check;
        $pair = array_filter([$candidate['ip'] ?? null, $candidate['also'] ?? null]);
        $exceeds = function (array $ips) use ($pair, $sources, $limit): bool {
            if (array_intersect($ips, $pair) !== []) {
                $ips = [...$ips, ...array_intersect($pair, array_merge([], ...array_values($sources)))];
            }
            $ips = array_unique($ips);
            $six = count(array_filter($ips, fn ($ip) => str_contains($ip, ':')));
            return max($six, count($ips) - $six) > $limit;
        };
        $choices = static function (array $byNode): array {
            $choices = [[]];
            foreach ($byNode as $options) {
                $choices = array_merge(...array_map(fn ($chosen) => array_map(fn ($one) => [...$chosen, ...$one], [[], ...$options]), $choices));
            }
            return $choices;
        };
        $hit = [];
        $observed = [];
        for ($check = 0; $check < 12; $check++) {
            if ($begin($check) + 5000 < $now - 75000) {
                continue;
            }
            $uplink = [];
            $live = [];
            foreach ($samples as $sample) {
                $own = intdiv($sample['at'] - 64500, 30000);
                if ($sample['at'] < 64500 || $sample['until'] > $begin($own) + 5000 || $sample['at'] <= $since) {
                    continue;
                }
                foreach ($sample['uplink'] as $ip => $sent) {
                    $first = $check === 0 ? 35000 : $begin($check - 1) + 5000;
                    if ($sent > max($first, $since) && $sent + $sample['until'] - $sample['at'] <= $begin($check) + 5000 && $own - $check <= 1 && $own >= $check) {
                        $uplink = [...$uplink, ...array_intersect([$ip], $sources[$sample['node']] ?? [])];
                    }
                }
                if ($own === $check) {
                    $live[] = $sample;
                    $observed[$check][$sample['node']] = array_unique([
                        ...($observed[$check][$sample['node']] ?? []), ...$sample['live'],
                    ]);
                }
            }
            $hit[$check] = $exceeds($uplink);
            if ($check >= 1) {
                $repeated = [];
                foreach ($live as $sample) {
                    $node = $sample['node'];
                    $repeated[$node][] = array_intersect($sample['live'], $observed[$check - 1][$node] ?? [], $sources[$node] ?? []);
                }
                foreach ($choices($repeated) as $chosen) {
                    if ($exceeds($chosen)) {
                        return true;
                    }
                }
                foreach (array_column($live, 'at') as $instant) {
                    $at = [];
                    foreach ($live as $sample) {
                        if ($sample['at'] <= $instant && $sample['until'] >= $instant) {
                            $node = $sample['node'];
                            $at[$node][] = array_intersect($sample['live'], $sources[$node] ?? []);
                        }
                    }
                    foreach ($choices($at) as $chosen) {
                        if ($exceeds($chosen)) {
                            return true;
                        }
                    }
                }
            }
            if ($hit[$check] && ($hit[$check - 1] ?? false)) {
                return true;
            }
        }
        return false;
    }

    public function test_handoff_judges_random_samples_like_the_rules_written_down_directly(): void
    {
        $seed = 20261129;
        $random = function (int $max) use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
            return intdiv($seed, 65536) % ($max + 1);
        };
        $pick = fn (array $of) => $of[$random(count($of) - 1)];
        $seen = ['banned' => 0, 'not banned' => 0, 'limit changed' => 0, 'paired' => 0, 'too late' => 0, 'outside' => 0, 'banned in two checks' => 0];
        for ($case = 0; $case < 250; $case++) {
            $this->travelBack();
            $limit = $pick([1, 1, 2]);
            $user = $this->makeUser("random-{$case}@example.com");
            $user->update(['device_limit' => $limit]);
            $nodes = array_map(fn () => $this->makeServer(1), range(0, $limit));
            $ips = array_map(fn ($n) => ["192.0.2.{$n}", "2001:db8::{$n}"], range(1, $limit + 1));
            // The last node has the newcomer, at first with its IPv4 address only.
            $ips[$limit] = [$ips[$limit][0]];
            $this->freezeTime();
            $this->enableHandoff(...$nodes);
            foreach (array_slice($nodes, 0, $limit) as $n => $node) {
                $this->reportHandoffIPs($node, $user, $ips[$n], 1);
            }
            $this->admitHandoff($nodes[$limit], $user, $ips[$limit][0]);
            $this->travel(2)->seconds();
            $this->admitHandoff($nodes[$limit], $user, $ips[$limit][0]);
            $this->reportHandoffIPs($nodes[$limit], $user, $ips[$limit], 1);
            $start = $this->handoffState($user)['started_at'];
            $useUplink = $random(1) === 0;

            $events = [];
            foreach (range(0, 2) as $check) {
                foreach (array_keys($nodes) as $n) {
                    foreach (range(0, $random(1)) as $_) {
                        $at = 65000 + 30000 * $check + $pick($useUplink ? [-500, 0, 0, 0, 100, 100, 700, 2000, 4400, 4501] : [-501, -500, 0, 100, 700, 2000, 4400, 4500, 4501]);
                        $error = $pick([0, 0, 1, 300, 2500]);
                        $events[] = [$at + $pick($useUplink ? [0, 0, 5, 300, 2500, 6000, 18000, 49000] : [0, 0, 5, 300, 2500, 6000, 18000, 44000, 49000, 52000]), 'sample', $n, $at, $error];
                    }
                }
            }
            if ($random(3) === 0) {
                $events[] = [65000 + $random(70) * 1000, 'limit', $pick([1, 2]), 0, 0];
            }
            if ($random(3) === 0) {
                $events[] = [65000 + $random(70) * 1000, 'pair', 0, 0, 0];
            }
            usort($events, fn ($x, $y) => $x[0] <=> $y[0]);

            $samples = [];
            $since = 0;
            $known = $limit;
            $sequence = 100;
            foreach ($events as [$time, $kind, $n, $at, $error]) {
                if (!Redis::exists("device:handoff:user:{$user->id}")) {
                    break;
                }
                $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampMs($start + $time));
                if ($kind === 'limit') {
                    $seen['limit changed'] += (int) ($limit !== $n);
                    $limit = $n;
                    $user->update(['device_limit' => $limit]);
                    continue;
                }
                if ($kind === 'pair') {
                    $node = end($nodes);
                    $this->admitHandoff($node, $user, '2001:db8::99', $ips[array_key_last($ips)]);
                    if (Redis::exists("device:handoff:user:{$user->id}") && ($this->handoffState($user)['candidate']['also'] ?? null) !== null) {
                        $ips[array_key_last($ips)][] = '2001:db8::99';
                        $this->reportHandoffIPs($node, $user, $ips[array_key_last($ips)], ++$sequence);
                        $seen['paired']++;
                        $since = $time;
                    }
                    // The admission notices another limit as well, if it keeps the state.
                    if ($known !== $limit && Redis::exists("device:handoff:user:{$user->id}") && $this->handoffState($user)['limit'] === $limit) {
                        $since = $time;
                        $known = $limit;
                    }
                    continue;
                }
                $uplink = $live = [];
                foreach ($ips[$n] as $ip) {
                    if (!$useUplink && $random(3) > 0) {
                        $live[] = $ip;
                    }
                    if ($useUplink && $random(4) > 0) {
                        $uplink[$ip] = $pick([0, 0, 0, 0, 0, 0, 400, 400, 5000, 25400, 25500, 29000, 33000, 60000]);
                    }
                }
                if ($known !== $limit) {
                    $since = $time;
                    $known = $limit;
                }
                $check = intdiv($at - 64500, 30000);
                $late = $at >= 64500 && 69500 + 30000 * $check < $time - 45000;
                $seen['too late'] += (int) $late;
                $seen['outside'] += (int) ($at < 64500 || min($time, $at + $error) > 69500 + 30000 * $check);
                if (!$late) {
                    $samples[] = ['node' => $nodes[$n]->id, 'at' => $at, 'until' => min($time, $at + $error), 'live' => $live,
                        'uplink' => array_map(fn ($idle) => $at - $idle, $uplink)];
                }
                $candidate = $this->handoffState($user)['candidate'];
                $this->answerHandoff($nodes[$n], $user, $this->handoffState($user)['id'], ++$sequence, $ips[$n], $uplink, $live, ($time - $at) / 1000, $error / 1000);
                $sources = app(DeviceBanService::class)->getAdmissionSources($user->id);
                $sources = $sources ?: array_combine(array_column($nodes, 'id'), $ips);
                $expected = $this->evidenceExceeds($samples, $sources, $candidate, $limit, $since, $time);
                $banned = app(DeviceBanService::class)->activeDeadline($user->id) !== null;
                $this->assertSame($expected, $banned, "case {$case} at {$time}: limit {$limit}, since {$since}, samples " . json_encode($samples));
                if ($banned) {
                    $seen['banned in two checks'] += (int) $useUplink;
                    break;
                }
            }
            $seen[app(DeviceBanService::class)->activeDeadline($user->id) !== null ? 'banned' : 'not banned']++;
        }
        // The cases are worth something only if they reach all of this.
        foreach ($seen as $what => $times) {
            $this->assertGreaterThan(15, $times, $what . ': ' . json_encode($seen));
        }
    }

    public function test_handoff_a_changed_limit_does_not_judge_what_was_seen_before(): void
    {
        // Both devices were connected while the limit allowed it, and stopped before it was lowered.
        foreach ([false, true] as $still) {
            $user = $this->makeUser('lowered-' . (int) $still . '@example.com');
            $user->update(['device_limit' => 2]);
            [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c);
            // A third IP, which is not in use, keeps the review open.
            foreach ([[$a, '192.0.2.1'], [$b, '198.51.100.2'], [$c, '203.0.113.3']] as [$node, $ip]) {
                $this->reportHandoffIPs($node, $user, [$ip], 1);
            }
            $both = [[$a, ['192.0.2.1'], [], ['192.0.2.1']], [$b, ['198.51.100.2'], [], ['198.51.100.2']]];
            $none = [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], []]];
            $this->checkHandoff($user, 95, $both);
            $user->update(['device_limit' => 1]);
            $this->checkHandoff($user, 110, $still ? $both : $none);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            $this->checkHandoff($user, 125, $still ? $both : $none);
            $this->assertSame($still, app(DeviceBanService::class)->activeDeadline($user->id) !== null);
        }
    }

    public function test_handoff_an_address_paired_later_does_not_count_earlier(): void
    {
        foreach ([false, true] as $still) {
            $user = $this->makeUser('paired-' . (int) $still . '@example.com');
            [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($a, $user, ['192.0.2.1', '2001:db8::1'], 1);
            $this->admitHandoff($b, $user, '2001:db8::2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '2001:db8::2');
            $this->reportHandoffIPs($b, $user, ['2001:db8::2'], 1);
            // The earlier device's IPv4 and the newcomer's IPv6 address are one device.
            $this->checkHandoff($user, 95, [[$a, ['192.0.2.1', '2001:db8::1'], [], ['192.0.2.1']], [$b, ['2001:db8::2'], [], ['2001:db8::2']]]);
            $this->travelHandoff($user, 110);
            $this->admitHandoff($b, $user, '198.51.100.2', ['2001:db8::2'])->assertJsonPath('decision', 'allow');
            $this->assertSame('198.51.100.2', $this->handoffState($user)['candidate']['also']);
            $this->reportHandoffIPs($b, $user, ['2001:db8::2', '198.51.100.2'], 5000);
            $this->checkHandoff($user, 115, [[$a, ['192.0.2.1', '2001:db8::1'], []]]);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            $this->checkSequence += 6000;
            $this->checkHandoff($user, 125, [
                [$a, ['192.0.2.1', '2001:db8::1'], [], $still ? ['192.0.2.1'] : []], [$b, ['2001:db8::2', '198.51.100.2'], [], ['2001:db8::2']],
            ]);
            $this->assertSame($still, app(DeviceBanService::class)->activeDeadline($user->id) !== null);
        }
    }

    public function test_handoff_samples_of_one_node_are_alternatives(): void
    {
        // Limit 2. The first node holds two devices, the second one the newcomer.
        [$a1, $a2, $b1] = ['192.0.2.1', '192.0.2.2', '198.51.100.2'];
        foreach ([
            'both, then one' => [[[$a1, $a2], [$a1]], true], 'one, then both' => [[[$a1], [$a1, $a2]], true],
            'both, then the other' => [[[$a1, $a2], [$a2]], true], 'both, then neither' => [[[$a1, $a2], []], true],
            // A device left one and took the other: never three at a time.
            'one, then the other' => [[[$a1], [$a2]], false],
            'one, the other, both' => [[[$a1], [$a2], [$a2, $a1]], true],
        ] as $case => [$samples, $banned]) {
            foreach ([false, true] as $newcomerFirst) {
                $user = $this->makeUser('alternatives-' . crc32($case) . (int) $newcomerFirst . '@example.com');
                $user->update(['device_limit' => 2]);
                [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
                $this->freezeTime();
                $this->enableHandoff($a, $b);
                $this->reportHandoffIPs($a, $user, [$a1, $a2], 1);
                $this->admitHandoff($b, $user, $b1);
                $this->travel(2)->seconds();
                $this->admitHandoff($b, $user, $b1);
                $this->reportHandoffIPs($b, $user, [$b1], 1);
                $newcomer = function () use ($user, $b, $b1): void {
                    // The newcomer's clock range covers all the instants at
                    // which the other node's alternative samples were taken.
                    $this->travelHandoff($user, 97);
                    $this->answerHandoff($b, $user, $this->handoffState($user)['id'], ++$this->checkSequence, [$b1], [], [$b1], 2, 2);
                };
                $newcomerFirst && $newcomer();
                foreach ($samples as $i => $live) {
                    if (Redis::exists("device:handoff:user:{$user->id}")) {
                        $this->travelHandoff($user, 98);
                        $this->answerHandoff($a, $user, $this->handoffState($user)['id'], ++$this->checkSequence, [$a1, $a2], [], $live, 3 - $i);
                    }
                }
                $newcomerFirst || $newcomer();
                $this->assertSame($banned, app(DeviceBanService::class)->activeDeadline($user->id) !== null, "{$case}, newcomer first: " . (int) $newcomerFirst);
            }
        }
    }

    public function test_handoff_tells_nodes_which_check_takes_place_and_whether_they_are_asked(): void
    {
        [$user, $a, $b] = $this->startHandoff('due');
        foreach ([
            [2, null, true], [5, null, true], [5.001, null, false], [6.499, null, false], [6.5, -2, false], [11.5, -2, false], [11.501, null, false],
            [16.5, -1, false], [21.5, -1, false], [21.501, null, false], [64.499, null, false], [64.5, 0, false], [69.5, 0, false], [69.501, null, false],
            [94.499, null, false], [94.5, 1, false], [99.5, 1, false], [99.501, null, false], [304.5, 8, false],
        ] as [$at, $check, $asked]) {
            $this->travelHandoff($user, $at);
            $listed = $this->handoffCheck($a);
            $this->assertSame([$check, $asked], [$listed['check'], $listed['asked']], "{$at}");
        }
        // Nodes are asked again when another node reports the user. That is not a
        // check, even if one follows at once.
        $c = $this->makeServer(1);
        $this->enableHandoff($c);
        $this->travelHandoff($user, 334);
        $this->assertFalse($this->handoffCheck($a)['asked']);
        $this->reportHandoffIPs($c, $user, ['198.51.100.2'], 1);
        foreach ([[334, null, true], [335, 9, true], [339, 9, true], [339.001, 9, false]] as [$at, $check, $asked]) {
            $this->travelHandoff($user, $at);
            $listed = $this->handoffCheck($c);
            $this->assertSame([$check, $asked], [$listed['check'], $listed['asked']], "{$at}");
        }
    }

    /**
     * Limit 2. One device on a legacy node, one on A, and a quiet newcomer on B,
     * which keeps the review open. A's device sends until $last.
     *
     * @return array{0: User, 1: Server, 2: Server, 3: Server}
     */
    private function startLegacyReview(string $name, float $last): array
    {
        $user = $this->makeUser("{$name}@example.com");
        $user->update(['device_limit' => 2]);
        [$legacy, $a, $b] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($a, $user, ['198.51.100.2'], 1);
        $this->admitHandoff($b, $user, '203.0.113.3');
        $this->travel(2)->seconds();
        $this->admitHandoff($b, $user, '203.0.113.3');
        $this->reportHandoffIPs($b, $user, ['203.0.113.3'], 1);
        foreach ([7, 17, 40, 60, 65, 95] as $at) {
            $this->checkHandoff($user, $at, [[$a, ['198.51.100.2'], ['198.51.100.2' => (int) (max(0, $at - $last) * 1000)]], [$b, ['203.0.113.3'], []]]);
        }
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
        return [$user, $legacy, $a, $b];
    }

    public function test_handoff_a_changed_limit_forgets_activity_and_legacy_uplink(): void
    {
        // Seconds until A's device stops, what notices the new limit first, banned.
        foreach ([
            'stopped, traffic' => [60, 'traffic', false], 'stopped, answer' => [60, 'answer', false], 'stopped, admission' => [60, 'admission', false],
            'in use, traffic' => [1000, 'traffic', true], 'in use, answer' => [1000, 'answer', true],
        ] as $case => [$last, $first, $banned]) {
            [$user, $legacy, $a, $b] = $this->startLegacyReview('limit-' . crc32($case), $last);
            $this->travelHandoff($user, 96);
            $this->reportHandoffTraffic($legacy, $user, 100, 0);
            $this->travelHandoff($user, 100);
            $user->update(['device_limit' => 1]);
            $answer = fn (float $at) => $this->checkHandoff($user, $at, [[$a, ['198.51.100.2'], ['198.51.100.2' => (int) (max(0, $at - $last) * 1000)]]]);
            match ($first) {
                'traffic' => $this->reportHandoffTraffic($legacy, $user, 100, 0),
                'answer' => $answer(101),
                // The newcomer opens another connection.
                'admission' => $this->admitHandoff($b, $user, '203.0.113.3', ['203.0.113.3']),
            };
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $case);
            $this->assertSame([[], []], [$this->handoffState($user)['active'], $this->handoffState($user)['settled']], $case);
            $start = $this->handoffState($user)['started_at'];
            $at = fn (float $seconds) => $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampMs($start + (int) ($seconds * 1000)));
            foreach ([110, 160, 161] as $seconds) {
                if (Redis::exists("device:handoff:user:{$user->id}")) {
                    $at($seconds);
                    $this->reportHandoffTraffic($legacy, $user, 100, 0);
                    if (Redis::exists("device:handoff:user:{$user->id}")) {
                        $answer($seconds);
                    }
                }
            }
            $this->assertSame($banned, app(DeviceBanService::class)->activeDeadline($user->id) !== null, $case);
            $asked = isset($this->handoffBans($legacy)[$user->id]);
            $this->assertSame($banned, $asked, "{$case}: the legacy node");
        }
    }

    public function test_handoff_forgets_evidence_when_an_early_return_observes_a_changed_limit(): void
    {
        foreach ([
            'control' => 2, 'denied admission' => 1, 'legacy traffic' => 4,
            'REST within limit' => 4, 'REST over limit' => 1, 'WebSocket unlimited' => 0,
        ] as $path => $limit) {
            $this->travelBack();
            $user = $this->makeUser('observed-' . crc32($path) . '@example.com');
            $user->update(['device_limit' => 2]);
            [$a, $b, $c, $d, $legacy] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c, $d);
            $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($b, $user, ['192.0.2.2'], 1);
            $this->admitHandoff($c, $user, '192.0.2.3')->assertJsonPath('decision', 'wait');
            $this->travel(2)->seconds();
            $this->admitHandoff($c, $user, '192.0.2.3')->assertJsonPath('decision', 'allow');
            $this->reportHandoffIPs($c, $user, ['192.0.2.3'], 1);
            $sample = [
                [$a, ['192.0.2.1'], ['192.0.2.1']],
                [$b, ['192.0.2.2'], ['192.0.2.2']],
                [$c, ['192.0.2.3'], ['192.0.2.3']],
            ];
            $this->checkHandoff($user, 65, $sample);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $path);
            $this->travelHandoff($user, 70);
            $user->update(['device_limit' => $limit]);

            $sameDevice = ['192.0.2.1', '2001:db8::1'];
            match ($path) {
                'denied admission' => $this->admitHandoff($d, $user, '192.0.2.4')->assertJsonPath('decision', 'deny'),
                'legacy traffic' => $this->reportHandoffTraffic($legacy, $user, 100, 0),
                'REST within limit', 'REST over limit' => $this->reportHandoffIPs($a, $user, $sameDevice, ++$this->checkSequence),
                'WebSocket unlimited' => NodeEventHandlers::handleDeviceReport($this->createMock(TcpConnection::class), $a->id, [
                    'devices' => [$user->id => $sameDevice], 'device_sequence' => ++$this->checkSequence,
                ]),
                'control' => null,
            };
            $user->update(['device_limit' => 2]);
            $this->checkHandoff($user, 95, $sample);
            $this->assertSame($path === 'control', app(DeviceBanService::class)->activeDeadline($user->id) !== null, $path);
        }
    }

    public function test_handoff_late_answer_does_not_restore_activity_from_before_a_changed_limit(): void
    {
        [$user, $legacy, $a, $b] = $this->startLegacyReview('late-limit', 1000);
        $this->travelHandoff($user, 100);
        $user->update(['device_limit' => 1]);
        $this->travelHandoff($user, 101);
        foreach ([1.5, 1, 0] as $late) {
            $this->answerHandoff($a, $user, $this->handoffState($user)['id'], ++$this->checkSequence, ['198.51.100.2'], ['198.51.100.2'], ['198.51.100.2'], $late);
            $this->assertSame([], $this->handoffState($user)['active'], "{$late}");
        }
        $this->checkHandoff($user, 101.001, [[$a, ['198.51.100.2'], ['198.51.100.2']]]);
        $this->assertSame(['198.51.100.2'], array_keys($this->handoffState($user)['active']));
        $this->assertSame(['198.51.100.2'], array_keys($this->handoffState($user)['settled']));
    }

    public function test_handoff_a_changed_limit_is_remembered_by_the_next_candidate(): void
    {
        [$user, $legacy, $a, $b] = $this->startLegacyReview('next', 60);
        $this->travelHandoff($user, 96);
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        // Nobody answers between the change and the new candidate.
        $user->update(['device_limit' => 1]);
        $this->travelHandoff($user, 97);
        $state = $this->handoffState($user);
        $state['candidate'] = null;
        Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
        $this->admitHandoff($b, $user, '203.0.113.3', ['203.0.113.3']);
        $after = $this->handoffState($user);
        $this->assertNotSame($state['id'], $after['id']);
        $this->assertSame([1, [], [], now()->getTimestampMs()], [$after['limit'], $after['active'], $after['uplink'], $after['since']]);
    }

    public function test_handoff_a_changed_limit_does_not_use_earlier_observations_past_the_residual_time(): void
    {
        foreach ([false, true] as $still) {
            [$user, $legacy, $a, $b] = $this->startLegacyReview('residual-limit-' . (int) $still, 60);
            $this->ageHandoffConflict($user, 1300);
            $this->travelHandoff($user, 96);
            foreach ([[$legacy, '192.0.2.1'], [$a, '198.51.100.2'], [$b, '203.0.113.3']] as [$node, $ip]) {
                $this->reportHandoffIPs($node, $user, [$ip], 2);
            }
            // The records say when the panel received them, by the real clock. The
            // limit was 3 until now.
            $state = $this->handoffState($user);
            $state['limit'] = 3;
            $state['conflict_at'] = (int) (microtime(true) * 1000) - 1300000;
            Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
            $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampMs((int) (microtime(true) * 1000) + 2000));
            if ($still) {
                foreach ([[$legacy, '192.0.2.1'], [$a, '198.51.100.2'], [$b, '203.0.113.3']] as [$node, $ip]) {
                    Redis::hset("user_devices:{$user->id}", "{$node->id}:{$ip}", (string) (time() + 10));
                }
            }
            $this->answerHandoff($b, $user, $state['id'], 1, ['203.0.113.3'], []);
            $this->assertSame($still, app(DeviceBanService::class)->activeDeadline($user->id) !== null);
        }
    }

    public function test_handoff_a_paired_address_does_not_make_the_slot_look_idle(): void
    {
        [$user, $a, $b] = $this->startHandoff('paired-idle');
        $check = fn (float $at, array $uplink) => $this->checkHandoff($user, $at, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], $uplink]]);
        $check(40, ['198.51.100.2']);
        $check(80, ['198.51.100.2']);
        $this->admitHandoff($b, $user, '2001:db8::c', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
        $this->assertSame([], $this->handoffState($user)['active']);
        // The slot was used until the change, and must not count as idle since its admission.
        $check(100, []);
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'deny');
        $check(139.9, []);
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'deny');
        $check(140, []);
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'wait');
    }

    public function test_handoff_cost_of_many_different_samples_is_bounded(): void
    {
        $exceeding = new \ReflectionMethod(\App\Services\DeviceHandoffService::class, 'exceeding');
        foreach ([[5, 4, 16, 1], [10, 10, 16, 1], [50, 10, 16, 5], [50, 30, 16, 5]] as [$limit, $nodes, $alternatives, $each]) {
            $live = $sources = [];
            for ($n = 1; $n <= $nodes; $n++) {
                for ($x = 0; $x < $alternatives; $x++) {
                    $live[$n][] = array_map(fn ($i) => "10.{$n}.{$x}.{$i}", range(1, $each));
                    $sources[$n] = [...($sources[$n] ?? []), ...end($live[$n])];
                }
            }
            $start = hrtime(true);
            $found = $exceeding->invoke(null, [], $live, ['candidate' => null], $sources, $limit);
            $ms = (hrtime(true) - $start) / 1e6;
            $this->assertLessThan(2000, $ms, "{$nodes} nodes");
            // What can exceed the limit is still found.
            $this->assertSame($nodes * $each > $limit, $found !== [], "{$nodes} nodes");
        }
        // One combination that looks as good as another can be the only one that exceeds.
        $sources = [1 => ['a', 'b'], 2 => ['a', 'c'], 3 => ['a']];
        foreach ([[['a'], ['b']], [['b'], ['a']]] as $first) {
            foreach ([[['a'], ['c']], [['c'], ['a']]] as $second) {
                $this->assertSame(['a', 'b', 'c'], $exceeding->invoke(null, [], [1 => $first, 2 => $second, 3 => [['a']]], ['candidate' => null], $sources, 2));
            }
        }
        // Those that are kept are the largest.
        $live = $sources = [];
        foreach ([1, 2] as $n) {
            foreach (range(0, 15) as $x) {
                $live[$n][] = $x < 8 ? ["10.{$n}.{$x}.1"] : ["10.{$n}.{$x}.1", "10.{$n}.{$x}.2"];
                $sources[$n] = [...($sources[$n] ?? []), ...end($live[$n])];
            }
        }
        $live[3] = [['10.3.0.1']];
        $sources[3] = ['10.3.0.1'];
        $this->assertCount(5, $exceeding->invoke(null, [], $live, ['candidate' => null], $sources, 4));
        // A node's samples beyond the sixteenth are not kept.
        [$user, $a, $b] = $this->startHandoff('many-samples');
        for ($i = 0; $i < 20; $i++) {
            $this->checkHandoff($user, 95, [[$a, ['192.0.2.1'], [], ["10.0.0.{$i}"]]]);
        }
        $this->assertCount(16, $this->handoffState($user)['checks'][1]['live'][$a->id]);
    }

    public function test_handoff_uncertain_samples_are_not_taken_to_be_together(): void
    {
        foreach ([
            'certain but staggered' => [[[0, 95], [1, 99.5]], false],
            'uncertain, still in the check' => [[[0, 95, 4.5], [1, 98, 1.5]], true],
            'one can be after it' => [[[0, 95, 4.501], [1, 95]], false],
            'the other can be' => [[[0, 95], [1, 98, 1.501]], false],
            'one can be before it' => [[[0, 94.499, 2], [1, 95]], false],
        ] as $case => [$samples, $banned]) {
            foreach ([$samples, array_reverse($samples)] as $order => $arrival) {
                $this->assertSame($banned, $this->banAfterSamples('error-' . crc32($case) . "-{$order}", 1, $arrival, true), $case);
            }
        }
    }

    public function test_handoff_sample_was_taken_before_its_answer_arrived(): void
    {
        // However uncertain the time is, its arrival bounds it.
        [$user, $a, $b] = $this->startHandoff('bounded');
        foreach ([[$a, '192.0.2.1'], [$b, '198.51.100.2']] as [$node, $ip]) {
            $this->travelHandoff($user, 95);
            $this->answerHandoff($node, $user, $this->handoffState($user)['id'], ++$this->checkSequence, [$ip], [], [$ip], 0.2, 60);
        }
        $this->assertNotNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_keeps_mixed_evidence_until_the_last_uplink_can_no_longer_arrive(): void
    {
        [$user, $a, $b] = $this->startHandoff('kept');
        $checks = fn () => array_keys($this->handoffState($user)['checks']);
        $live = [[$a, ['192.0.2.1'], ['192.0.2.1'], ['192.0.2.1']]];
        foreach ([64.4, 65, 70, 95, 125, 155, 185, 215, 234.5] as $at) {
            $this->checkHandoff($user, $at, $live);
        }
        // Round 4 can carry uplink from round 3. It ends at 189.5s and can arrive 45s later.
        $this->assertSame([0, 1, 2, 3, 4, 5], $checks());
        $this->checkHandoff($user, 234.501, $live);
        $this->assertSame([1, 2, 3, 4, 5], $checks());
        // The same again adds nothing, however often a node answers.
        for ($i = 0; $i < 20; $i++) {
            $this->checkHandoff($user, 245, $live);
        }
        $this->assertSame([['192.0.2.1']], array_column($this->handoffState($user)['checks'][6]['live'][$a->id], 'ips'));
        foreach ([['2001:db8::1', '192.0.2.1'], ['192.0.2.1', '2001:db8::1'], []] as $ips) {
            $this->checkHandoff($user, 248, [[$a, ['192.0.2.1'], [], $ips]]);
        }
        $this->assertSame([['192.0.2.1'], ['192.0.2.1', '2001:db8::1']], array_column($this->handoffState($user)['checks'][6]['live'][$a->id], 'ips'));
    }

    public function test_retained_mixed_history_does_not_extend_standalone_proofs(): void
    {
        $confirmed = new \ReflectionMethod(\App\Services\DeviceHandoffService::class, 'confirmed');
        $sources = [1 => ['192.0.2.1'], 2 => ['192.0.2.2']];
        $state = ['started_at' => 0, 'candidate' => null, 'checks' => []];
        foreach (range(0, 3) as $check) {
            $state['checks'][$check]['uplink'] = [1 => ['192.0.2.1' => true], 2 => ['192.0.2.2' => true]];
        }
        // The four old rounds are still available to a newly completed mixed
        // proof. Only one round is current for standalone uplink after 204.5s.
        $this->assertNotEmpty($confirmed->invoke(null, $state, $sources, 1, 204500));
        $this->assertSame([], $confirmed->invoke(null, $state, $sources, 1, 204501));
        foreach ($state['checks'] as $check => &$evidence) {
            $evidence['uplink'] = [3 => ['2001:db8::3' => true]];
            foreach ($sources as $node => $ips) {
                $time = 65000 + $check * 30000 + $node * 500;
                $evidence['live'][$node] = [['ips' => $ips, 'at' => $time, 'until' => $time]];
            }
        }
        unset($evidence);
        $sources[3] = ['2001:db8::3'];
        // Only IPv4 exceeds the limit. Unrelated IPv6 traffic cannot extend
        // the horizon of standalone IPv4 live evidence.
        $this->assertNotEmpty($confirmed->invoke(null, $state, $sources, 1, 204500));
        $this->assertSame([], $confirmed->invoke(null, $state, $sources, 1, 204501));

        // The same IPv6 traffic does corroborate the mixed proof if its
        // explicitly paired IPv4 is the other live client's competitor.
        $state['candidate'] = ['ip' => '2001:db8::3', 'also' => '192.0.2.1'];
        $this->assertNotEmpty($confirmed->invoke(null, $state, $sources, 1, 204501));
        foreach ($state['checks'] as &$evidence) {
            $evidence['uplink'] += [1 => ['192.0.2.1' => true], 2 => ['192.0.2.2' => true]];
        }
        unset($evidence);
        $this->assertNotEmpty($confirmed->invoke(null, $state, $sources, 1, 204501));
    }

    public function test_handoff_uplink_belongs_to_one_check_by_its_own_time(): void
    {
        foreach ([
            // When the node sampled, how much later that can have been, how long before that the IP sent, checks.
            [65, 0, 29.999, [0]], [65, 0, 30, []], [69.5, 0, 0, [0]], [95, 0, 25.499, [1]], [95, 0, 25.5, [0]], [95, 0, 59.999, [0]], [95, 0, 60, []],
            [95, 1, 25.499, [1]], [95, 1, 25.5, []], [95, 1, 26.499, []], [95, 1, 26.5, [0]], [125, 0, 55.5, []], [125, 0, 55.4, [1]], [80, 0, 1, []],
        ] as $case => [$at, $error, $idle, $checks]) {
            [$user, $a, $b] = $this->startHandoff("belongs-{$case}");
            $this->travelHandoff($user, $at + $error);
            $this->answerHandoff($a, $user, $this->handoffState($user)['id'], ++$this->checkSequence, ['192.0.2.1'], ['192.0.2.1' => (int) round($idle * 1000)], [], $error, $error);
            $found = array_keys(array_filter($this->handoffState($user)['checks'], fn ($check) => isset($check['uplink'][$a->id]['192.0.2.1'])));
            $this->assertSame($checks, $found, "case {$case}");
        }
    }

    public function test_handoff_answer_overtaken_by_a_report_still_counts_as_evidence(): void
    {
        [$user, $a, $b] = $this->startHandoff('overtaken');
        // A report that took a later sequence arrives first, in every check.
        $this->travelHandoff($user, 95);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1000);
        $this->answerHandoff($a, $user, $this->handoffState($user)['id'], 900, ['192.0.2.8'], [], ['192.0.2.1', '192.0.2.8']);
        // Its IPs stand: the answer neither restores nor removes any.
        $this->assertEqualsCanonicalizing(["{$a->id}:192.0.2.1", "{$b->id}:198.51.100.2"], Redis::hkeys("user_devices:{$user->id}"));
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
        $this->checkHandoff($user, 95, [[$b, ['198.51.100.2'], [], ['198.51.100.2']]]);
        $this->assertNotNull(app(DeviceBanService::class)->activeDeadline($user->id));

        // What it says about an IP that the report no longer has does not count.
        [$user, $a, $b] = $this->startHandoff('overtaken-gone');
        $this->travelHandoff($user, 95);
        $this->reportHandoffIPs($a, $user, ['192.0.2.9'], 1000);
        $this->answerHandoff($a, $user, $this->handoffState($user)['id'], 900, ['192.0.2.1'], [], ['192.0.2.1']);
        $this->checkHandoff($user, 95, [[$b, ['198.51.100.2'], [], ['198.51.100.2']]]);
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_mixed_tcp_and_uplink_evidence_distinguishes_a_return_from_continuous_sharing(): void
    {
        foreach ([
            ['192.0.2.1', '198.51.100.2', '203.0.113.3'],
            ['2001:db8:1::1', '2001:db8:2::2', '2001:db8:3::3'],
        ] as $ips) {
            [$fixed, $tcp, $ws] = $ips;
            foreach (['return at 60s', 'return at 90s', 'sharing', 'late sharing', 'last uplink carried forward'] as $case) {
                $this->travelBack();
                $user = $this->makeUser('mixed-' . crc32($tcp . $case) . '@example.com');
                $user->update(['device_limit' => 2]);
                [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
                $this->freezeTime();
                $this->enableHandoff($a, $b, $c);
                $this->reportHandoffIPs($a, $user, [$fixed], 1);
                $moves = str_starts_with($case, 'return');
                $origin = $moves ? $c : $b;
                $arrival = $moves ? $b : $c;
                $newIP = $moves ? $tcp : $ws;
                $this->reportHandoffIPs($origin, $user, [$moves ? $ws : $tcp], 1);
                $this->admitHandoff($arrival, $user, $newIP)->assertJsonPath('decision', 'wait');
                $this->travel(2)->seconds();
                $this->admitHandoff($arrival, $user, $newIP)->assertJsonPath('decision', 'allow');
                $this->reportHandoffIPs($arrival, $user, [$newIP], 1);
                $id = $this->handoffState($user)['id'];
                $returnAt = $case === 'return at 60s' ? 60 : 90;
                $delay = $case === 'late sharing' ? 25 : 0;
                foreach ([65, 95, 125, 155] as $round) {
                    if ($moves && $round === $returnAt + 5) {
                        $this->travelHandoff($user, $returnAt);
                        $this->admitHandoff($c, $user, $ws, [$ws])->assertJsonPath('decision', 'allow');
                        $this->assertSame($id, $this->handoffState($user)['id']);
                    }
                    // Last ACK at 89s, either just before returning or during
                    // the 30s overlap. The same ACK is live at 96s and 126s.
                    foreach ([
                        [$a, $fixed, [], [$fixed]],
                        [$b, $tcp, [], !$moves || $round + 1 - 89 <= 45 ? [$tcp] : []],
                        [$c, $ws, !$moves || $round >= $returnAt ? [$ws] : [], []],
                    ] as $offset => [$node, $ip, $active, $live]) {
                        $at = $round + $offset;
                        $late = $delay;
                        if ($case === 'last uplink carried forward' && $round === 155 && $node === $c) {
                            // Round 4 carries the uplink from round 3, at the last
                            // millisecond its sample can be accepted.
                            $at += 30;
                            $active = [$ip => 30000];
                            $late = 47.5;
                        }
                        $this->travelHandoff($user, $at + $late);
                        $this->answerHandoff($node, $user, $id, ++$this->checkSequence, [$ip], $active, $live, $late);
                    }
                    $this->assertSame(!$moves && $round === 155, app(DeviceBanService::class)->activeDeadline($user->id) !== null, $case);
                }
            }
        }
    }

    public function test_websocket_device_snapshot_omits_unlimited_users(): void
    {
        $limited = $this->makeUser('ws-limited@example.com');
        $unlimited = $this->makeUser('ws-unlimited@example.com');
        $unlimited->update(['device_limit' => null]);
        $node = $this->makeServer(1);
        $now = time();
        Redis::hMset("user_devices:{$limited->id}", ["{$node->id}:192.0.2.1" => $now]);
        Redis::hMset("user_devices:{$unlimited->id}", ["{$node->id}:198.51.100.1" => $now]);

        [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($peer, false);
        $connection = new TcpConnection(new Select(), $socket);
        $connection->deviceSourcesV1 = true;
        NodeRegistry::add($node->id, $connection);
        try {
            NodeEventHandlers::handleDeviceRequest($connection, $node->id);
            $requested = json_decode(stream_get_contents($peer), true, flags: JSON_THROW_ON_ERROR)['data'];
            NodeEventHandlers::pushDeviceStateToNode($node->id);
            $pushed = json_decode(stream_get_contents($peer), true, flags: JSON_THROW_ON_ERROR)['data'];
        } finally {
            NodeRegistry::remove($node->id, $connection);
            $connection->destroy();
            fclose($peer);
        }

        foreach ([$requested, $pushed] as $snapshot) {
            $this->assertSame([$limited->id => ['192.0.2.1']], $snapshot['users']);
            $this->assertSame([$limited->id => ['192.0.2.1']], $snapshot['local_only']);
        }
    }

    public function test_device_probe_normalizes_and_deduplicates_ips(): void
    {
        $user = $this->makeUser('probe-dedup@example.com');
        $node = $this->makeServer(1);
        $state = app(DeviceStateService::class);

        $this->assertTrue($state->applyDeviceProbe($node->id, $user->id, ['192.0.2.1:443', '192.0.2.1'], 10));
        $this->assertSame(["{$node->id}:192.0.2.1"], Redis::hkeys("user_devices:{$user->id}"));
        Redis::del('device:db_sync_pending');
        // A second probe with the same duplicated IP should not report a state change.
        $this->assertTrue($state->applyDeviceProbe($node->id, $user->id, ['192.0.2.1', '192.0.2.1'], 11));
        $this->assertFalse((bool) Redis::sismember('device:db_sync_pending', (string) $user->id));
    }

    public function test_handoff_newcomers_pair_is_one_device_when_the_legacy_node_is_asked(): void
    {
        foreach (['203.0.113.2', '2001:db8::c'] as $used) {
            $user = $this->makeUser('pair-' . crc32($used) . '@example.com');
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($new);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 1);
            $this->admitHandoff($new, $user, '203.0.113.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($new, $user, '203.0.113.2');
            $this->reportHandoffIPs($new, $user, ['203.0.113.2'], 1);
            $this->admitHandoff($new, $user, '2001:db8::c', ['203.0.113.2'])->assertJsonPath('decision', 'allow');
            $this->reportHandoffIPs($new, $user, ['203.0.113.2', '2001:db8::c'], 2);
            $this->checkHandoff($user, 7, [[$new, ['203.0.113.2', '2001:db8::c'], [$used]]]);
            $this->assertArrayHasKey($user->id, $this->handoffBans($legacy), $used);
        }
    }

    public function test_handoff_late_sample_does_not_look_like_an_observation_after_the_residual_time(): void
    {
        foreach ([[1198.5, 1203, false], [1203, 1203, true]] as [$sampled, $arrives, $banned]) {
            $user = $this->makeUser('residual-' . (int) ($sampled * 10) . '@example.com');
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->startLegacyConflict($legacy, $new, $user);
            $this->ageHandoffConflict($user, $arrives);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 2);
            $this->answerHandoff($new, $user, $this->handoffState($user)['id'], 9, ['198.51.100.2'], [], [], $arrives - $sampled);
            $this->assertSame($banned, app(DeviceBanService::class)->activeDeadline($user->id) !== null, "sampled at {$sampled}");
        }
    }

    public function test_handoff_sends_its_time_and_does_not_believe_samples_from_the_future(): void
    {
        [$user, $a, $b] = $this->startHandoff('clock');
        $this->travelHandoff($user, 40);
        $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($a)))->assertOk()
            ->assertJsonPath('now_ms', now()->getTimestampMs());
        $this->answerHandoff($b, $user, $this->handoffState($user)['id'], 5, ['198.51.100.2'], ['198.51.100.2' => 1000], [], -60);
        $state = $this->handoffState($user);
        $this->assertSame(now()->getTimestampMs(), $state['answered'][$b->id]);
        $this->assertSame(now()->getTimestampMs() - 1000, $state['active']['198.51.100.2']);
        // Nor does a late one look newer than it is, or take the place of a newer one.
        $this->answerHandoff($b, $user, $state['id'], 6, ['198.51.100.2'], ['198.51.100.2' => 1000], ['198.51.100.2'], 2);
        $this->assertSame($state['answered'], $this->handoffState($user)['answered']);
        $this->travelHandoff($user, 45);
        $this->answerHandoff($b, $user, $state['id'], 7, ['198.51.100.2'], [], [], 2);
        $this->assertSame(now()->getTimestampMs() - 2000, $this->handoffState($user)['answered'][$b->id]);
        $this->checkHandoff($user, 97, [[$a, ['192.0.2.1'], []]]);
        $this->answerHandoff($b, $user, $state['id'], 999, ['198.51.100.2'], [], ['198.51.100.2'], 2);
        foreach (['active', 'settled'] as $kind) {
            $this->assertSame(now()->getTimestampMs() - 2000, $this->handoffState($user)[$kind]['198.51.100.2'], $kind);
        }
    }

    public function test_handoff_connected_clients_count_devices_like_everything_else(): void
    {
        // Within a limit of two, and one device's IPv4 and IPv6 address on two nodes.
        [$user, $a, $b] = $this->startHandoff('connected-limit');
        $user->update(['device_limit' => 2]);
        $this->checkHandoff($user, 95, [[$a, ['192.0.2.1'], [], ['192.0.2.1']], [$b, ['198.51.100.2'], [], ['198.51.100.2']]]);
        $this->assertSame([], $this->handoffBans($a));
        [$user, $a, $b] = $this->startHandoff('connected-families');
        $c = $this->makeServer(1);
        $this->enableHandoff($c);
        $this->admitHandoff($c, $user, '2001:db8::2')->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($c, $user, ['2001:db8::2'], 1);
        $families = [[$b, ['198.51.100.2'], [], ['198.51.100.2']], [$c, ['2001:db8::2'], [], ['2001:db8::2']]];
        $this->checkHandoff($user, 95, [[$a, ['192.0.2.1'], []], ...$families]);
        $this->assertSame([], $this->handoffBans($a));
        // Connected through only one of them, it is still the same second device.
        $this->checkHandoff($user, 125, [[$a, ['192.0.2.1'], [], ['192.0.2.1']], [$b, ['198.51.100.2'], []], $families[1]]);
        $this->assertArrayHasKey($user->id, $this->handoffBans($a));
    }

    public function test_handoff_new_candidate_restarts_the_90_seconds(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $both = [[$a, ['192.0.2.1'], [], ['192.0.2.1']], [$b, ['198.51.100.2'], [], ['198.51.100.2']]];
        $this->checkHandoff($user, 80, $both);
        $this->admitHandoff($b, $user, '198.51.100.2', ['198.51.100.2']);
        $this->checkHandoff($user, 80, $both);
        $this->assertSame([], $this->handoffBans($a));
        $this->checkHandoff($user, 95, $both);
        $this->assertArrayHasKey($user->id, $this->handoffBans($a));
    }

    public function test_handoff_does_not_trust_connections_that_can_come_from_a_relay(): void
    {
        foreach ([
            'children' => [true, null, false], 'no children' => [false, null, true],
            'trusted relays' => [true, ['proxyProtocolTrustedIPs' => ['192.0.2.100']], true, ['192.0.2.1']],
            'relays only' => [true, ['acceptProxyProtocol' => true], true, ['192.0.2.1']],
            'disabled proxy headers' => [true, ['acceptProxyProtocol' => false], false],
            'configured but listener did not enable headers' => [true, ['acceptProxyProtocol' => true], false],
            'different IP used a header-aware listener' => [true, ['acceptProxyProtocol' => true], false, ['192.0.2.2']],
            'quoted false' => [true, ['acceptProxyProtocol' => 'false'], false],
            'integer instead of boolean' => [true, ['acceptProxyProtocol' => 1], false],
            'empty list' => [true, ['proxyProtocolTrustedIPs' => []], false],
            'string instead of trusted list' => [true, ['proxyProtocolTrustedIPs' => '192.0.2.100'], false],
            'invalid member' => [true, ['proxyProtocolTrustedIPs' => ['192.0.2.100', 42]], false],
            'malformed' => [true, 'x', false],
        ] as $case => $fixture) {
            [$child, $network, $trusted] = $fixture;
            [$user, $a, $b] = $this->startHandoff('relay-' . crc32($case));
            if ($child) {
                $this->makeServer(1)->update(['parent_id' => $a->id]);
            }
            $settings = $a->protocol_settings;
            $settings['network_settings'] = $network;
            \Illuminate\Support\Facades\DB::table('v2_server')->where('id', $a->id)->update(['protocol_settings' => json_encode($settings)]);
            foreach ([95, 125] as $at) {
                $this->checkHandoff($user, $at, [
                    [$a, ['192.0.2.1'], [], ['192.0.2.1'], $fixture[3] ?? null],
                    [$b, ['198.51.100.2'], [], ['198.51.100.2']],
                ]);
            }
            $this->assertSame($trusted, isset($this->handoffBans($a)[$user->id]), $case);
        }
    }

    public function test_handoff_slot_of_a_connected_client_is_never_taken_over(): void
    {
        [$user, $a, $b] = $this->startHandoff('connected-slot');
        // The earlier client is gone, or this would be two devices.
        foreach ([65, 95, 125] as $at) {
            $this->checkHandoff($user, $at, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], [], ['198.51.100.2']]]);
        }
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'deny');
        // Once it is gone as well, the slot is free a minute after it was last seen.
        $this->checkHandoff($user, 155, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], []]]);
        $this->travelHandoff($user, 184.999);
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'deny');
        $this->travelHandoff($user, 185);
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'wait');
    }

    public function test_handoff_connected_newcomer_is_in_use_without_uplink(): void
    {
        // A legacy node is asked to drop the user, and its own uplink counts against the newcomer.
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->startLegacyConflict($legacy, $new, $user);
        $this->checkHandoff($user, 17, [[$new, ['198.51.100.2'], [], ['198.51.100.2']]]);
        $this->assertArrayHasKey($user->id, $this->handoffBans($legacy));
        $this->travelHandoff($user, 40);
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        $this->checkHandoff($user, 95, [[$new, ['198.51.100.2'], [], ['198.51.100.2']]]);
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
        $this->travelHandoff($user, 100);
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_bans_only_after_two_checks_in_a_row_with_new_uplink(): void
    {
        $used = fn (Server $a, Server $b, int $idle = 0) => [
            [$a, ['192.0.2.1'], ['192.0.2.1' => $idle]], [$b, ['198.51.100.2'], ['198.51.100.2' => 0]],
        ];
        foreach ([
            // Seconds of each check => idle time of the earlier IP, or null if it sent nothing.
            'twice' => [[65 => 0, 95 => 0], true],
            'same uplink' => [[65 => 0, 95 => 30000], false],
            'uplink in the same check' => [[65 => 0, 95 => 25500], false],
            'uplink since' => [[65 => 0, 95 => 25499], true],
            'outside the checks' => [[65 => 0, 90 => 0], false],
            'too close' => [[65 => 0, 69 => 0], false],
            'not in a row' => [[65 => 0, 95 => null, 125 => 0], false],
            'a new pair' => [[65 => 0, 125 => 0, 155 => 0], true],
            'before the settle time' => [[65 => 30000, 95 => 0], false],
        ] as $case => [$checks, $banned]) {
            [$user, $a, $b] = $this->startHandoff('twice-' . crc32($case));
            foreach ($checks as $at => $idle) {
                $answers = $used($a, $b, $idle ?? 0);
                $this->checkHandoff($user, (float) $at, $idle === null ? [[$a, ['192.0.2.1'], []], $answers[1]] : $answers);
            }
            $this->assertSame($banned, isset($this->handoffBans($a)[$user->id]), $case);
        }
    }

    public function test_handoff_check_reads_only_answers_that_arrived_together(): void
    {
        foreach ([[0, true], [4.5, true], [4.501, false]] as $index => [$gap, $together]) {
            [$user, $a, $b] = $this->startHandoff("together-{$index}");
            foreach ([65, 95] as $at) {
                $this->checkHandoff($user, $at, [[$a, ['192.0.2.1'], ['192.0.2.1']]]);
                $this->checkHandoff($user, $at + $gap, [[$b, ['198.51.100.2'], ['198.51.100.2']]]);
            }
            $this->assertSame($together, isset($this->handoffBans($a)[$user->id]), "{$gap} seconds apart");
        }
    }

    public function test_handoff_uplink_of_an_ip_that_is_not_open_is_ignored(): void
    {
        [$user, $a, $b] = $this->startHandoff('closed');
        foreach ([65, 95] as $at) {
            $this->checkHandoff($user, $at, [[$a, ['192.0.2.9'], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2']]]);
        }
        $this->assertSame([], $this->handoffBans($a));
    }

    public function test_handoff_forgets_activity_older_than_two_minutes(): void
    {
        [$user, $a, $b] = $this->startHandoff('activity');
        $active = fn () => array_keys($this->handoffState($user)['active']);
        $this->checkHandoff($user, 10, [
            [$a, ['192.0.2.1'], ['192.0.2.1' => 120001]], [$b, ['198.51.100.2'], ['198.51.100.2' => 0]],
        ]);
        $this->assertSame(['198.51.100.2'], $active());
        // Recorded by an earlier answer, and not active since.
        $this->checkHandoff($user, 130, [[$a, ['192.0.2.1'], ['192.0.2.1' => 120000]]]);
        $this->assertEqualsCanonicalizing(['192.0.2.1', '198.51.100.2'], $active());
        $this->checkHandoff($user, 130.001, [[$a, ['192.0.2.1'], []]]);
        $this->assertSame([], $active());
    }

    public function test_handoff_rejects_malformed_uplink(): void
    {
        [$user, $a] = $this->startHandoff('malformed');
        $id = $this->handoffState($user)['id'];
        foreach ([
            ['192.0.2.1'], [['ip' => '192.0.2.1']], [['idle_ms' => 0]], [['ip' => 'x', 'idle_ms' => 0]],
            [['ip' => '192.0.2.1', 'idle_ms' => -1]], [['ip' => '192.0.2.1', 'idle_ms' => 'x']], 'x', null,
        ] as $active) {
            $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => [[
                'id' => $id, 'user_id' => $user->id, 'sequence' => 2, 'ips' => ['192.0.2.1'], 'active' => $active, 'live' => [],
            ]]])->assertStatus(422);
        }
        foreach ([null, 'x', ['x'], [['192.0.2.1']], [1]] as $live) {
            $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => [[
                'id' => $id, 'user_id' => $user->id, 'sequence' => 2, 'ips' => ['192.0.2.1'], 'active' => [], 'live' => $live,
            ]]])->assertStatus(422);
        }
    }

    public function test_handoff_malformed_answer_does_not_lose_the_others(): void
    {
        [$user, $a, $b] = $this->startHandoff('batch');
        $other = $this->makeUser('batch-other@example.com');
        foreach ([[$a, '192.0.2'], [$b, '198.51.100']] as [$node, $network]) {
            $this->postJson('/api/v2/server/report', $this->auth($node) + [
                'alive' => [$user->id => ["{$network}." . ($node === $a ? 1 : 2)], $other->id => ["{$network}.7"]],
                'device_sequence' => 50, 'device_full_snapshot' => true,
            ])->assertOk();
        }
        $answer = fn (User $of, int $sequence, array $change = []) => $change + [
            'id' => $this->handoffState($of)['id'], 'user_id' => $of->id, 'sequence' => $sequence, 'ips' => [], 'active' => [], 'live' => [],
        ];
        $send = fn (array ...$answers) => $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => $answers]);
        $seen = fn (User $of) => $this->handoffState($of)['answered'][$a->id] ?? null;
        $ips = fn (int $count) => array_map(fn ($i) => '10.' . intdiv($i, 65536) . '.' . (intdiv($i, 256) % 256) . '.' . ($i % 256), range(0, $count - 1));
        $sequence = 1000;
        foreach ([
            ['ips' => (object) []], ['ips' => (object) ['192.0.2.1']], ['live' => (object) []],
            ['active' => (object) []], ['proxy_live' => (object) []],
            ['ips' => $ips(4097)], ['ips' => ['x']], ['ips' => null], ['ips' => ['a' => '192.0.2.1']],
            ['live' => ['x']], ['live' => $ips(4097)], ['live' => ['a' => '192.0.2.1']], ['active' => ['192.0.2.1']],
            ['active' => [['ip' => '192.0.2.1']]], ['id' => 'x'], ['id' => ['x']], ['user_id' => 0], ['user_id' => 'x'], ['sequence' => 0], ['sequence' => 'x'],
        ] as $index => $malformed) {
            foreach ([false, true] as $first) {
                $this->travel(1)->seconds();
                $bad = $answer($user, ++$sequence, $malformed);
                $good = $answer($other, $sequence, ['ips' => ['192.0.2.7']]);
                $send(...($first ? [$bad, $good] : [$good, $bad]))->assertOk();
                $this->assertSame(now()->getTimestampMs(), $seen($other), "case {$index}");
                $this->assertNotSame(now()->getTimestampMs(), $seen($user), "case {$index}");
            }
        }
        $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + [
            'user_id' => $user->id, 'ip' => '192.0.2.1', 'local_ips' => (object) [],
        ])->assertStatus(422);
        $send($answer($user, ++$sequence, ['ips' => (object) []]))->assertStatus(422);
        $this->assertSame(['192.0.2.1'], app(DeviceBanService::class)->getAdmissionSources($user->id)[$a->id]);
        // A whole request that makes no sense is still rejected.
        $send($answer($user, ++$sequence, ['ips' => 'x']))->assertStatus(422);
        $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => ['x', null, 1]])->assertStatus(422);
        foreach ([[], 'x', null, (object) [$answer($other, ++$sequence)], array_fill(0, 129, $answer($other, ++$sequence))] as $answers) {
            $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => now()->getTimestampMs(), 'answers' => $answers])->assertStatus(422);
        }
        foreach ([null, -1, 'x', [1]] as $error) {
            $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => $error, 'sampled_ms' => 1, 'answers' => [$answer($other, ++$sequence)]])->assertStatus(422);
        }
        foreach ([null, 0, -1, 'x', [1]] as $sampled) {
            $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['sampled_error_ms' => 0, 'sampled_ms' => $sampled, 'answers' => [$answer($other, ++$sequence)]])->assertStatus(422);
        }
        // An element that is not an object is left out as well.
        $this->travel(1)->seconds();
        $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + [
            'sampled_ms' => now()->getTimestampMs(), 'sampled_error_ms' => 0,
            'answers' => ['x', $answer($other, ++$sequence, ['ips' => ['192.0.2.7']])],
        ])->assertOk();
        $this->assertSame(now()->getTimestampMs(), $seen($other));
    }

    public function test_handoff_supports_accounts_with_many_ips(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 5000]);
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->freezeTime();
        $ips = fn (int $count, int $net) => array_map(fn ($i) => "10.{$net}." . intdiv($i, 256) . '.' . ($i % 256), range(0, $count - 1));
        $this->reportHandoffIPs($a, $user, $ips(4096, 1), 1);
        $this->admitHandoff($b, $user, '10.9.9.9', $ips(4096, 2))->assertJsonPath('decision', 'deny');
        $this->postJson('/api/v2/server/device-handoff', $this->auth($b) + [
            'user_id' => $user->id, 'ip' => '10.9.9.9', 'local_ips' => $ips(4097, 2),
        ])->assertStatus(422);

        $user->update(['device_limit' => 300]);
        $this->reportHandoffIPs($b, $user, $ips(300, 3), 1);
        $this->reportHandoffIPs($a, $user, $ips(300, 4), 2);
        $live = $ips(300, 4);
        $this->checkHandoff($user, 95, [[$a, $live, array_fill_keys($live, 0), $live], [$b, $ips(300, 3), [], $ips(300, 3)]]);
        $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_new_candidate_restarts_the_evidence(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $both = [[$a, ['192.0.2.1'], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2']]];
        $this->checkHandoff($user, 65, $both);
        $this->admitHandoff($b, $user, '198.51.100.2', ['198.51.100.2']);
        $this->assertSame([], $this->handoffState($user)['checks']);
        $this->checkHandoff($user, 30, $both);
        $this->assertSame([], $this->handoffState($user)['checks']);
        $this->assertSame([], $this->handoffBans($a));
    }

    public function test_handoff_returning_device_takes_over_a_slot_that_went_idle(): void
    {
        [$user, $a, $b] = $this->startHandoff('return');
        $c = $this->makeServer(1);
        $this->enableHandoff($c);
        $check = fn (float $at, array $active = []) => $this->checkHandoff($user, $at, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], $active]]);
        $ask = fn (Server $node, string $ip, array $local = []) => $this->admitHandoff($node, $user, $ip, $local)->json('decision');
        $check(35, ['198.51.100.2']);
        $check(65);
        $this->travelHandoff($user, 94.999);
        $this->assertSame('deny', $ask($a, '192.0.2.1', ['192.0.2.1']));
        $this->travelHandoff($user, 95);
        // Only an IP that is already open; another one would be a third device.
        $this->assertSame('deny', $ask($c, '203.0.113.3'));
        $this->assertSame('wait', $ask($a, '192.0.2.1', ['192.0.2.1']));
        $this->travel(2)->seconds();
        $this->assertSame('allow', $ask($a, '192.0.2.1', ['192.0.2.1']));

        // It is the newcomer now, and the other IP can take the slot back the same way.
        $this->assertSame('deny', $ask($b, '198.51.100.2', ['198.51.100.2']));
        $this->assertSame([], $this->handoffBans($a));
        $this->checkHandoff($user, 5, [[$a, ['192.0.2.1'], ['192.0.2.1']], [$b, ['198.51.100.2'], []]]);
        $this->checkHandoff($user, 60, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], []]]);
        $this->assertSame('deny', $ask($b, '198.51.100.2', ['198.51.100.2']));
        $this->travelHandoff($user, 65);
        $this->assertSame('wait', $ask($b, '198.51.100.2', ['198.51.100.2']));
    }

    public function test_handoff_slot_is_not_taken_over_without_proof_that_it_is_idle(): void
    {
        foreach ([
            'idle' => 'wait', 'never active' => 'wait', 'recently allowed' => 'deny', 'no answer' => 'deny', 'stale answer' => 'deny',
            'one node silent' => 'deny', 'active on one node' => 'deny', 'second address active' => 'deny',
            'second address on a silent node' => 'deny', 'also on a legacy node' => 'deny', 'not reported' => 'deny',
        ] as $case => $expected) {
            [$user, $a, $b] = $this->startHandoff('takeover-' . crc32($case));
            [$c, $legacy] = [$this->makeServer(1), $this->makeServer(1)];
            $open = ['198.51.100.2'];
            if (str_starts_with($case, 'second address')) {
                $this->admitHandoff($b, $user, '2001:db8::2', $open)->assertJsonPath('decision', 'allow');
                $this->reportHandoffIPs($b, $user, $open = ['198.51.100.2', '2001:db8::2'], 2);
            }
            if (in_array($case, ['one node silent', 'active on one node', 'second address on a silent node'], true)) {
                $this->enableHandoff($c);
                $this->reportHandoffIPs($c, $user, [end($open)], 1);
            }
            $active = match ($case) {
                'never active' => [], 'second address active' => ['2001:db8::2' => 30000], default => ['198.51.100.2' => 80000],
            };
            $at = $case === 'recently allowed' ? 50 : 100;
            if ($case === 'active on one node') {
                $this->checkHandoff($user, $at, [[$c, $open, $open]]);
            }
            if ($case !== 'no answer') {
                $this->checkHandoff($user, $case === 'stale answer' ? $at - 46 : $at, [[$a, ['192.0.2.1'], []], [$b, $open, $active]]);
            }
            if ($case === 'also on a legacy node') {
                // Reported before the conflict, so the recheck leaves it to the review.
                $state = $this->handoffState($user);
                $state['origin'][$legacy->id] = ['198.51.100.2'];
                Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
                $this->reportHandoffIPs($legacy, $user, $open, 1);
            } elseif ($case === 'not reported') {
                // Not open any more, so it is a third device rather than a return.
                $this->reportHandoffIPs($c, $user, ['192.0.2.9'], 1);
                $this->reportHandoffIPs($a, $user, [], 99999);
            }
            $this->travelHandoff($user, $at);
            $this->assertSame($expected, $this->admitHandoff($a, $user, '192.0.2.1')->json('decision'), $case);
        }
    }

    public function test_handoff_idle_slot_still_pairs_the_devices_second_address(): void
    {
        [$user, $a, $b] = $this->startHandoff('idle-pair');
        $this->checkHandoff($user, 100, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], []]]);
        $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
    }

    public function test_handoff_slot_whose_records_were_lost_is_not_idle(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1', '192.0.2.9'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->travel(2)->seconds();
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->checkHandoff($user, 100, [[$a, ['192.0.2.1', '192.0.2.9'], []], [$b, ['198.51.100.2'], []]]);
        Redis::hdel("user_devices:{$user->id}", "{$b->id}:198.51.100.2");
        // It is online, so it may connect, but it does not become the newcomer.
        $this->admitHandoff($b, $user, '192.0.2.1', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
        $this->assertSame('198.51.100.2', $this->handoffState($user)['candidate']['ip']);
    }

    public function test_handoff_takeover_keeps_what_is_known_about_legacy_nodes(): void
    {
        [$user, $a, $b] = $this->startHandoff('takeover-legacy');
        $this->checkHandoff($user, 100, [[$a, ['192.0.2.1'], []], [$b, ['198.51.100.2'], []]]);
        $state = $this->handoffState($user);
        $state['origin'] = [99 => ['192.0.2.1']] + $state['origin'];
        $state['disconnects'] = [99 => ['until' => 1, 'tries' => 2]];
        Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'wait');
        $after = $this->handoffState($user);
        $this->assertNotSame($state['id'], $after['id']);
        $this->assertEquals(array_intersect_key($state, ['origin' => 1, 'disconnects' => 1, 'conflict_at' => 1]),
            array_intersect_key($after, ['origin' => 1, 'disconnects' => 1, 'conflict_at' => 1]));
    }

    public function test_handoff_keeps_reviewing_without_banning_a_lingering_idle_connection(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        for ($sequence = 2; $sequence < 22; $sequence++) {
            $check = $this->handoffCheck($a);
            $this->assertGreaterThan(0, $check['next_ms']);
            $this->answerHandoff($a, $user, $check['id'], $sequence, ['192.0.2.1'], []);
            $this->answerHandoff($b, $user, $check['id'], $sequence, ['198.51.100.2'], ['198.51.100.2']);
            $this->travel(10)->seconds();
        }
        $this->assertSame([], $this->handoffBans($a));
    }

    public function test_handoff_completed_move_does_not_block_the_next_one(): void
    {
        foreach ([
            // The replaced IP is gone, reported by its node or aged out.
            'gone' => ['wait', 'allow'], 'aged' => ['wait', 'allow'],
            'online' => ['deny', 'deny'], 'not-connected' => ['deny', 'deny'],
            // A legacy node whose records were lost has not reported the IP gone.
            'lost' => ['deny', 'deny'],
        ] as $case => $expected) {
            $user = $this->makeUser("next-move-{$case}@example.com");
            [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff(...($case === 'lost' ? [$b, $c] : [$a, $b, $c]));
            $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
            if ($case !== 'not-connected') {
                $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
            }
            if (in_array($case, ['gone', 'not-connected'], true)) {
                $this->reportHandoffIPs($a, $user, [], 2);
            } elseif ($case === 'aged') {
                Redis::hset("user_devices:{$user->id}", "{$a->id}:192.0.2.1", time() - 301);
            } elseif ($case === 'lost') {
                $this->loseHandoffRecords($a);
            }
            // No node answers a check in between.
            $conflict = $this->handoffState($user)['id'];
            $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', $expected[0]);
            // An unfinished move keeps its state. A finished one leaves nothing behind.
            $this->assertSame($expected[0] === 'deny', $this->handoffState($user)['id'] === $conflict, $case);
            $this->assertSame($expected[0] === 'deny', is_numeric(Redis::zscore("device:handoff:node:{$a->id}", $user->id)), $case);
            $this->travel(2)->seconds();
            $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', $expected[1]);
            $this->assertSame([], $this->handoffBans($c), $case);
        }
    }

    public function test_handoff_admits_the_new_ip_on_every_handoff_node(): void
    {
        $user = $this->makeUser();
        [$a, $b, $c, $d] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c, $d);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $ask = fn (Server $node, string $ip = '198.51.100.2') => $this->admitHandoff($node, $user, $ip)->json('decision');

        // Nodes asked together share one wait.
        $this->assertSame('wait', $ask($b));
        $this->travel(1)->seconds();
        $this->admitHandoff($c, $user, '198.51.100.2')->assertExactJson(['decision' => 'wait', 'remaining_ms' => 1000]);
        // Both nodes answer checks while the connections are being opened.
        $this->assertNotNull($this->handoffCheck($b));
        $this->assertNotNull($this->handoffCheck($c));
        $this->travel(1)->seconds();
        $this->assertSame(['allow', 'allow'], [$ask($b), $ask($c)]);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->reportHandoffIPs($c, $user, ['198.51.100.2'], 1);

        // Only the IP that holds the slot; the earlier IP and a third one stay out.
        $this->travel(20)->seconds();
        $this->assertSame('allow', $ask($d));
        foreach ([$a, $b, $d] as $node) {
            $this->assertSame(['deny', 'deny'], [$ask($node, '192.0.2.1'), $ask($node, '203.0.113.3')]);
        }

        // The IP keeps its slot when the node it was first admitted on closes.
        $this->reportHandoffIPs($b, $user, [], 2);
        $this->travel(40)->seconds();
        $this->reportHandoffIPs($c, $user, ['198.51.100.2'], 2);
        $this->assertSame(['deny', 'allow'], [$ask($a, '192.0.2.1'), $ask($d)]);

        // The conflict ends with the earlier IP, whichever node answers.
        $this->reportHandoffIPs($a, $user, [], 2);
        $this->answerHandoff($c, $user, $this->handoffState($user)['id'], 3, ['198.51.100.2'], ['198.51.100.2']);
        foreach ([$a, $b, $c, $d] as $node) {
            $this->assertNull($this->handoffCheck($node));
        }
        $this->assertSame([], $this->handoffBans($a));
    }

    public function test_handoff_next_move_can_start_after_one_that_ended_on_another_node(): void
    {
        $user = $this->makeUser();
        [$a, $b, $c, $d] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c, $d);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->travel(2)->seconds();
        $this->admitHandoff($c, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($c, $user, ['198.51.100.2'], 1);
        $this->reportHandoffIPs($a, $user, [], 2);
        $this->admitHandoff($d, $user, '203.0.113.3')->assertJsonPath('decision', 'wait');
    }

    public function test_handoff_new_ip_on_another_node_does_not_carry_further_ips(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1', '192.0.2.9'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->travel(2)->seconds();
        $this->admitHandoff($c, $user, '198.51.100.2', ['203.0.113.3'])->assertExactJson(['decision' => 'deny']);
        $this->admitHandoff($c, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
    }

    public function test_handoff_bans_sharing_by_an_ip_used_on_several_nodes(): void
    {
        foreach (['b', 'c'] as $active) {
            $user = $this->makeUser("several-{$active}@example.com");
            [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c);
            $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($c, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
            $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
            $this->reportHandoffIPs($c, $user, ['198.51.100.2'], 1);
            $used = [[$b, ['198.51.100.2'], $active === 'b' ? ['198.51.100.2'] : []], [$c, ['198.51.100.2'], $active === 'c' ? ['198.51.100.2'] : []]];
            $this->checkHandoff($user, 65, [...$used, [$a, ['192.0.2.1'], ['192.0.2.1']]]);
            $this->checkHandoff($user, 95, $used);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            $this->answerHandoff($a, $user, $this->handoffState($user)['id'], 99999, ['192.0.2.1'], ['192.0.2.1']);
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), $active);
        }
    }

    public function test_handoff_admits_both_address_families_of_the_new_network(): void
    {
        foreach ([['198.51.100.2', '2001:db8::2', ['192.0.2.1']], ['2001:db8::2', '198.51.100.2', ['192.0.2.1', '2001:db8:a::1']]] as $index => [$first, $second, $old]) {
            $user = $this->makeUser("families-{$index}@example.com");
            [$a, $b, $c, $d] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c, $d);
            $this->reportHandoffIPs($a, $user, $old, 1);
            $ask = fn (Server $node, string $ip, array $local = []) => $this->admitHandoff($node, $user, $ip, $local)->json('decision');

            // Both share one wait, on either node.
            $this->assertSame('wait', $ask($b, $first));
            $this->travel(1)->seconds();
            $this->admitHandoff($c, $user, $second)->assertExactJson(['decision' => 'wait', 'remaining_ms' => 1000]);
            $this->travel(1)->seconds();
            $this->assertSame(['allow', 'allow', 'allow'], [$ask($b, $first), $ask($c, $second), $ask($b, $second, [$first])]);
            $this->admitHandoff($b, $user, $first)->assertJsonPath('companion_ip', $second);
            $this->admitHandoff($c, $user, $second)->assertJsonPath('companion_ip', $first);
            $this->reportHandoffIPs($b, $user, [$first, $second], 1);
            $this->reportHandoffIPs($c, $user, [$second], 1);

            // One address per family; the earlier device and others stay out.
            $this->assertSame(['deny', 'deny'], [$ask($c, '203.0.113.9'), $ask($c, '2001:db8:c::9')]);
            foreach ($old as $ip) {
                $this->assertSame('deny', $ask($a, $ip, array_values(array_diff($old, [$ip]))));
            }
            // Either address keeps the slot.
            $this->reportHandoffIPs($b, $user, [], 2);
            $this->travel(40)->seconds();
            $this->reportHandoffIPs($c, $user, [$second], 2);
            $this->assertSame('allow', $ask($b, $first));
            if ($index === 1) {
                // Not in the first case: an IPv4 and an IPv6 address are one
                // device, so with $first closed the count fits the limit again.
                $this->assertSame('deny', $ask($d, '203.0.113.9'));
                $this->assertSame('deny', $ask($a, $old[0], [$old[1]]));
            }

            $this->reportHandoffIPs($a, $user, [], 2);
            $this->answerHandoff($c, $user, $this->handoffState($user)['id'], 3, [$second], [$second]);
            $this->assertNull($this->handoffCheck($b));
            $this->assertSame([], $this->handoffBans($a));
        }
    }

    public function test_handoff_does_not_admit_the_earlier_devices_other_address(): void
    {
        foreach (['reported elsewhere', 'asked where it lives'] as $case) {
            $user = $this->makeUser(str_replace(' ', '-', $case) . '@example.com');
            [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c);
            $this->reportHandoffIPs($a, $user, $case === 'reported elsewhere' ? ['192.0.2.1', '2001:db8:a::1'] : ['192.0.2.1'], 1);
            $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'wait');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
            $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
            match ($case) {
                'reported elsewhere' => $this->admitHandoff($c, $user, '2001:db8:a::1')->assertJsonPath('decision', 'deny'),
                'asked where it lives' => $this->admitHandoff($a, $user, '2001:db8:a::1', ['192.0.2.1'])->assertJsonPath('decision', 'deny'),
            };
            // Nothing was recorded for a refused address: the newcomer's own still fits.
            $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
            $this->assertSame([], $this->handoffBans($a));
        }
    }

    public function test_handoff_address_that_raises_the_count_is_not_paired(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->travel(2)->seconds();
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        // The earlier device used two IPv6 addresses before they were reported.
        $this->reportHandoffIPs($a, $user, ['192.0.2.1', '2001:db8:a::1', '2001:db8:a::2'], 2);
        $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2'])->assertJsonPath('decision', 'deny');
    }

    public function test_handoff_bans_sharing_by_a_device_that_only_uses_its_second_address(): void
    {
        foreach (['handoff', 'legacy'] as $kind) {
            $user = $this->makeUser("second-address-{$kind}@example.com");
            [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff(...($kind === 'legacy' ? [$b] : [$a, $b]));
            $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
            $this->reportHandoffIPs($b, $user, ['198.51.100.2', '2001:db8::2'], 1);
            $answer = fn (int $sequence) => $this->answerHandoff($b, $user, $this->handoffState($user)['id'], $sequence, ['198.51.100.2', '2001:db8::2'], ['2001:db8::2']);
            $answer(2);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            if ($kind === 'handoff') {
                foreach ([65, 95] as $at) {
                    $this->checkHandoff($user, $at, [
                        [$b, ['198.51.100.2', '2001:db8::2'], ['2001:db8::2']], [$a, ['192.0.2.1'], ['192.0.2.1']],
                    ]);
                }
            } else {
                $this->travel(40)->seconds();
                $this->reportHandoffTraffic($a, $user, 100, 100);
                $this->travel(60)->seconds();
                $answer(3);
                $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
                $this->reportHandoffTraffic($a, $user, 100, 100);
            }
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), $kind);
        }
    }

    public function test_handoff_evidence_counts_the_new_device_only_while_it_is_active_and_online(): void
    {
        foreach (['idle', 'closed'] as $case) {
            $user = $this->makeUser("evidence-{$case}@example.com");
            [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($a, $user, ['192.0.2.1', '2001:db8:a::1'], 1);
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
            $online = $case === 'idle' ? ['198.51.100.2', '2001:db8::2'] : ['2001:db8::2'];
            $this->reportHandoffIPs($b, $user, $online, 1);
            foreach ([65, 95] as $at) {
                $this->checkHandoff($user, $at, [
                    [$b, $online, $case === 'idle' ? [] : $online],
                    [$a, ['192.0.2.1', '2001:db8:a::1'], ['192.0.2.1']],
                ]);
            }
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $case);
        }
    }

    public function test_handoff_second_address_follows_the_rules_of_the_first(): void
    {
        $start = function (string $case, int $limit, array $old): array {
            $user = $this->makeUser("pair-{$case}@example.com");
            $user->update(['device_limit' => $limit]);
            [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c);
            $this->reportHandoffIPs($a, $user, $old, 1);
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->travel(2)->seconds();
            $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
            return [$user, $a, $b, $c];
        };

        // A completed move that only left the second address open.
        [$user, $a, $b, $c] = $start('complete', 1, ['192.0.2.1']);
        $this->reportHandoffIPs($b, $user, ['2001:db8::2'], 1);
        $this->reportHandoffIPs($a, $user, [], 2);
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'allow');

        // An admitted second address counts before its first report.
        [$user, $a, $b, $c] = $start('flight', 1, ['192.0.2.1']);
        $this->reportHandoffIPs($a, $user, [], 2);
        $this->admitHandoff($c, $user, '2001:db8:c::3')->assertJsonPath('decision', 'deny');

        // A completed move does not make the second address wait again.
        [$user, $a, $b] = $start('wait', 2, ['192.0.2.1', '192.0.2.9']);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2', '2001:db8::2'], 1);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 2);
        $this->admitHandoff($b, $user, '2001:db8::2', ['198.51.100.2', '203.0.113.3'])->assertJsonPath('decision', 'allow');
    }

    public function test_handoff_pairs_only_one_address_of_the_other_family_that_adds_no_device(): void
    {
        // The conflict is between IPv6 addresses, so a second IPv4 address would not raise the count.
        $user = $this->makeUser('pair-family@example.com');
        [$a, $b, $c, $d] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c, $d);
        $this->reportHandoffIPs($a, $user, ['2001:db8:a::1'], 1);
        $this->reportHandoffIPs($b, $user, ['2001:db8:b::1'], 1);
        $this->admitHandoff($c, $user, '198.51.100.2')->assertJsonPath('decision', 'wait');
        $this->travel(2)->seconds();
        $this->admitHandoff($c, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $this->admitHandoff($d, $user, '203.0.113.3')->assertJsonPath('decision', 'deny');

        // A candidate that needed no slot does not let its second address take one without a wait.
        $user = $this->makeUser('pair-raise@example.com');
        $user->update(['device_limit' => 2]);
        $this->reportHandoffIPs($a, $user, ['2001:db8:a::1', '2001:db8:a::2'], 2);
        $this->reportHandoffIPs($b, $user, ['2001:db8:b::1'], 2);
        $this->reportHandoffIPs($b, $user, [], 3);
        $this->admitHandoff($c, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $this->admitHandoff($d, $user, '2001:db8::2')->assertJsonPath('decision', 'deny');
    }

    public function test_handoff_completed_move_does_not_make_its_own_ip_wait_again(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1', '192.0.2.9'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2');
        $this->travel(2)->seconds();
        $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 2);
        $this->admitHandoff($b, $user, '198.51.100.2', ['198.51.100.2', '203.0.113.3'])->assertJsonPath('decision', 'allow');
    }

    public function test_handoff_keeps_tracking_a_legacy_node_whose_records_were_lost(): void
    {
        foreach (['denied', 'admitted', 'reported'] as $path) {
            $user = $this->makeUser("tracked-{$path}@example.com");
            [$legacy, $new, $third, $fourth] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->startLegacyConflict($legacy, $new, $user);
            $this->enableHandoff($third, $fourth);
            if ($path === 'denied') {
                $this->reportHandoffIPs($third, $user, ['203.0.113.3'], 1);
            }
            $this->loseHandoffRecords($legacy);
            $this->travel(3)->seconds();
            match ($path) {
                'denied' => $this->admitHandoff($fourth, $user, '203.0.113.4')->assertJsonPath('decision', 'deny'),
                'admitted' => $this->admitHandoff($new, $user, '198.51.100.2', ['198.51.100.2'])->assertJsonPath('decision', 'allow'),
                'reported' => $this->reportHandoffIPs($third, $user, ['203.0.113.3'], 1),
            };

            // The leftover connection is reported again, then really disappears.
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 2);
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $path);
            $this->reportHandoffIPs($legacy, $user, [], 3);
            $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 4);
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), $path);
        }
    }

    public function test_handoff_lost_legacy_records_are_forgotten_after_the_residual_time(): void
    {
        $user = $this->makeUser();
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->startLegacyConflict($legacy, $new, $user);
        $this->loseHandoffRecords($legacy);
        $this->ageHandoffConflict($user, 1200);
        $this->admitHandoff($new, $user, '198.51.100.2', ['198.51.100.2'])->assertJsonPath('decision', 'allow');
        $this->assertArrayNotHasKey($legacy->id, $this->handoffState($user)['sources']);
        $this->reportHandoffIPs($legacy, $user, ['192.0.2.1'], 2);
        $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    private int $checkSequence = 10000;

    /** Time counted from the start of the conflict or, after a new candidate, of its move. */
    public function test_handoff_an_ip_that_never_connects_does_not_start_the_checks_over(): void
    {
        foreach (['live', 'uplink'] as $kind) {
            $this->travelBack();
            $user = $this->makeUser("never-{$kind}@example.com");
            [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b);
            $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
            $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
            $before = $this->handoffState($user);
            $answers = [];
            foreach ([[$a, '192.0.2.1'], [$b, '198.51.100.2']] as [$node, $ip]) {
                $answers[] = [$node, [$ip], $kind === 'live' ? [] : [$ip], $kind === 'live' ? [$ip] : []];
            }
            // An IPv6 address does not raise the count, so it is not refused.
            foreach ([['2001:db8::9', 5], ['2001:db8::8', 40], ['2001:db8::9', 75]] as [$ip, $at]) {
                $this->travelHandoff($user, $at);
                $this->assertNotSame('deny', $this->admitHandoff($b, $user, $ip, ['198.51.100.2'])->json('decision'));
                $state = $this->handoffState($user);
                $this->assertSame($ip, $state['candidate']['ip']);
                $this->assertSame([$before['id'], $before['started_at']], [$state['id'], $state['started_at']]);
                $this->assertTrue($this->handoffCheck($a)['asked']);
                if ($at === 40) {
                    $this->checkHandoff($user, 65, $answers);
                    $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
                }
            }
            $this->checkHandoff($user, 95, $answers);
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), $kind);
        }
    }

    public function test_handoff_a_reported_ip_that_asks_starts_the_checks_over(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $before = $this->handoffState($user);
        $this->travelHandoff($user, 80);
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1']);
        $this->assertNotSame($before['id'], $this->handoffState($user)['id']);
    }

    public function test_handoff_second_move_that_no_node_asked_about_gets_the_same_time(): void
    {
        foreach (['report', 'answer', 'same node, limit 2'] as $case) {
            $this->travelBack();
            [$user, $a, $b] = $this->startHandoff('unasked-' . crc32($case));
            $c = str_contains($case, 'same node') ? $b : $this->makeServer(1);
            $this->enableHandoff($c);
            $ips = ['198.51.100.2'];
            if ($c === $b) {
                $user->update(['device_limit' => 2]);
                $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1']);
                $this->reportHandoffIPs($a, $user, ['192.0.2.1', '192.0.2.9'], 2);
                $ips[] = '203.0.113.3';
            }
            $before = $this->handoffState($user);
            $this->travelHandoff($user, 80);
            if ($case === 'answer') {
                // The report was saved while another request held the lock.
                $lock = Cache::store('redis')->lock("device:handoff:lock:{$user->id}", 10);
                $this->assertTrue($lock->acquire());
                $this->reportHandoffIPs($c, $user, ['203.0.113.3'], 1);
                $lock->release();
                $this->assertSame($before['id'], $this->handoffState($user)['id']);
                $this->checkHandoff($user, 81, [[$b, ['198.51.100.2'], [], ['198.51.100.2']]]);
            } else {
                $this->reportHandoffIPs($c, $user, $c === $b ? $ips : ['203.0.113.3'], 9);
            }
            $after = $this->handoffState($user);
            $this->assertNotSame($before['id'], $after['id'], $case);
            $kept = ['conflict_at' => 1, 'origin' => 1, 'candidate' => 1, 'limit' => 1];
            $this->assertEquals(array_intersect_key($before, $kept), array_intersect_key($after, $kept));
            $this->assertArrayHasKey($c->id, $after['sources']);
            $this->assertTrue($this->handoffCheck($c)['asked']);
            // Another report of it changes nothing.
            $this->checkHandoff($user, 1, [[$b, $ips, [], $ips]]);
            $this->assertSame($after['id'], $this->handoffState($user)['id']);

            // Everything that can be seen of the networks it left, until they close.
            $open = $c === $b ? [[$a, ['192.0.2.1', '192.0.2.9']], [$b, $ips]]
                : [[$a, ['192.0.2.1']], [$b, $ips], [$c, ['203.0.113.3']]];
            $answers = array_map(static fn (array $node) => [...$node, [], $node[1]], $open);
            foreach ([15, 45, 65] as $at) {
                $this->checkHandoff($user, $at, $answers);
                $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), "{$case} {$at}");
            }
            // Still connected after that time, they are other devices.
            $this->checkHandoff($user, 95, $answers);
            $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id), $case);
        }
    }

    public function test_handoff_restarts_for_a_new_ipv4_address_after_earlier_ipv6_addresses_left(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c);
        $this->reportHandoffIPs($a, $user, ['2001:db8::1'], 1);
        $this->reportHandoffIPs($b, $user, ['2001:db8::2'], 1);
        $this->reportHandoffIPs($c, $user, ['2001:db8::3'], 1);
        $before = $this->handoffState($user);

        $this->travelHandoff($user, 70);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 2);
        $this->reportHandoffIPs($b, $user, ['192.0.2.2'], 2);
        $this->reportHandoffIPs($c, $user, [], 2);
        $this->travelHandoff($user, 90);
        $this->reportHandoffIPs($c, $user, ['192.0.2.3'], 3);

        $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampMs($before['started_at'] + 95000));
        foreach ([[$a, '192.0.2.1'], [$b, '192.0.2.2'], [$c, '192.0.2.3']] as [$node, $ip]) {
            $this->answerHandoff($node, $user, $before['id'], ++$this->checkSequence, [$ip], [], [$ip]);
        }
        $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
        $this->assertNotSame($before['id'], $this->handoffState($user)['id']);

        // Three clients still connected at the new deadline do exceed the limit.
        $this->checkHandoff($user, 95, [
            [$a, ['192.0.2.1'], [], ['192.0.2.1']],
            [$b, ['192.0.2.2'], [], ['192.0.2.2']],
            [$c, ['192.0.2.3'], [], ['192.0.2.3']],
        ]);
        $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_restart_by_an_answer_wakes_the_nodes_and_keeps_the_candidates(): void
    {
        $pushes = $this->capturePushes();
        $user = $this->makeUser();
        [$a, $b, $c, $d] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c, $d);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        // Has not connected yet.
        $this->admitHandoff($d, $user, '2001:db8::9');
        $before = $this->handoffState($user);
        $this->travel(10)->seconds();
        Redis::hset("user_devices:{$user->id}", "{$c->id}:203.0.113.3", time());
        Cache::put("node_ws_alive:{$c->id}", true, 60);
        $this->answerHandoff($a, $user, $before['id'], 50, ['192.0.2.1'], []);
        $after = $this->handoffState($user);
        $this->assertNotSame($before['id'], $after['id']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id, $d->id], array_keys($after['sources']));
        $reviewed = array_filter(iterator_to_array($pushes), static fn ($push) => ($push['data']['device_review'] ?? false) === true);
        $this->assertContains($c->id, array_column($reviewed, 'node_id'));
    }

    public function test_handoff_second_move_after_the_first_network_is_gone_starts_the_checks_over(): void
    {
        [$user, $a, $b] = $this->startHandoff('gone');
        $c = $this->makeServer(1);
        $this->enableHandoff($c);
        $before = $this->handoffState($user);
        $this->travelHandoff($user, 80);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 99);
        $this->reportHandoffIPs($b, $user, [], 99);
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'wait');
        $after = $this->handoffState($user);
        $this->assertNotSame($before['id'], $after['id']);
        $this->assertSame(now()->getTimestampMs(), $after['conflict_at']);
        // A finished conflict leaves nothing behind.
        $this->assertSame(['192.0.2.1', '203.0.113.3'], $after['known']);
    }

    public function test_handoff_restarts_once_for_what_a_request_already_shows(): void
    {
        foreach (['reported', 'seen before', 'second address', 'newcomer'] as $case) {
            $this->travelBack();
            $user = $this->makeUser('once-' . crc32($case) . '@example.com');
            [$a, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
            $this->freezeTime();
            $this->enableHandoff($a, $b, $c);
            $own = $case === 'second address' ? ['192.0.2.1', '2001:db8::1'] : ['192.0.2.1'];
            $this->reportHandoffIPs($a, $user, $own, 1);
            $this->reportHandoffIPs($b, $user, $case === 'second address' ? ['2001:db8::2'] : ['198.51.100.2'], 1);
            $state = $this->handoffState($user);
            if ($case === 'reported') {
                // Not noticed before the request.
                Redis::hset("user_devices:{$user->id}", "{$c->id}:203.0.113.3", time());
                $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1']);
            } elseif ($case === 'seen before') {
                $state['known'][] = '203.0.113.3';
                Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
                $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1']);
            } elseif ($case === 'newcomer') {
                array_push($state['known'], '2001:db8::e', '2001:db8::f');
                Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
                $this->admitHandoff($c, $user, '2001:db8::9')->assertJsonPath('decision', 'wait');
            } else {
                $state['known'][] = '203.0.113.9';
                Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
                $this->admitHandoff($b, $user, '2001:db8::2', ['2001:db8::2']);
                $this->admitHandoff($b, $user, '198.51.100.2', ['2001:db8::2'])->assertJsonPath('decision', 'wait');
                $this->assertSame('198.51.100.2', $this->handoffState($user)['candidate']['also']);
            }
            $id = $this->handoffState($user)['id'];
            $this->assertSame($case === 'newcomer', $state['id'] === $id);
            $this->travel(5)->seconds();
            $this->answerHandoff($a, $user, $id, 50, $own, []);
            $this->assertSame($id, $this->handoffState($user)['id'], $case);
            match ($case) {
                'second address' => $this->reportHandoffIPs($b, $user, ['2001:db8::2', '198.51.100.2'], 9),
                'newcomer' => $this->reportHandoffIPs($c, $user, ['2001:db8::9'], 9),
                default => $this->reportHandoffIPs($c, $user, ['203.0.113.3'], 9),
            };
            $this->assertSame($id, $this->handoffState($user)['id'], $case);
        }
    }

    public function test_handoff_arrival_next_to_a_legacy_nodes_ip_starts_the_checks_over(): void
    {
        $user = $this->makeUser();
        [$legacy, $b, $c] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($c);
        $this->startLegacyConflict($legacy, $b, $user);
        $before = $this->handoffState($user);
        $this->travel(10)->seconds();
        $this->reportHandoffIPs($c, $user, ['203.0.113.3'], 1);
        $this->assertNotSame($before['id'], $this->handoffState($user)['id']);
    }

    public function test_handoff_new_ip_that_fits_the_limit_ends_the_review(): void
    {
        [$user, $a, $b] = $this->startHandoff('fits');
        $this->travel(40)->seconds();
        $id = $this->handoffState($user)['id'];
        $this->reportHandoffIPs($a, $user, [], 50);
        $this->answerHandoff($b, $user, $id, 51, ['203.0.113.3'], []);
        $this->assertNull($this->handoffCheck($b));
    }

    public function test_handoff_addresses_that_show_no_arrival_do_not_start_the_checks_over(): void
    {
        foreach (['reconnect', 'other family', 'on a legacy node'] as $case) {
            $this->travelBack();
            [$user, $a, $b] = $this->startHandoff('known-' . crc32($case));
            $c = $this->makeServer(1);
            $this->enableHandoff($c);
            $before = $this->handoffState($user);
            $this->travelHandoff($user, 80);
            match ($case) {
                'reconnect' => [$this->loseHandoffRecords($a), $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 5)],
                'other family' => $this->reportHandoffIPs($c, $user, ['2001:db8::2'], 5),
                'on a legacy node' => Redis::hset("user_devices:{$user->id}", $this->makeServer(1)->id . ':203.0.113.3', time()),
            };
            $this->checkHandoff($user, 81, [[$b, ['198.51.100.2'], [], []]]);
            $this->assertSame($before['id'], $this->handoffState($user)['id'], $case);
        }
    }

    public function test_handoff_remembers_a_limited_number_of_ips(): void
    {
        foreach ([1023 => true, 1024 => false] as $known => $over) {
            $this->travelBack();
            [$user, $a, $b] = $this->startHandoff("known-{$known}");
            $c = $this->makeServer(1);
            $this->enableHandoff($c);
            $before = $this->handoffState($user);
            $before['known'] = [...$before['known'], ...array_map(static fn ($n) => "2001:db8:1::{$n}", range(1, $known - 2))];
            // Addresses of one family only count together with others of it.
            $before['known'] = array_map(static fn ($ip) => str_contains($ip, ':') ? '10.0.' . (hexdec(substr($ip, 12)) >> 8) . '.' . (hexdec(substr($ip, 12)) & 255) : $ip, $before['known']);
            $this->assertCount($known, array_unique($before['known']));
            Redis::set("device:handoff:user:{$user->id}", json_encode($before, JSON_THROW_ON_ERROR));
            $this->reportHandoffIPs($c, $user, ['203.0.113.3'], 5);
            $this->assertSame($over, $before['id'] !== $this->handoffState($user)['id']);
        }
    }

    public function test_handoff_devices_already_online_keep_connecting_while_another_one_moves(): void
    {
        $user = $this->makeUser();
        $user->update(['device_limit' => 2]);
        [$a, $b, $c, $d] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b, $c, $d);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'wait');
        $online = function () use ($a, $b, $d, $user): void {
            $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'allow');
            $this->admitHandoff($a, $user, '192.0.2.1')->assertJsonPath('decision', 'allow');
            // Also on another node, and the IP that is being left.
            $this->admitHandoff($d, $user, '192.0.2.1')->assertJsonPath('decision', 'allow');
            $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
            $this->admitHandoff($d, $user, '203.0.113.9')->assertJsonPath('decision', 'deny');
            $this->assertSame('203.0.113.3', $this->handoffState($user)['candidate']['ip']);
        };
        $online();
        // The panel lost the node's records, but the node has it connected.
        $this->loseHandoffRecords($a);
        $this->admitHandoff($a, $user, '192.0.2.1')->assertJsonPath('decision', 'deny');
        $this->admitHandoff($a, $user, '192.0.2.1', ['192.0.2.1'])->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 2);
        $this->travel(2)->seconds();
        $this->admitHandoff($c, $user, '203.0.113.3')->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($c, $user, ['203.0.113.3'], 1);
        $online();
        // Three connected devices are still found.
        $this->checkHandoff($user, 95, [
            [$a, ['192.0.2.1'], [], ['192.0.2.1']], [$b, ['198.51.100.2'], [], ['198.51.100.2']], [$c, ['203.0.113.3'], [], ['203.0.113.3']],
        ]);
        $this->assertIsInt(app(DeviceBanService::class)->activeDeadline($user->id));
    }

    public function test_handoff_review_ends_when_a_legacy_node_reports_without_the_user_after_its_records_were_lost(): void
    {
        foreach (['WebSocket', 'REST'] as $via) {
            foreach (['nobody', 'others', 'an empty entry'] as $lists) {
                $this->travelBack();
                $user = $this->makeUser('gone-' . crc32($via . $lists) . '@example.com');
                $other = $this->makeUser('other-' . crc32($via . $lists) . '@example.com');
                [$legacy, $new, $next] = [$this->makeServer(1), $this->makeServer(1), $this->makeServer(1)];
                $this->freezeTime();
                $this->enableHandoff($next);
                $report = fn (array $alive, int $sequence) => $via === 'REST'
                    ? $this->postJson('/api/v2/server/report', $this->auth($legacy) + ['alive' => $alive, 'device_sequence' => $sequence, 'device_full_snapshot' => true])->assertOk()
                    : NodeEventHandlers::handleDeviceReport($this->createMock(TcpConnection::class), $legacy->id, ['devices' => $alive, 'device_sequence' => $sequence]);
                $this->startLegacyConflict($legacy, $new, $user);
                $this->loseHandoffRecords($legacy);
                $alive = match ($lists) {
                    'nobody' => [], 'others' => [$other->id => ['192.0.2.7']], 'an empty entry' => [$user->id => []],
                };
                // Until then the IP can return.
                $this->confirmHandoffActivity($new, $user, 2);
                $this->assertNotNull($this->handoffCheck($new));
                $report($alive, 2);
                $this->confirmHandoffActivity($new, $user, 3);
                $this->assertNull($this->handoffCheck($new), "{$via} {$lists}");
                $this->admitHandoff($next, $user, '203.0.113.3')->assertJsonPath('decision', 'wait');
                $this->travel(2)->seconds();
                $this->admitHandoff($next, $user, '203.0.113.3')->assertJsonPath('decision', 'allow');
            }
        }
    }

    public function test_handoff_report_about_some_users_says_nothing_about_the_others(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other@example.com');
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user);
        $this->loseHandoffRecords($legacy);
        $this->postJson('/api/v2/server/report', $this->auth($legacy) + ['alive' => [$other->id => ['192.0.2.7']], 'device_sequence' => 2])->assertOk();
        $this->confirmHandoffActivity($new, $user, 2);
        $this->assertNotNull($this->handoffCheck($new));
    }

    public function test_handoff_starts_from_nothing_after_a_time_without_a_limit(): void
    {
        foreach ([0, null] as $unlimited) {
            foreach (['answer', 'admission', 'uplink'] as $by) {
                $this->travelBack();
                [$user, $a, $b] = $this->startHandoff('unlimited-' . crc32(json_encode([$unlimited, $by])));
                $legacy = $this->makeServer(1);
                $answers = [[$a, ['192.0.2.1'], ['192.0.2.1'], ['192.0.2.1']], [$b, ['198.51.100.2'], ['198.51.100.2'], ['198.51.100.2']]];
                $this->checkHandoff($user, 65, $answers);
                $this->assertNotNull($this->handoffCheck($a));
                $user->update(['device_limit' => $unlimited]);
                match ($by) {
                    'answer' => $this->checkHandoff($user, 70, [$answers[0]]),
                    'admission' => $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'allow'),
                    'uplink' => [
                        Redis::zadd("device:handoff:node:{$legacy->id}", now()->addMinute()->getTimestampMs(), $user->id),
                        $this->reportHandoffTraffic($legacy, $user, 100, 0),
                    ],
                };
                $user->update(['device_limit' => 1]);
                $this->assertNull($this->handoffCheck($a), $by);
                $this->assertNull($this->handoffCheck($b), $by);
                $this->checkHandoff($user, 95, $answers);
                $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id), $by);
            }
        }
    }

    public function test_handoff_answer_of_a_node_that_may_not_serve_the_user_changes_nothing(): void
    {
        [$user, $a, $b] = $this->startHandoff('not-served');
        $c = $this->makeServer(2);
        $this->enableHandoff($c);
        $state = $this->handoffState($user);
        $state['sources'][$c->id] = [];
        Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
        $this->answerHandoff($c, $user, $state['id'], 9, [], []);
        $this->assertSame($state, $this->handoffState($user));

        $legacy = $this->makeServer(2);
        Redis::zadd("device:handoff:node:{$legacy->id}", now()->addMinutes(5)->getTimestampMs(), $user->id);
        $this->travelHandoff($user, 40);
        $this->reportHandoffTraffic($legacy, $user, 100, 0);
        $this->assertSame($state, $this->handoffState($user));
    }

    public function test_handoff_unreadable_review_affects_only_its_user(): void
    {
        [$user, $a, $b] = $this->startHandoff('unreadable');
        $good = $this->makeUser('good@example.com');
        foreach ([[$a, '192.0.2.1', '192.0.2.50'], [$b, '198.51.100.2', '198.51.100.50']] as [$node, $ip, $other]) {
            $this->postJson('/api/v2/server/report', $this->auth($node) + [
                'alive' => [$user->id => [$ip], $good->id => [$other]], 'device_sequence' => 5, 'device_full_snapshot' => true,
            ])->assertOk();
        }
        $this->checkHandoff($user, 65, [[$a, ['192.0.2.1'], ['192.0.2.1'], ['192.0.2.1']]]);
        $key = "device:handoff:user:{$user->id}";
        $state = $this->handoffState($user);
        $values = ['{', '""', '"text"', '5', 'true', 'null', '[]', '{}', '[1]', ''];
        foreach (array_keys($state) as $field) {
            foreach (['text', 5, true, null, ['text'], [[]], ['x' => 5], ['x' => ['y' => 5]], [5 => [['x' => []]]], [5 => ['live' => 5, 'uplink' => 'x']]] as $value) {
                $values[] = json_encode(array_replace($state, [$field => $value]), JSON_THROW_ON_ERROR);
            }
            $values[] = json_encode(array_diff_key($state, [$field => 1]), JSON_THROW_ON_ERROR);
        }
        foreach (['node', 'ip', 'also', 'allow_at', 'reserve_until'] as $field) {
            foreach (['x', 5, null, [], ['x'], [['x']]] as $value) {
                $values[] = json_encode(array_replace($state, ['candidate' => array_replace($state['candidate'], [$field => $value])]), JSON_THROW_ON_ERROR);
            }
        }
        foreach (['live', 'uplink'] as $field) {
            foreach ([5, 'x', [1 => 'x'], [1 => [5]], [1 => [[['x']]]], [1 => ['x' => 'y']], ['x' => [['192.0.2.1']]]] as $value) {
                $values[] = json_encode(array_replace($state, ['checks' => [1 => [$field => $value], 0 => [$field => $value]]]), JSON_THROW_ON_ERROR);
            }
        }
        // Another node's.
        Redis::set($key, json_encode(array_replace($state, ['sources' => [$b->id => []]]), JSON_THROW_ON_ERROR));
        $this->assertNotContains($user->id, array_column(
            $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($a)))->assertOk()->json('checks'), 'user_id'
        ));
        // A list of nothing would compare as later than any time.
        foreach (['active', 'settled'] as $field) {
            Redis::set($key, json_encode(array_replace($state, [$field => ['192.0.2.1' => []]]), JSON_THROW_ON_ERROR));
            $this->admitHandoff($b, $user, '198.51.100.2');
            $this->assertNotSame($state['id'], $this->handoffState($user)['id'], $field);
        }
        $sequence = 100;
        foreach ($values as $value) {
            Redis::set($key, $value);
            $checks = $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($a)))->assertOk()->json('checks');
            $this->assertContains($good->id, array_column($checks, 'user_id'), $value);
            $goodState = $this->handoffState($good);
            $answer = fn (User $of, string $id, string $ip) => ['id' => $id, 'user_id' => $of->id, 'sequence' => ++$sequence, 'ips' => [$ip], 'active' => [], 'live' => [$ip]];
            $this->travel(1)->milliseconds();
            $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + [
                'sampled_ms' => now()->getTimestampMs(), 'sampled_error_ms' => 0,
                'answers' => [$answer($user, $state['id'], '192.0.2.1'), $answer($good, $goodState['id'], '192.0.2.50')],
            ])->assertOk();
            $this->assertSame(now()->getTimestampMs(), $this->handoffState($good)['answered'][$a->id], $value);
            Redis::set($key, $value);
            $this->admitHandoff($b, $user, '198.51.100.2');
            Redis::set($key, $value);
            $this->admitHandoff($b, $user, '2001:db8::5');
            Redis::set($key, $value);
            $this->reportHandoffIPs($b, $user, [], ++$sequence);
            $this->reportHandoffIPs($b, $user, ['198.51.100.2'], ++$sequence);
            $this->postJson('/api/v2/server/report', $this->auth($b) + [
                'alive' => [$user->id => ['198.51.100.2'], $good->id => ['198.51.100.50']], 'device_sequence' => ++$sequence, 'device_full_snapshot' => true,
            ])->assertOk();
        }
    }

    private function travelHandoff(User $user, float $seconds): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::createFromTimestampMs($this->handoffState($user)['started_at'] + (int) round($seconds * 1000)));
    }

    /** @param list<array{0: Server, 1: list<string>, 2: array, 3?: list<string>, 4?: list<string>|null}> $answers node, open IPs, active IPs, connected clients and connected clients on listeners with PROXY headers */
    private function checkHandoff(User $user, float $seconds, array $answers): void
    {
        foreach ($answers as $answer) {
            [$node, $ips, $active] = $answer;
            if (Redis::exists("device:handoff:user:{$user->id}")) {
                $this->travelHandoff($user, $seconds);
                $this->answerHandoff($node, $user, $this->handoffState($user)['id'], ++$this->checkSequence, $ips, $active, $answer[3] ?? [],
                    proxyLive: $answer[4] ?? null);
            }
        }
    }

    /** @return array{0: User, 1: Server, 2: Server} a move from the first node's 192.0.2.1 to the second's 198.51.100.2 */
    private function startHandoff(string $name): array
    {
        $user = $this->makeUser("{$name}@example.com");
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->freezeTime();
        $this->enableHandoff($a, $b);
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'wait');
        $this->travel(2)->seconds();
        $this->admitHandoff($b, $user, '198.51.100.2')->assertJsonPath('decision', 'allow');
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        return [$user, $a, $b];
    }

    private function loseHandoffRecords(Server $node): void
    {
        $devices = app(DeviceStateService::class);
        $devices->clearAllNodeDevices($node->id, $devices->getNodeSequence($node->id));
    }

    private function startLegacyConflict(Server $legacy, Server $new, User $user, array $ips = ['192.0.2.1']): void
    {
        $this->enableHandoff($new);
        $this->reportHandoffIPs($legacy, $user, $ips, 1);
        $this->reportHandoffIPs($new, $user, ['198.51.100.2'], 1);
        $this->assertArrayNotHasKey($user->id, $this->handoffBans($new));
    }

    private function confirmHandoffActivity(Server $node, User $user, int $sequence): void
    {
        $this->answerHandoff($node, $user, $this->handoffState($user)['id'], $sequence, ['198.51.100.2'], ['198.51.100.2']);
    }

    /** New traffic: its uplink differs from the last report's. */
    private function reportHandoffTraffic(Server $node, User $user, int $uplink, int $downlink, string $api = 'report'): void
    {
        static $reports = 0;
        $this->reportExactTraffic($node, $user, $uplink > 0 ? $uplink + ++$reports % 2 : 0, $downlink, $api);
    }

    private function reportExactTraffic(Server $node, User $user, int|float $uplink, int|float $downlink, string $api = 'report'): void
    {
        $traffic = [$user->id => [$uplink, $downlink]];
        if ($api === 'push') {
            $this->postJson('/api/v1/server/UniProxy/push?' . http_build_query($this->auth($node) + ['node_type' => 'vmess']), $traffic)->assertOk();
        } else {
            $this->postJson('/api/v2/server/report', $this->auth($node) + ['traffic' => $traffic])->assertOk();
        }
    }

    private function handoffState(User $user): array
    {
        return json_decode(Redis::get("device:handoff:user:{$user->id}"), true, flags: JSON_THROW_ON_ERROR);
    }

    private function ageHandoffConflict(User $user, int $seconds): void
    {
        $state = $this->handoffState($user);
        $state['conflict_at'] -= $seconds * 1000;
        Redis::set("device:handoff:user:{$user->id}", json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function admitHandoff(Server $node, User $user, string $ip, array $local = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v2/server/device-handoff', $this->auth($node) + [
            'user_id' => $user->id, 'ip' => $ip, 'local_ips' => $local,
        ])->assertOk();
    }

    private function handoffCheck(Server $node): ?array
    {
        return $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($node)))
            ->assertOk()->json('checks.0');
    }

    private function handoffBans(Server $node): array
    {
        return $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($node)))
            ->assertOk()->json('device_bans');
    }

    private function enableHandoff(Server ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->postJson('/api/v2/server/handshake', $this->auth($node) + ['device_handoff_v1' => true])
                ->assertOk()->assertJsonPath('device_handoff_v1', true);
        }
    }

    private function reportHandoffIPs(Server $node, User $user, array $ips, int $sequence): void
    {
        $this->postJson('/api/v2/server/report', $this->auth($node) + [
            'alive' => [$user->id => $ips], 'device_sequence' => $sequence, 'device_full_snapshot' => true,
        ])->assertOk();
    }

    /**
     * @param array $active IPs that just sent uplink, or IP => milliseconds since they did
     * @param float $late seconds since the node sampled, at the earliest
     * @param float $error seconds that it can have been later
     */
    private function answerHandoff(Server $node, User $user, string $check, int $sequence, array $ips, array $active, array $live = [], float $late = 0, float $error = 0, ?array $proxyLive = null): void
    {
        $sampled = now()->getTimestampMs() - (int) round($late * 1000);
        $active = array_is_list($active) ? array_fill_keys($active, 0) : $active;
        $active = array_map(fn ($ip, $idle) => ['ip' => $ip, 'idle_ms' => $idle], array_keys($active), $active);
        $this->postJson('/api/v2/server/device-handoff', $this->auth($node) + ['sampled_error_ms' => (int) round($error * 1000), 'sampled_ms' => $sampled, 'answers' => [[
            'id' => $check, 'user_id' => $user->id, 'sequence' => $sequence, 'ips' => $ips, 'active' => $active, 'live' => $live,
            ...($proxyLive === null ? [] : ['proxy_live' => $proxyLive]),
        ]]])->assertOk();
    }

    public function test_a_ban_from_the_combined_count_is_logged_once_with_the_counted_ips(): void
    {
        $logged = $this->captureBanLogs();
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $report = fn (Server $node, string $ip, int $sequence) => $this->postJson('/api/v2/server/report', $this->auth($node) + [
            'alive' => [$user->id => [$ip]],
            'device_sequence' => $sequence,
            'device_full_snapshot' => true,
        ])->assertOk();

        // Each node sees one IP; only the panel's merged count exceeds the limit.
        $report($a, '192.0.2.1', 1);
        $this->assertSame([], $logged->getArrayCopy());
        $report($b, '198.51.100.2', 1);
        // A further over-limit report during the active ban starts nothing.
        $report($b, '203.0.113.3', 2);

        $deadline = $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($a)))
            ->assertOk()->json("device_bans.{$user->id}");
        $this->assertIsInt($deadline);
        $this->assertCount(1, $logged);
        $context = $logged[0];
        $this->assertEqualsCanonicalizing(['192.0.2.1', '198.51.100.2'], $context['ips']);
        unset($context['ips']);
        $this->assertSame([
            'user_id' => $user->id,
            'source' => 'panel',
            'node_id' => $b->id,
            'until' => date('Y-m-d H:i:s', intdiv($deadline, 1000)),
            'until_ms' => $deadline,
            'device_limit' => 1,
            'device_count' => 2,
        ], $context);
    }

    public function test_a_ban_reported_by_a_node_is_logged_once(): void
    {
        $logged = $this->captureBanLogs();
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $deadline = (int) floor(microtime(true) * 1000) + 299000;

        $this->postJson('/api/v2/server/device-bans', $this->auth($a) + [
            'device_bans' => [$user->id => $deadline],
            'device_ban_duration_ms' => 300000,
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $this->postJson('/api/v2/server/device-bans', $this->auth($b) + [
            'device_bans' => [$user->id => $deadline + 10000],
            'device_ban_duration_ms' => 300000,
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);

        $this->assertSame([[
            'user_id' => $user->id,
            'source' => 'node',
            'node_id' => $a->id,
            'until' => date('Y-m-d H:i:s', intdiv($deadline, 1000)),
            'until_ms' => $deadline,
        ]], $logged->getArrayCopy());
    }

    public function test_a_failed_log_channel_does_not_interrupt_the_batch_or_its_pushes(): void
    {
        $first = $this->makeUser();
        $second = $this->makeUser('second-device-ban@example.com');
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        foreach ([$a, $b] as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }

        $attempts = $this->failLogWrites();
        $pushes = $this->capturePushes();

        $deadline = (int) floor(microtime(true) * 1000) + 179000;
        $reports = [$first->id => $deadline, $second->id => $deadline];
        $this->postJson('/api/v2/server/device-bans', $this->auth($a) + ['device_bans' => $reports])
            ->assertOk()
            ->assertJsonPath("device_bans.{$first->id}", $deadline)
            ->assertJsonPath("device_bans.{$second->id}", $deadline);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($pushes->getArrayCopy(), 'node_id'));
        foreach ($pushes as $push) {
            $this->assertSame('sync.devices', $push['event']);
            $this->assertEquals($reports, $push['data']['device_bans']);
        }

        $starts = array_filter($attempts->getArrayCopy(), static fn (LogRecord $record) => $record->message === '[DeviceBan] Device ban started');
        $this->assertCount(2, $starts);
        $this->assertEqualsCanonicalizing(array_keys($reports), array_map(static fn (LogRecord $record) => $record->context['user_id'], $starts));
    }

    public function test_websocket_reports_and_device_state_push_survive_log_channel_failure(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        foreach ([$a, $b] as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }

        $attempts = $this->failLogWrites();
        $pushes = $this->capturePushes();
        [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($peer, false);
        $connection = new TcpConnection(new Select(), $socket);
        NodeRegistry::add($b->id, $connection);
        try {
            NodeEventHandlers::handleDeviceReport($connection, $a->id, [
                'device_sequence' => 1,
                'devices' => [$user->id => ['192.0.2.1']],
            ]);
            $this->assertCount(0, $pushes);
            NodeEventHandlers::handleDeviceReport($connection, $b->id, [
                'device_sequence' => 1,
                'devices' => [$user->id => ['198.51.100.2']],
            ]);

            $deadline = $this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($a)))
                ->assertOk()->json("device_bans.{$user->id}");
            $this->assertIsInt($deadline);
            $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($pushes->getArrayCopy(), 'node_id'));
            foreach ($pushes as $push) {
                $this->assertSame('sync.devices', $push['event']);
                $this->assertSame([$user->id => $deadline], $push['data']['device_bans']);
            }

            NodeEventHandlers::pushDeviceStateToNode($b->id);
            $message = json_decode(stream_get_contents($peer), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('sync.devices', $message['event']);
            $this->assertSame([$user->id => $deadline], $message['data']['device_bans']);

            $debug = array_filter($attempts->getArrayCopy(), static fn (LogRecord $record) => $record->level === Level::Debug);
            $this->assertSame([
                "[WS] Node#{$a->id} applied device report",
                "[WS] Node#{$b->id} applied device report",
                "[WS] Pushed device state to node#{$b->id}: 1 users",
            ], array_column($debug, 'message'));
            $starts = array_filter($attempts->getArrayCopy(), static fn (LogRecord $record) => $record->message === '[DeviceBan] Device ban started');
            $this->assertSame(['panel'], array_column(array_column($starts, 'context'), 'source'));
        } finally {
            NodeRegistry::remove($b->id, $connection);
            $connection->destroy();
            fclose($peer);
        }
    }

    public function test_failed_device_check_retries_on_the_next_unchanged_report(): void
    {
        $user = $this->makeUser();
        $a = $this->makeServer(1);
        $b = $this->makeServer(1);
        $report = fn (Server $node, string $ip, int $sequence) => $this->postJson(
            '/api/v2/server/report',
            $this->auth($node) + [
                'alive' => [$user->id => [$ip]],
                'device_sequence' => $sequence,
                'device_full_snapshot' => true,
            ]
        );
        $report($a, '192.0.2.1', 1)->assertOk();
        Bus::fake();
        $attempts = $this->failLogWrites();
        $fail = true;
        DB::listen(function ($query) use (&$fail): void {
            if ($fail && str_contains($query->sql, 'v2_user')) {
                $fail = false;
                throw new \RuntimeException('Simulated device limit query failure');
            }
        });

        $this->postJson('/api/v2/server/report', $this->auth($b) + [
            'alive' => [$user->id => ['198.51.100.2']],
            'traffic' => [$user->id => [15, 25]],
        ])->assertOk()->assertJsonPath('data', true);
        $this->assertContains('Device limit check failed after saving the report', array_column($attempts->getArrayCopy(), 'message'));
        $report($b, '198.51.100.2', 2)->assertOk();
        Bus::assertDispatchedTimes(TrafficFetchJob::class, 1);
        $this->assertIsInt($this->getJson('/api/v2/server/device-bans?' . http_build_query($this->auth($a)))
            ->assertOk()->json("device_bans.{$user->id}"));
    }

    public function test_legacy_group_ids_keep_full_sync_semantics_and_match_subscriptions_where_sync_crashed(): void
    {
        $user = $this->makeUser();
        $nodes = [];
        foreach ([
            // The shape the admin form writes.
            'list' => json_encode(['1']),
            // Full sync used to crash on scalars; it now agrees with subscriptions.
            'scalar' => json_encode('1'),
            'intScalar' => json_encode(1),
            // Full sync failed on these too, and subscriptions do not match
            // them on every database, so they serve no group.
            'zeroPadded' => json_encode('01'),
            'multiNested' => json_encode([['1', '2']]),
            // Shapes full sync already served at HEAD keep that behaviour.
            'object' => json_encode(['first' => '1']),
            'junk' => json_encode([true, ['1']]),
            // The database matches these to group 1, as full sync's whereIn does.
            'paddedList' => json_encode(['01']),
            'boolean' => json_encode([true]),
            // SQLite full sync served nobody; MySQL failed and now recovers "1".
            'emptyNested' => json_encode(['1', [[]]]),
        ] as $name => $groupIds) {
            $nodes[$name] = $this->makeServer(1);
            Server::whereKey($nodes[$name]->id)->toBase()->update(['group_ids' => $groupIds]);
        }
        Server::query()->toBase()->update(['show' => true]);
        $served = ['list', 'scalar', 'object', 'junk', 'paddedList', 'boolean'];
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $served[] = 'emptyNested';
        }

        $users = fn (Server $node) => array_column($this->getJson('/api/v1/server/UniProxy/user?'
            . http_build_query($this->auth($node) + ['node_type' => 'vmess']))->assertOk()->json('users'), 'id');
        foreach ($nodes as $name => $node) {
            $this->assertSame(in_array($name, $served, true) ? [$user->id] : [], $users($node), $name);
        }
        // Subscriptions (whereJsonContains) agree on the shapes whose result
        // does not depend on the database.
        $subscribed = array_column(ServerService::getAvailableServers($user->fresh()), 'id');
        foreach (['list' => true, 'scalar' => true, 'intScalar' => false, 'zeroPadded' => false] as $name => $expected) {
            $this->assertSame($expected, in_array($nodes[$name]->id, $subscribed, true), $name);
        }

        foreach ($nodes as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }
        $pushes = [];
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });
        $deadline = (int) floor(microtime(true) * 1000) + 179000;
        $this->postJson('/api/v2/server/device-bans', $this->auth($nodes['list']) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        // Bans reach exactly the nodes full sync gives the user to.
        $this->assertEqualsCanonicalizing(
            array_map(fn ($name) => $nodes[$name]->id, $served),
            array_column($pushes, 'node_id')
        );
    }

    /**
     * PostgreSQL rejects "abc" for the integer group_id (SQLSTATE 22P02) and
     * full sync fails for such a node there. Simulate that rejection: the
     * node gets no ban and every other node still does.
     */
    public function test_ban_pushes_match_users_in_one_statement_and_check_only_affected_nodes(): void
    {
        $user = $this->makeUser();
        $nodes = [];
        foreach (range(1, 24) as $group) {
            $nodes[$group] = $this->makeServer($group);
            Cache::put("node_ws_alive:{$nodes[$group]->id}", true);
        }
        $userQueries = 0;
        DB::listen(function ($query) use (&$userQueries) {
            // Group matching for the push; the reporting node's own user
            // checks (which select uuid) are part of the report itself.
            if (preg_match('/from ["`]v2_user["`]/', $query->sql) && str_contains($query->sql, 'group_id')
                && !str_contains($query->sql, 'uuid')) {
                $userQueries++;
            }
        });
        $onlineReads = 0;
        Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$onlineReads) {
            if (str_starts_with($event->key, 'node_ws_alive:')) {
                $onlineReads++;
            }
        });
        $pushes = [];
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });

        $deadline = (int) floor(microtime(true) * 1000) + 179000;
        $this->postJson('/api/v2/server/device-bans', $this->auth($nodes[1]) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $this->assertSame([$nodes[1]->id], array_column($pushes, 'node_id'));
        $this->assertSame(1, $userQueries);
        $this->assertSame(1, $onlineReads);
    }

    public function test_ban_pushes_compare_more_group_values_than_a_statement_has_columns(): void
    {
        $user = $this->makeUser();
        User::whereKey($user->id)->toBase()->update(['group_id' => 4100]);
        // 4,200 distinct values: more result columns than SQLite (2000) or
        // PostgreSQL (1664) allow in one statement.
        $node = $this->makeServer(1);
        Server::whereKey($node->id)->toBase()->update(['group_ids' => json_encode(array_map('strval', range(1, 4200)))]);
        Cache::put("node_ws_alive:{$node->id}", true);
        $pushes = [];
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });

        $deadline = (int) floor(microtime(true) * 1000) + 179000;
        $this->postJson('/api/v2/server/device-bans', $this->auth($node) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $this->assertSame([$node->id], array_column($pushes, 'node_id'));
    }

    public function test_a_float_overflow_and_group_zero_keep_their_own_ban_matches(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL JSON columns reject 1e400.');
        }
        $user = $this->makeUser();
        User::whereKey($user->id)->toBase()->update(['group_id' => 0]);
        $nodes = ['zero' => $this->makeServer(0), 'overflow' => $this->makeServer(0)];
        Server::whereKey($nodes['zero']->id)->toBase()->update(['group_ids' => '[0]']);
        Server::whereKey($nodes['overflow']->id)->toBase()->update(['group_ids' => '[1e400]']);
        foreach ($nodes as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }
        $pushes = [];
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });

        $deadline = (int) floor(microtime(true) * 1000) + 179000;
        $this->postJson('/api/v2/server/device-bans', $this->auth($nodes['zero']) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        // INF matches no user the way full sync compares it.
        $this->assertSame([$nodes['zero']->id], array_column($pushes, 'node_id'));
    }

    public function test_a_group_value_the_database_rejects_skips_only_its_node(): void
    {
        $user = $this->makeUser();
        $nodes = ['list' => $this->makeServer(1), 'rejected' => $this->makeServer(1)];
        Server::whereKey($nodes['rejected']->id)->toBase()->update(['group_ids' => json_encode(['1', 'abc'])]);
        foreach ($nodes as $node) {
            Cache::put("node_ws_alive:{$node->id}", true);
        }
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) {
            if (in_array('abc', $bindings, true) && str_contains($sql, 'group_id')) {
                throw new QueryException($connection->getName(), $sql, $bindings,
                    new class ('invalid input syntax for type integer: "abc"') extends \PDOException {
                        protected $code = '22P02';
                    });
            }
        });
        $pushes = [];
        Redis::enableEvents();
        Redis::listen(function (CommandExecuted $command) use (&$pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });

        $deadline = (int) floor(microtime(true) * 1000) + 179000;
        $this->postJson('/api/v2/server/device-bans', $this->auth($nodes['list']) + [
            'device_bans' => [$user->id => $deadline],
        ])->assertOk()->assertJsonPath("device_bans.{$user->id}", $deadline);
        $this->assertSame([$nodes['list']->id], array_column($pushes, 'node_id'));
    }

    /** @return \ArrayObject<int, LogRecord> */
    private function failLogWrites(): \ArrayObject
    {
        $attempts = new \ArrayObject();
        Log::getLogger()->pushProcessor(static function (LogRecord $record) use ($attempts): never {
            $attempts[] = $record;
            throw new \RuntimeException('Simulated log channel failure');
        });
        return $attempts;
    }

    private function capturePushes(): \ArrayObject
    {
        $pushes = new \ArrayObject();
        Redis::enableEvents();
        Redis::listen(static function (CommandExecuted $command) use ($pushes): void {
            if ($command->command === 'publish') {
                $pushes[] = json_decode($command->parameters[1], true, flags: JSON_THROW_ON_ERROR);
            }
        });
        return $pushes;
    }

    /** Contexts of "ban started" log entries, in order. */
    private function captureBanLogs(): \ArrayObject
    {
        $logged = new \ArrayObject();
        Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged): void {
            if ($event->message === '[DeviceBan] Device ban started') {
                $this->assertSame('warning', $event->level);
                $logged[] = $event->context;
            }
        });
        return $logged;
    }

    private function auth(Server $node): array
    {
        return ['token' => 'test-node-token', 'node_id' => $node->id];
    }

    private function makeUser(string $email = 'device-ban@example.com'): User
    {
        return User::withoutEvents(fn () => User::create([
            'email' => $email,
            'password' => '',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'group_id' => 1,
            'transfer_enable' => 1024,
            'expired_at' => null,
            'device_limit' => 1,
        ]));
    }

    private function makeServer(int $group): Server
    {
        return Server::create([
            'name' => 'test-node',
            'type' => Server::TYPE_VMESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_ids' => [$group],
        ]);
    }
}
