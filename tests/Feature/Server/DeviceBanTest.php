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
            if (strtolower($command->command) === 'zrangebyscore') {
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
            ->assertOk()->assertJsonPath('checks.0.review_ms', 0);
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
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        // Also exercise the path where B admits before seeing A's cached IP.
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $url = '/api/v2/server/device-bans?' . http_build_query($this->auth($b));
        $this->getJson($url)->assertOk()->assertJsonPath('device_bans', []);
        $check = $this->getJson('/api/v2/server/device-handoff?' . http_build_query($this->auth($a)))
            ->assertOk()->json('checks.0.id');
        $this->answerHandoff($a, $user, $check, 2, ['192.0.2.1'], []);
        $this->answerHandoff($b, $user, $check, 2, ['198.51.100.2'], ['198.51.100.2']);
        $this->getJson($url)->assertOk()->assertJsonPath('device_bans', []);
        $before = (int) floor(microtime(true) * 1000);
        $this->answerHandoff($a, $user, $check, 3, ['192.0.2.1'], ['192.0.2.1']);
        $deadline = $this->getJson($url)->assertOk()->json("device_bans.{$user->id}");
        $this->assertIsInt($deadline);
        $this->assertGreaterThanOrEqual($before + 300000, $deadline);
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
        $answer = fn () => $this->postJson('/api/v2/server/device-handoff', $this->auth($a) + ['answers' => [[
            'id' => $check, 'user_id' => $user->id, 'sequence' => 2, 'ips' => [], 'active' => [],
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

        // Another device of the account is on the legacy node.
        $user = $this->makeUser('two@example.com');
        $user->update(['device_limit' => 2]);
        [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
        $this->startLegacyConflict($legacy, $new, $user, ['192.0.2.1', '192.0.2.9']);
        $this->confirmHandoffActivity($new, $user, 2);
        $spared($user, $legacy, 'two devices');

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

    public function test_handoff_bans_continued_uplink_on_a_legacy_node(): void
    {
        $logged = $this->captureBanLogs();
        foreach (['report', 'push'] as $index => $api) {
            $user = $this->makeUser("uplink-{$api}@example.com");
            [$legacy, $new] = [$this->makeServer(1), $this->makeServer(1)];
            $this->startLegacyConflict($legacy, $new, $user);
            $this->confirmHandoffActivity($new, $user, 9);
            // Reports within 15 seconds, and the first one after, can predate the move.
            $this->travel(10)->seconds();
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
        $this->travel(20)->seconds();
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

    public function test_handoff_bans_stable_sharing_after_the_first_review_window(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        // Both stayed idle through the first window. Regular polls are not aligned.
        $this->travel(40)->seconds();
        $check = $this->handoffCheck($a);
        $this->answerHandoff($a, $user, $check['id'], 2, ['192.0.2.1'], ['192.0.2.1']);
        $age = ['a' => $this->handoffCheck($a)['age_ms']];
        $this->travel(29)->seconds();
        $age['b'] = $this->handoffCheck($b)['age_ms'];
        // Every node polls before the round starts and schedules the same instant.
        $this->assertSame(['a' => -30000, 'b' => -1000], $age);
        $this->assertGreaterThan(0, $this->handoffCheck($b)['review_ms']);
        $this->answerHandoff($b, $user, $check['id'], 2, ['198.51.100.2'], []);
        $this->assertSame([], $this->handoffBans($a));

        $this->travel(7000 - $age['b'])->milliseconds();
        $this->answerHandoff($a, $user, $check['id'], 3, ['192.0.2.1'], ['192.0.2.1']);
        $this->assertSame([], $this->handoffBans($a));
        $this->travel(1)->seconds();
        $this->answerHandoff($b, $user, $check['id'], 3, ['198.51.100.2'], ['198.51.100.2']);
        $this->assertArrayHasKey($user->id, $this->handoffBans($a));
    }

    public function test_handoff_keeps_reviewing_without_banning_a_lingering_idle_connection(): void
    {
        $user = $this->makeUser();
        [$a, $b] = [$this->makeServer(1), $this->makeServer(1)];
        $this->enableHandoff($a, $b);
        $this->freezeTime();
        $this->reportHandoffIPs($a, $user, ['192.0.2.1'], 1);
        $this->reportHandoffIPs($b, $user, ['198.51.100.2'], 1);
        $rounds = [];
        for ($sequence = 2; $sequence < 22; $sequence++) {
            $check = $this->handoffCheck($a);
            if ($check['review_ms'] > 0) {
                $rounds[now()->getTimestampMs() - $check['age_ms']] = true;
            }
            $this->answerHandoff($a, $user, $check['id'], $sequence, ['192.0.2.1'], []);
            $this->answerHandoff($b, $user, $check['id'], $sequence, ['198.51.100.2'], ['198.51.100.2']);
            $this->travel(10)->seconds();
        }
        $this->assertGreaterThanOrEqual(3, count($rounds));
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
            $id = $this->handoffState($user)['id'];
            foreach (['b' => $b, 'c' => $c] as $name => $node) {
                $this->answerHandoff($node, $user, $id, 2, ['198.51.100.2'], $name === $active ? ['198.51.100.2'] : []);
            }
            $this->assertNull(app(DeviceBanService::class)->activeDeadline($user->id));
            $this->answerHandoff($a, $user, $id, 2, ['192.0.2.1'], ['192.0.2.1']);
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
                $this->answerHandoff($a, $user, $this->handoffState($user)['id'], 2, ['192.0.2.1'], ['192.0.2.1']);
            } else {
                $this->travel(20)->seconds();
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
            $id = $this->handoffState($user)['id'];
            $this->answerHandoff($b, $user, $id, 2, $online, $case === 'idle' ? [] : $online);
            $this->answerHandoff($a, $user, $id, 2, ['192.0.2.1', '2001:db8:a::1'], ['192.0.2.1']);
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

    private function reportHandoffTraffic(Server $node, User $user, int $uplink, int $downlink, string $api = 'report'): void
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

    private function answerHandoff(Server $node, User $user, string $check, int $sequence, array $ips, array $active): void
    {
        $this->postJson('/api/v2/server/device-handoff', $this->auth($node) + ['answers' => [[
            'id' => $check, 'user_id' => $user->id, 'sequence' => $sequence, 'ips' => $ips, 'active' => $active,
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
