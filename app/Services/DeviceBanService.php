<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use App\Support\BestEffortLog;
use App\Utils\Helper;
use Illuminate\Support\Facades\Redis;

class DeviceBanService
{
    private const KEY = 'device:bans';
    // A node that does not say how long its bans last. Those are kept as proposed.
    private const LEGACY_DURATION_MS = 180000;
    public const DEFAULT_MINUTES = 5;
    public const MAX_MINUTES = 1440;

    private const START_BAN = <<<'LUA'
        local deadline, now = tonumber(ARGV[2]), tonumber(ARGV[3])
        if deadline <= now then
            return 0
        end
        -- A violation from before the last ban ended was already punished.
        local existing = tonumber(redis.call('ZSCORE', KEYS[1], ARGV[1]))
        if existing and (existing > now or tonumber(ARGV[4]) < existing) then
            return 0
        end
        -- Retain ended bans for as long as nodes report the violation behind
        -- them, or it would be punished again.
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - 86400000)
        redis.call('ZADD', KEYS[1], deadline, ARGV[1])
        -- A ban started under a longer setting must outlive this one.
        local last = redis.call('ZRANGE', KEYS[1], -1, -1, 'WITHSCORES')[2]
        redis.call('PEXPIREAT', KEYS[1], tonumber(last) + 86400000)
        return deadline
        LUA;

    /** How long new bans last, in minutes. Anything stored outside the valid range means the default. */
    public static function durationMinutes(): int
    {
        $stored = admin_setting('device_ban_minutes', self::DEFAULT_MINUTES);
        if (is_bool($stored) || is_float($stored)) {
            return self::DEFAULT_MINUTES;
        }
        $minutes = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_MINUTES]]);
        return $minutes === false ? self::DEFAULT_MINUTES : $minutes;
    }

    public static function durationMs(): int
    {
        return self::durationMinutes() * 60000;
    }

    /**
     * The end of these users' active bans, in Unix seconds. Display only: bans
     * that cannot be read are left out.
     *
     * @param list<int> $userIds
     * @return array<int, int> user ID => end
     */
    public function activeUntil(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        try {
            $deadlines = Redis::pipeline(function ($pipe) use ($userIds): void {
                foreach ($userIds as $id) {
                    $pipe->zscore(self::KEY, $id);
                }
            });
        } catch (\Throwable $error) {
            BestEffortLog::write('warning', 'Could not load device bans for the user list', ['error' => $error::class]);
            return [];
        }
        if (!is_array($deadlines) || count($deadlines) !== count($userIds)) {
            BestEffortLog::write('warning', 'Incomplete device ban lookup for the user list');
            return [];
        }
        $now = (int) floor(microtime(true) * 1000);
        $active = array_filter(array_combine($userIds, $deadlines), static fn ($until) => is_numeric($until) && $until > $now);
        return array_map(static fn ($until) => (int) ceil($until / 1000), $active);
    }

    public function activeDeadline(int $userId): ?int
    {
        $deadline = (int) Redis::zscore(self::KEY, $userId);
        return $deadline > (int) floor(microtime(true) * 1000) ? $deadline : null;
    }

    /** Only IPs observed at or after $since, in Unix milliseconds, are returned. */
    public function getAdmissionSources(int $userId, int $since = 0): array
    {
        $deadline = max($since, (int) Redis::zscore(self::KEY, $userId));
        return app(DeviceStateService::class)->getDeviceSources($userId, $deadline);
    }

    public function banConfirmedDevices(int $userId, int $nodeId, int $limit, array $ips): void
    {
        $ips = array_values(array_unique($ips));
        $this->publishNewBans([$userId => 0], 'panel', $nodeId, [$userId => [
            'device_limit' => $limit,
            'device_count' => DeviceStateService::countDevices($ips),
            'ips' => $ips,
        ]]);
    }

    public function activeBans(Server $node): array
    {
        $now = (int) floor(microtime(true) * 1000);
        $active = Redis::zrangebyscore(self::KEY, '(' . $now, '+inf', ['withscores' => true]);
        $users = ServerService::getAvailableUsers($node, array_keys($active));

        return array_map('intval', array_intersect_key($active, $users->keyBy('id')->all()))
            + app(DeviceHandoffService::class)->disconnects($node->id);
    }

    private function getAdmissionIPs(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        return app(DeviceStateService::class)->getUsersDevices($userIds, $this->getBanDeadlines());
    }

    public function getDeviceSnapshot(array $userIds, ?int $nodeId = null): array
    {
        if ($userIds === []) {
            return $nodeId === null ? ['users' => []] : ['users' => [], 'local_only' => (object) []];
        }

        try {
            $deadlines = $this->getBanDeadlines();
        } catch (\Throwable $error) {
            BestEffortLog::write('warning', 'Could not load device bans for device snapshot', ['error' => $error::class]);
            $deadlines = [];
        }
        $now = (int) floor(microtime(true) * 1000);
        $deadlines = array_intersect_key($deadlines, array_fill_keys($userIds, true));
        $active = array_filter($deadlines, static fn ($until) => $until > $now);
        // Older nodes still need current IPs during a ban. Upgraded nodes
        // suppress those IPs locally when they apply the ban in this snapshot.
        $snapshot = app(DeviceStateService::class)->getUsersDeviceSnapshot($userIds, array_diff_key($deadlines, $active), $nodeId);
        if ($active !== []) {
            $snapshot['device_bans'] = (object) array_map('intval', $active);
        }

        return $snapshot;
    }

    private function getBanDeadlines(): array
    {
        // Older ones do not matter: online-IP reports from before them have aged out.
        return Redis::zrangebyscore(self::KEY, (int) floor(microtime(true) * 1000) - 300000, '+inf', ['withscores' => true]);
    }

    /**
     * @param array<int, int> $reports user ID => the end of the node's own ban, in Unix milliseconds
     * @param int|null $reportedDuration how long the node's bans last, null for a legacy node
     */
    public function reportBans(Server $node, array $reports, ?int $reportedDuration = null): void
    {
        $reports = array_filter(array_map('intval', $reports), static fn (int $until) => $until > 0);
        $eligible = ServerService::getAvailableUsers($node, array_keys($reports))
            ->where('device_limit', '>', 0)->keyBy('id')->all();
        $this->publishNewBans(array_intersect_key($reports, $eligible), 'node', (int) $node->id, [], $reportedDuration);
    }

    /** @param bool $full the report lists every user of the node, so one it leaves out has no IPs there */
    public function checkReportedDevices(Server|int $node, array $alive, array $affectedUserIds, bool $full): void
    {
        $reported = array_filter(
            array_intersect_key($alive, array_fill_keys($affectedUserIds, true)),
            static fn ($ips) => is_array($ips) && $ips !== []
        );
        $nodeId = $node instanceof Server ? $node->id : $node;
        try {
            // After the panel lost the node's records, a report without a user
            // changes nothing, so the user is not among the affected.
            $listed = array_keys(array_filter($alive, static fn ($ips) => is_array($ips) && $ips !== []));
            app(DeviceHandoffService::class)->forgetOrigin((int) $nodeId, $listed, $full ? null : $affectedUserIds);
        } catch (\Throwable $error) {
            BestEffortLog::write('warning', 'Could not record IPs a node stopped reporting', [
                'node_id' => $nodeId,
                'error' => $error::class,
            ]);
        }
        if ($reported === []) {
            return;
        }

        $userIds = array_keys($reported);
        try {
            $node = is_int($node) ? Server::find($node) : $node;
            if ($node === null) {
                return;
            }
            $limits = ServerService::getAvailableUsers($node, $userIds)->pluck('device_limit', 'id')->all();
            $handoff = app(DeviceHandoffService::class);
            $handoff->reviewLimits($node, $limits);
            $limits = array_filter($limits, static fn ($limit) => $limit > 0);

            $overLimit = [];
            $details = [];
            foreach ($this->getAdmissionIPs(array_keys($limits)) as $id => $ips) {
                $count = DeviceStateService::countDevices($ips);
                if ($count > $limits[$id]) {
                    $sources = $this->getAdmissionSources($id);
                    if (DeviceStateService::countDevices(array_merge([], ...array_values($sources))) <= $limits[$id]) {
                        continue;
                    }
                    $localCounts = array_map(DeviceStateService::countDevices(...), $sources);
                    if (max($localCounts) <= $limits[$id]
                        && $handoff->reviewReported($id, (int) $nodeId, $sources, (int) $limits[$id])) {
                        continue;
                    }
                    $overLimit[$id] = 0;
                    // The IPs counted: fresh reports from every node, merged.
                    $details[$id] = [
                        'device_limit' => (int) $limits[$id],
                        'device_count' => $count,
                        'ips' => $ips,
                    ];
                }
            }
            $this->publishNewBans($overLimit, 'panel', (int) $nodeId, $details);
        } catch (\Throwable $error) {
            // The IPs were saved. Let the next report retry even if the set is unchanged.
            try {
                app(DeviceStateService::class)->retryDeviceCheck($userIds);
            } catch (\Throwable $retryError) {
                BestEffortLog::write('warning', 'Could not reschedule device limit check', [
                    'node_id' => $nodeId,
                    'error' => $retryError::class,
                ]);
            }
            BestEffortLog::write('warning', 'Device limit check failed after saving the report', [
                'node_id' => $nodeId,
                'error' => $error::class,
            ]);
        }
    }

    /**
     * The banned user IDs each stored group value matches, keyed like
     * $values, compared as full sync's whereIn compares them. One statement
     * covers up to Server::GROUP_VALUE_COLUMNS values. If the database rejects a value (PostgreSQL rejects
     * "abc" for an integer), each value is compared on its own instead and a
     * rejected one maps to null.
     *
     * @param list<int> $userIds
     * @param array<string, mixed> $values
     * @return array<string, list<int>|null>
     */
    private static function bannedUsersByGroupValue(array $userIds, array $values): array
    {
        $matched = [];
        // One column per value, in chunks that stay under every database's
        // result column limit.
        foreach (array_chunk($values, Server::GROUP_VALUE_COLUMNS, true) as $chunk) {
            $keys = array_keys($chunk);
            $columns = array_map(fn ($index) => "CASE WHEN group_id IN (?) THEN 1 ELSE 0 END AS v{$index}", array_keys($keys));
            $rows = Server::compareGroupValues(fn () => User::query()->toBase()
                ->whereIntegerInRaw('id', $userIds)
                ->select('id')
                ->selectRaw(implode(', ', $columns), array_values($chunk))
                ->get(), null);
            foreach ($keys as $index => $key) {
                $matched[$key] = $rows === null
                    ? Server::compareGroupValues(fn () => User::query()->whereIntegerInRaw('id', $userIds)
                        ->whereIn('group_id', [$chunk[$key]])->pluck('id')->all(), null)
                    : $rows->filter(fn ($row) => (int) $row->{"v{$index}"} === 1)->pluck('id')->all();
            }
        }
        return $matched;
    }

    /**
     * Start bans that are not already active and push them to the user's nodes.
     *
     * Attempt one log entry per started ban. $source is "node" for a node's
     * rejection report and "panel" when the panel detects a combined count
     * above the limit. $nodeId identifies the reporting node in either case.
     * Deadlines are Unix milliseconds on the panel clock.
     *
     * @param array<int, int> $reports user ID => proposed deadline, 0 for the default
     * @param array<int, array<string, mixed>> $details extra log context per user
     */
    private function publishNewBans(array $reports, string $source, int $nodeId, array $details = [], ?int $reportedDuration = null): void
    {
        $newBans = [];
        $duration = self::durationMs();
        foreach ($reports as $id => $until) {
            // Use the panel clock for both ban deadlines and IP observations.
            $now = (int) floor(microtime(true) * 1000);
            $start = $until > 0 ? $until - ($reportedDuration ?? self::LEGACY_DURATION_MS) : $now;
            // The setting decides, counted from the violation. A legacy node's
            // own ban is shorter and stays so.
            $deadline = min($now, $start) + $duration;
            if ($until > 0 && $reportedDuration === null) {
                $deadline = min($now + $duration, $until);
            }
            $deadline = (int) Redis::eval(self::START_BAN, 1, self::KEY, $id, $deadline, $now, $start);
            if ($deadline > 0) {
                $newBans[$id] = $deadline;
                BestEffortLog::write('warning', '[DeviceBan] Device ban started', [
                    'user_id' => (int) $id,
                    'source' => $source,
                    'node_id' => $nodeId,
                    'until' => date('Y-m-d H:i:s', intdiv($deadline, 1000)),
                    'until_ms' => $deadline,
                ] + ($details[$id] ?? []));
            }
        }
        if ($newBans === []) {
            return;
        }

        // Collect each node's stored group values, then match every newly
        // banned user against every distinct value in one statement with the
        // IN full sync runs, so values such as "01" or true reach the users
        // full sync gives the node. Only nodes that get bans are checked for
        // being online.
        // The node and user reads, chunks included, share one snapshot, so a
        // user changing group between two reads is matched in exactly one.
        $bannedIds = array_keys($newBans);
        [$nodeValues, $matched] = Helper::readSnapshot(function () use ($bannedIds) {
            $nodeValues = [];
            $values = [];
            foreach (Server::all(['id', 'group_ids']) as $server) {
                foreach ($server->syncGroupIds() as $value) {
                    if ($value !== null) {
                        $key = Server::groupValueKey($value);
                        $values[$key] = $value;
                        $nodeValues[$server->id][$key] = true;
                    }
                }
            }
            return [$nodeValues, self::bannedUsersByGroupValue($bannedIds, $values)];
        });
        foreach ($nodeValues as $targetNodeId => $keys) {
            $bans = [];
            foreach (array_keys($keys) as $key) {
                if ($matched[$key] === null) {
                    // The database rejects this value; full sync fails for the node.
                    continue 2;
                }
                $bans += array_intersect_key($newBans, array_flip($matched[$key]));
            }
            if ($bans !== [] && NodeSyncService::isNodeOnline($targetNodeId)) {
                NodeSyncService::push($targetNodeId, 'sync.devices', ['device_bans' => (object) $bans]);
            }
        }
    }
}
