<?php

namespace App\Services;

use App\Models\Server;
use App\Support\BestEffortLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class DeviceHandoffService
{
    private const WAIT_MS = 2000;
    private const RESERVATION_MS = 30000;
    private const STATE_TTL = 600;
    private const ANSWER_WAIT_MS = 1000;
    // A device that changed networks can keep sending over the earlier one for
    // a while (Android keeps it for 30 seconds), so uplink this soon after the
    // change proves nothing.
    private const SETTLE_MS = 35000;
    // A client that is still connected this long after the change is a device
    // of its own: an earlier network has closed by then (30 seconds on Android),
    // and a client that is gone has been noticed (45 seconds on the node).
    private const CONNECTED_MS = 90000;
    // Nodes check at the same instants: the first one this long after the settle
    // time, then at this interval. The samples of a check are those certainly
    // taken within the evidence time, which starts slightly before the instant
    // because a timer can fire early. Where a node cannot tell whether a client
    // is connected, sharing is confirmed by uplink from too many devices in two
    // checks in a row. Uplink belongs to a check by its own time: after the end
    // of the check before, up to the end of this one.
    private const WINDOW_MS = 30000;
    private const EVIDENCE_MS = 5000;
    private const TIMER_SLACK_MS = 500;
    // An answer about a check that ended longer ago than this is too late. What
    // arrived is kept until the last check that can use it can no longer be answered.
    private const LATE_MS = 45000;
    // A phone can retain its old network for 30s. The node reports a client
    // as live for 45s after its last ACK (limiter.PeerStale). Four 30s checks
    // put even the closest first and last samples 85s apart (90s minus 5s).
    private const MIXED_CHECKS = 4;
    // Earlier checks, which only clear IPs that are gone.
    private const EARLY_CHECKS_MS = [7000, 17000];
    // An extra slot without uplink, whose client is not known to be connected,
    // can be taken over after this long, if the nodes holding it answered a
    // check this recently.
    private const IDLE_MS = 60000;
    private const ANSWER_FRESH_MS = 45000;
    // How many different samples of a node in one check, and combinations of
    // samples of several nodes, are looked at. With more, sharing can be missed.
    private const SAMPLES_MAX = 16;
    private const UNIONS_MAX = 64;
    // How many IPs of a review are remembered. Beyond, another one that appears
    // without a request does not start the checks over.
    private const KNOWN_MAX = 1024;
    // How recently a handoff node's IP must have been active to count together
    // with a legacy node's uplink.
    private const ACTIVE_MS = 120000;
    // Longer than a dead idle connection stays open on a legacy node: 975
    // seconds with sing-box's TCP keepalive, plus a 120-second report interval.
    private const RESIDUAL_MS = 1200000;
    // How long a legacy node drops the user, so that one of its reports (a
    // 10-second sample, then up to 30 seconds) shows the IP gone. A REST-only
    // node first needs up to 60 seconds to poll its device bans.
    private const DISCONNECT_MS = 60000;
    private const DISCONNECT_REST_MS = 120000;
    private const DISCONNECT_RETRY_MS = 60000;
    private const DISCONNECT_TRIES = 3;

    public function rememberCapability(int $nodeId, bool $supported): void
    {
        $key = $this->capability($nodeId);
        if ($supported) {
            Redis::setex($key, self::STATE_TTL, '1');
        } else {
            Redis::del($key);
        }
    }

    /**
     * The incoming node supplies its live IPs, replacing only its own entry
     * from the panel snapshot. One candidate can hold an account's extra slot,
     * on any of its handoff nodes: an IP and, because an IPv4 and an IPv6
     * address count as one device, one address of the other family.
     */
    public function admit(Server $node, int $userId, string $ip, array $local, bool $ordered = false): array
    {
        $ip = DeviceStateService::normalizeIP($ip);
        $local = array_values(array_unique(array_map(DeviceStateService::normalizeIP(...), $local)));
        $open = in_array($ip, $local, true);
        $local = array_values(array_unique([...$local, $ip]));

        $check = function () use ($node, $userId, $ip, $local, $open) {
            $user = ServerService::getAvailableUsers($node, [$userId])->first();
            if (!$user) {
                return ['decision' => 'deny'];
            }
            $this->rememberCapability($node->id, true);
            $limit = max(0, (int) $user->device_limit);
            $now = self::now();
            $state = $this->rememberLimit($userId, $this->load($userId), $limit, $now);

            $bans = app(DeviceBanService::class);
            if (($until = $bans->activeDeadline($userId)) !== null) {
                return ['decision' => 'deny', 'ban_until' => $until];
            }
            if ($limit === 0) {
                return ['decision' => 'allow'];
            }
            if (DeviceStateService::countDevices($local) > $limit) {
                return ['decision' => 'deny'];
            }

            $reported = $bans->getAdmissionSources($userId);
            $sources = $reported;
            $sources[$node->id] = $local;
            $count = self::count($sources);
            $missing = $state ? $this->missingLegacy($state, $reported, $now) : [];
            $extra = $this->candidate($state, $sources, $now);
            if ($extra && $missing === [] && !in_array($ip, self::slot($extra), true)
                && self::online(self::slot($extra), $reported) && self::count($reported) <= $limit) {
                // The earlier move is complete: its IP is online and the IPs it
                // replaced are gone. Do not wait for an answer to notice it.
                $this->forget($userId, $state);
                $state = $extra = null;
            }
            if ($extra && !in_array($ip, self::slot($extra), true)
                && self::online([$ip], $reported) && $this->slotIdle($state, $extra, $reported, $now)) {
                // The device returned to an IP that is still open and stopped
                // using the slot, so this IP is now the newcomer.
                $extra = null;
            }
            if ($extra && !in_array($ip, self::slot($extra), true)) {
                // An earlier candidate can be in flight before its first report.
                $sources[$extra['node']] = [...($sources[$extra['node']] ?? []), ...self::slot($extra)];
                if (self::companion($extra, $node->id, $ip, $sources, $reported)) {
                    $state['candidate']['also'] = $extra['also'] = $ip;
                    $state['known'] = self::ips([$state['known'], [$ip]]);
                    // Earlier samples were of one address.
                    $state = self::withoutEvidence($state, $now);
                    $count = self::count($sources);
                }
            }
            if ($extra && !in_array($ip, self::slot($extra), true)) {
                // With one device, its earlier IP is the one the newcomer replaces.
                // With more, a device already online may have nothing to do with
                // the change, and which IP was replaced is not known.
                $online = $limit > 1 && ($open || self::online([$ip], $reported));
                return ['decision' => $online || self::count($sources) <= $limit ? 'allow' : 'deny'];
            }
            if ($count > $limit + 1 && $count > self::count($reported)) {
                // Other IPs already use the extra slot. Refuse without taking a
                // reservation, which would lock out the devices already online,
                // and ask the reporting nodes whether the slot is still in use.
                if (!$extra && (!$state || $now - $state['woken_at'] >= self::WAIT_MS)) {
                    $state ??= $this->newState($reported, $node->id, $now);
                    $state['woken_at'] = $now;
                    $this->save($userId, $state, $reported, true);
                }
                return ['decision' => 'deny'];
            }
            $conflict = $count > $limit;
            if (!$conflict && !$state) {
                return ['decision' => 'allow'];
            }

            if ($extra) {
                // The same IP on another node: the first can still be connecting.
                $sources[$extra['node']] ??= [];
            }
            $wake = !$extra;
            if (!$extra) {
                // A new candidate does not restart an unresolved conflict. It
                // starts the checks over, but not if the conflict is between
                // other IPs and it may never connect.
                $exceeded = self::count($reported) > $limit;
                if (!$state || !$exceeded || self::online([$ip], $reported)) {
                    $state = $this->startOver($state ?? [], $missing !== [] || $exceeded, $reported, $sources, $node->id, $now);
                }
                $state['limit'] = $limit;
                $state['woken_at'] = $now;
                $state['known'] = self::ips([$state['known'], [$ip], ...$reported]);
                $state['candidate'] = [
                    'node' => $node->id, 'ip' => $ip, 'also' => null,
                    'allow_at' => $conflict ? $now + self::WAIT_MS : $now,
                    'reserve_until' => $now + self::WAIT_MS + self::RESERVATION_MS,
                ];
            }
            $this->save($userId, $state, $sources, $wake);
            if (!$conflict || $now >= $state['candidate']['allow_at']) {
                $other = $state['candidate']['also'] ?? null;
                return $other === null
                    ? ['decision' => 'allow']
                    : ['decision' => 'allow', 'companion_ip' => $ip === $other ? $state['candidate']['ip'] : $other];
            }
            return ['decision' => 'wait', 'remaining_ms' => $state['candidate']['allow_at'] - $now];
        };

        return $this->locked($userId, function () use ($check, $ordered) {
            $decision = $check();
            if ($ordered) {
                // A retry can overtake the first request. Order these
                // decisions while still holding the same account lock.
                $decision['order'] = Redis::incr('device:handoff:admission_order');
            }
            return $decision;
        }) ?: ['decision' => 'wait', 'remaining_ms' => 100, 'busy' => true];
    }

    /** Persist a reported user's current limit even if its IPs fit. */
    public function reviewLimits(Server $node, array $limits): void
    {
        $contended = [];
        foreach (array_chunk($limits, 100, true) as $chunk) {
            $ids = array_keys($chunk);
            $states = Redis::mget(array_map($this->key(...), $ids));
            foreach ($ids as $index => $userId) {
                $value = $states[$index];
                $state = is_string($value) ? json_decode($value, true) : null;
                $observed = max(0, (int) $chunk[$userId]);
                if (!is_array($state) || ($state['limit'] ?? null) === $observed) {
                    continue;
                }
                if (!$this->locked($userId, function () use ($node, $userId, $observed) {
                    $state = $this->load($userId);
                    if ($state && $state['limit'] !== $observed) {
                        // The report's user lookup happened before the lock.
                        $user = ServerService::getAvailableUsers($node, [$userId])->first();
                        if ($user) {
                            $this->rememberLimit($userId, $state, max(0, (int) $user->device_limit), self::now());
                        }
                    }
                    return true;
                })) {
                    $contended[] = $userId;
                }
            }
        }
        if ($contended !== []) {
            app(DeviceStateService::class)->retryDeviceCheck($contended);
        }
    }

    /**
     * Periodic reports can be the first place a cross-node conflict is seen.
     * Returns false when a node using the old API reports an IP that was not
     * already there when the conflict began: its combined count is enforced as
     * before. An IP it merely keeps reporting can be a dead connection left by
     * a move to a handoff node, so observeTraffic() and answer() decide that.
     */
    public function reviewReported(int $userId, int $nodeId, array $sources, int $limit): bool
    {
        if (!$this->allCapable([$nodeId])) {
            $state = $this->load($userId);
            return $state && array_diff($sources[$nodeId] ?? [], $state['origin'][$nodeId] ?? []) === [];
        }
        $reviewed = false;
        $this->locked($userId, function () use ($userId, $nodeId, $sources, $limit, &$reviewed) {
            $reviewed = true;
            $now = self::now();
            $before = $this->load($userId);
            $state = $before ? $this->noticeArrivals($before, $sources, $nodeId, $limit, $now)
                : array_replace($this->newState($sources, $nodeId, $now), ['limit' => $limit]);
            if ($state !== $before || array_diff_key($sources, $state['sources']) !== []) {
                $state['woken_at'] = $now;
                if ($candidate = $this->candidate($state, $sources, $now)) {
                    $sources[$candidate['node']] ??= [];
                }
                $this->save($userId, $state, $sources, true);
            }
        });
        if (!$reviewed) {
            // This can run on the WebSocket event loop, so do not wait for the
            // lock. The next report checks again even if the IPs are unchanged.
            app(DeviceStateService::class)->retryDeviceCheck([$userId]);
        }
        return true;
    }

    public function checks(int $nodeId): array
    {
        $this->rememberCapability($nodeId, true);
        $key = $this->index($nodeId);
        $now = self::now();
        Redis::zremrangebyscore($key, '-inf', $now);
        $checks = [];
        // Every node gets all of its users, in the same order: an answer counts
        // only together with the other nodes' answers about the same user.
        $ids = array_map('intval', Redis::zrange($key, 0, -1));
        sort($ids);
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (array_combine($chunk, Redis::mget(array_map($this->key(...), $chunk))) as $id => $value) {
                // Only what the list needs is examined. It can cover many users.
                $state = is_string($value) ? json_decode($value, true) : null;
                if (is_string($state['id'] ?? null) && is_int($state['started_at'] ?? null)
                    && is_int($state['woken_at'] ?? null) && isset($state['sources'][$nodeId])) {
                    $checks[] = [
                        'id' => $state['id'], 'user_id' => $id,
                        'check' => self::currentCheck($state, $now), 'next_ms' => self::nextCheck($state, $now),
                        'asked' => $now - $state['woken_at'] <= self::EVIDENCE_MS,
                    ];
                }
            }
        }
        return $checks;
    }

    /**
     * The check of this user that is taking place, so that a sample taken now
     * belongs to it, or null. The early ones have negative numbers.
     */
    private static function currentCheck(array $state, int $now): ?int
    {
        $begin = $now - $state['started_at'] + self::TIMER_SLACK_MS;
        foreach (self::EARLY_CHECKS_MS as $index => $at) {
            if ($begin >= $at && $begin <= $at + self::EVIDENCE_MS) {
                return $index - count(self::EARLY_CHECKS_MS);
            }
        }
        $begin -= self::SETTLE_MS + self::WINDOW_MS;
        return $begin >= 0 && $begin % self::WINDOW_MS <= self::EVIDENCE_MS ? intdiv($begin, self::WINDOW_MS) : null;
    }

    /** Milliseconds until the instant at which every node checks this user next. */
    private static function nextCheck(array $state, int $now): int
    {
        $elapsed = $now - $state['started_at'];
        $first = self::SETTLE_MS + self::WINDOW_MS;
        // A timer that fires slightly early belongs to the instant it was set for.
        $after = $elapsed + self::TIMER_SLACK_MS;
        foreach ([...self::EARLY_CHECKS_MS, $first] as $at) {
            if ($at > $after) {
                return $at - $elapsed;
            }
        }
        return $first + (intdiv($after - $first, self::WINDOW_MS) + 1) * self::WINDOW_MS - $elapsed;
    }

    /**
     * Process a node's answers, retrying the users whose lock is held. Returns
     * false if some are still unprocessed when the shared wait budget runs out.
     *
     * @param int $sampled when the node read its connections, by the panel's clock, at the earliest
     * @param int $error how much later it can have been
     */
    public function answers(Server $node, array $answers, int $sampled, int $error): bool
    {
        $deadline = hrtime(true) + self::ANSWER_WAIT_MS * 1000000;
        $users = ServerService::getAvailableUsers($node, array_column($answers, 'user_id'))->keyBy('id');
        if (Server::where('parent_id', $node->id)->exists()) {
            $acceptsHeaders = self::configuredForProxyHeaders($node);
            $answers = array_map(static fn (array $answer) => [
                'live' => $acceptsHeaders ? array_values(array_intersect($answer['live'], $answer['proxy_live'] ?? [])) : [],
            ] + $answer, $answers);
        }
        while (true) {
            $answers = array_filter($answers, fn (array $answer) => !$this->answer(
                $node, $answer['user_id'], $answer['id'], $answer['sequence'], $sampled, $error, $answer['ips'], $answer['active'], $answer['live'],
                ($user = $users->get($answer['user_id'])) ? max(0, (int) $user->device_limit) : null
            ));
            if ($answers === []) {
                return true;
            }
            if (hrtime(true) >= $deadline) {
                return false;
            }
            usleep(20000);
        }
    }

    /**
     * Child nodes are entrances through a relay or CDN. Without PROXY headers
     * the relay's own connection looks like a client's, and stays open after
     * the client is gone.
     */
    private static function configuredForProxyHeaders(Server $node): bool
    {
        $network = data_get($node->protocol_settings, 'network_settings');
        $trusted = data_get($network, 'proxyProtocolTrustedIPs');
        // The node accepts a JSON boolean and a list of strings. An older
        // stored value such as "false" does not turn on PROXY headers.
        return data_get($network, 'acceptProxyProtocol') === true
            || (is_array($trusted) && $trusted !== [] && array_is_list($trusted)
                && array_filter($trusted, is_string(...)) === $trusted);
    }

    /** Returns false only when another request holds the user's lock. */
    private function answer(Server $node, int $userId, string $id, int $sequence, int $sampled, int $error, array $ips, array $active, array $live, ?int $limit): bool
    {
        $processed = false;
        $this->locked($userId, function () use ($node, $userId, $id, $sequence, $sampled, $error, $ips, $active, $live, $limit, &$processed) {
            $processed = true;
            $state = $this->load($userId);
            // A user this node may not serve says nothing about the account.
            if (!$state || $state['id'] !== $id || !isset($state['sources'][$node->id]) || $limit === null) {
                return;
            }
            if ($state['limit'] !== $limit) {
                // The batch lookup was before the lock. A simultaneous answer
                // may already have observed a newer limit.
                $user = ServerService::getAvailableUsers($node, [$userId])->first();
                if (!$user) {
                    return;
                }
                $limit = max(0, (int) $user->device_limit);
            }
            $bans = app(DeviceBanService::class);
            // Without a limit there is no conflict. One that is set again later
            // starts from nothing.
            if ($limit === 0 || $bans->activeDeadline($userId) !== null) {
                $this->forget($userId, $state);
                return;
            }

            $now = self::now();
            // What an answer shows is as old as its sample. It can arrive late.
            $seen = min($now, $sampled);
            // Commit this one user's live set through the regular sequence fence.
            // In particular, an older in-flight full report cannot restore it. If a
            // newer report overtook the answer, its IPs stand, but what the sample
            // showed about them is still true.
            app(DeviceStateService::class)->applyDeviceProbe($node->id, $userId, $ips, $sequence, $now - $seen);
            $uplink = [];
            foreach ($active as $entry) {
                $ip = DeviceStateService::normalizeIP($entry['ip']);
                $uplink[$ip] = max($uplink[$ip] ?? 0, $seen - (int) $entry['idle_ms']);
            }
            $sources = $bans->getAdmissionSources($userId);
            $state = self::underLimit($state, $limit, $now);
            $state = $this->noticeArrivals($state, $sources, $node->id, $limit, $now);
            if ($state['id'] !== $id) {
                $state['candidate'] = $this->candidate($state, $sources, $now);
                if ($state['candidate']) {
                    $sources[$state['candidate']['node']] ??= [];
                }
                $this->save($userId, $state, $sources, true);
                return;
            }
            $live = array_values(array_unique(array_map(DeviceStateService::normalizeIP(...), $live)));
            $state['answered'][$node->id] = max($state['answered'][$node->id] ?? 0, $seen);
            $state = self::record($state, $node->id, $seen, min($now, $seen + $error), $live, $uplink, $now);
            // A connected client is in use, whether or not it sends anything.
            foreach (array_fill_keys($live, $seen) + $uplink as $ip => $at) {
                $state['active'][$ip] = max($state['active'][$ip] ?? 0, $at);
            }
            $recent = static fn ($at) => $at >= $now - self::ACTIVE_MS && $at > ($state['since'] ?? 0);
            $state['active'] = array_filter($state['active'], $recent);
            // Not left over from the change: used, or still connected, long after it.
            $elapsed = $seen - $state['started_at'] + self::TIMER_SLACK_MS;
            foreach (($elapsed >= self::CONNECTED_MS ? array_fill_keys($live, $seen) : [])
                + array_filter($uplink, static fn ($at) => $at > $state['started_at'] + self::SETTLE_MS) as $ip => $at) {
                $state['settled'][$ip] = max($state['settled'][$ip] ?? 0, $at);
            }
            $state['settled'] = array_filter($state['settled'] ?? [], $recent);

            $confirmed = self::confirmed($state, $sources, $limit, $now);
            if ($confirmed !== []) {
                $bans->banConfirmedDevices($userId, $state['notify'], $limit, $confirmed);
                $this->forget($userId, $state);
                return;
            }

            // Past the residual time, an IP a legacy node still reports is in use.
            // Only observations from after that time count.
            $residual = $state['conflict_at'] + self::RESIDUAL_MS;
            if ($now >= $residual) {
                $left = $bans->getAdmissionSources($userId, max($residual, $state['since'] ?? 0));
                if (self::count($left) > $limit && !$this->allCapable(array_keys($left))) {
                    $bans->banConfirmedDevices($userId, $state['notify'], $limit, array_merge(...array_values($left)));
                    $this->forget($userId, $state);
                    return;
                }
            }

            $missing = $this->missingLegacy($state, $sources, $now);
            $candidate = $this->candidate($state, $sources, $now);
            if ($candidate && !self::online(self::slot($candidate), $sources)) {
                // An empty reply from B can precede the authorized connection.
                $sources[$candidate['node']] ??= [];
            } elseif ($missing === [] && self::count($sources) <= $limit) {
                $this->forget($userId, $state);
                return;
            }
            $state['candidate'] = $candidate;
            $state['disconnects'] = $this->disconnectLegacy($userId, $state, $sources, $limit, $now);
            $this->save($userId, $state, $sources, false);
        });
        return $processed;
    }

    /**
     * Have legacy nodes drop the user briefly once a newcomer is in use. A dead
     * connection disappears for good. A device still in use returns, and its IP
     * is then a new conflict (see forgetOrigin). Only nodes whose IPs predate
     * the conflict are asked, and only if they hold a single device between
     * them: one device can be connected to several nodes, but a second one
     * would be interrupted for nothing. The same goes for that device unless it
     * exceeds the limit together with those in use elsewhere: the newcomer can have left one of the handoff
     * nodes, and the legacy nodes' device would return while the connection it
     * left there is still open.
     *
     * @return array<int, array{until: int, tries: int}> the state's disconnects
     */
    private function disconnectLegacy(int $userId, array $state, array $sources, int $limit, int $now): array
    {
        $disconnects = $state['disconnects'];
        $legacy = array_filter($sources, fn (array $ips, int $nodeId) => $ips !== []
            && array_diff($ips, $state['origin'][$nodeId] ?? []) === []
            && !$this->allCapable([$nodeId]), ARRAY_FILTER_USE_BOTH);
        $others = array_diff_key($sources, $legacy);
        if (self::count($legacy) !== 1 || self::count($sources) <= $limit || self::count($others) > $limit) {
            return $disconnects;
        }
        $inUse = self::withSlot(self::inUse($state, $others, $now), self::reportedSlot($state['candidate'], $others));
        if (DeviceStateService::countDevices(array_merge($inUse, ...array_values($legacy))) <= $limit) {
            return $disconnects;
        }
        foreach (array_keys($legacy) as $nodeId) {
            $last = $disconnects[$nodeId] ?? ['until' => 0, 'tries' => 0];
            if ($last['tries'] >= self::DISCONNECT_TRIES || $now < $last['until'] + self::DISCONNECT_RETRY_MS) {
                continue;
            }
            $online = NodeSyncService::isNodeOnline($nodeId);
            $until = $now + ($online ? self::DISCONNECT_MS : self::DISCONNECT_REST_MS);
            $disconnects[$nodeId] = ['until' => $until, 'tries' => $last['tries'] + 1];
            Redis::zadd($this->disconnectKey($nodeId), $until, $userId);
            Redis::expire($this->disconnectKey($nodeId), self::STATE_TTL);
            if ($online) {
                NodeSyncService::push($nodeId, 'sync.devices', ['device_bans' => (object) [$userId => $until]]);
            }
            BestEffortLog::write('info', '[DeviceHandoff] Legacy node asked to drop a user', [
                'user_id' => $userId, 'node_id' => $nodeId, 'until_ms' => $until, 'ips' => $legacy[$nodeId],
            ]);
        }
        return $disconnects;
    }

    /**
     * Disconnects in effect on this node only. They use the node's ban format
     * but are not account bans.
     *
     * @return array<int, int> user ID => end, in Unix milliseconds
     */
    public function disconnects(int $nodeId): array
    {
        $key = $this->disconnectKey($nodeId);
        Redis::zremrangebyscore($key, '-inf', self::now());
        return array_map('intval', Redis::zrange($key, 0, -1, ['withscores' => true]));
    }

    /**
     * Users whose IPs a legacy node stopped reporting. If one of those IPs
     * returns, it is a new conflict rather than a leftover connection.
     *
     * @param list<int> $reported users whose IPs the report lists
     * @param list<int>|null $affected users the report is about, or null if about all
     */
    public function forgetOrigin(int $nodeId, array $reported, ?array $affected): void
    {
        if ($affected === [] || $this->allCapable([$nodeId])) {
            return;
        }
        $tracked = Redis::zrangebyscore($this->index($nodeId), '(' . self::now(), '+inf');
        foreach (array_diff($affected === null ? $tracked : array_intersect($tracked, $affected), $reported) as $id) {
            $this->locked((int) $id, function () use ($nodeId, $id) {
                $state = $this->load((int) $id);
                if ($state && ($state['origin'][$nodeId] ?? []) !== []) {
                    $state['origin'][$nodeId] = [];
                    $this->save((int) $id, $state, $state['sources'], false);
                }
            });
        }
    }

    /**
     * A legacy node cannot answer checks, but a device that moved away sends no
     * more uplink through it. Continued uplink there, while another reported IP
     * is active on a handoff node, shows two devices in use. Traffic is per user
     * rather than per IP, so it proves one device on the legacy node.
     *
     * @param array<int, array{0: int|float|string, 1: int|float|string}> $traffic user ID => [uplink, downlink], raw bytes
     */
    public function observeTraffic(Server $node, array $traffic): void
    {
        $traffic = array_filter($traffic, static fn (array $bytes) => (int) $bytes[0] > 0 || ($bytes[0] == 0 && (int) $bytes[1] > 0));
        if ($traffic === [] || $this->allCapable([$node->id])) {
            return;
        }
        foreach (Redis::zrangebyscore($this->index($node->id), '(' . self::now(), '+inf') as $id) {
            if (isset($traffic[$id])) {
                $this->locked((int) $id, fn () => $this->observeUplink($node, (int) $id, (int) $traffic[$id][0]));
            }
        }
    }

    private function observeUplink(Server $node, int $userId, int $bytes): void
    {
        $now = self::now();
        $state = $this->load($userId);
        $user = ServerService::getAvailableUsers($node, [$userId])->first();
        $limit = max(0, (int) ($user->device_limit ?? 0));
        $bans = app(DeviceBanService::class);
        if ($user) {
            $state = $this->rememberLimit($userId, $state, $limit, $now);
        }
        if (!$state || !$user || $bans->activeDeadline($userId) !== null) {
            return;
        }
        if ($bytes === 0) {
            // Downlink-only reports separate positive uplink totals even if a
            // node's IPs are temporarily missing while it reconnects.
            if (isset($state['reported'][$node->id])) {
                unset($state['reported'][$node->id]);
                $this->save($userId, $state, $state['sources'], false);
            }
            return;
        }
        $sources = $bans->getAdmissionSources($userId);
        if (self::count($sources) <= $limit) {
            return;
        }
        // A node that did not get the response reports the same traffic again,
        // together with what came since. The same uplink as in its last report
        // therefore shows no new one, also if that report was ignored.
        $resent = ($state['reported'][$node->id] ?? null) === $bytes;
        $state['reported'][$node->id] = $bytes;
        if ($resent || $now < $state['conflict_at'] + self::SETTLE_MS) {
            $this->save($userId, $state, $state['sources'], false);
            return;
        }
        // Traffic accumulates between reports, so the first one can predate the
        // IP change. It only marks the start of the interval the next one covers.
        $previous = $state['uplink'][$node->id] ?? 0;
        $state['uplink'][$node->id] = $now;
        $interval = max(180000, 3000 * (int) admin_setting('server_push_interval', 60));
        $legacy = $sources[$node->id] ?? [];
        if ($previous >= $now - $interval && $legacy !== []) {
            $proven = self::inUse($state, array_diff_key($sources, [$node->id => true]), $now);
            $proven = self::withSlot($proven, self::reportedSlot($state['candidate'], $sources));
            // The uplink could come from any of the node's IPs, so every one of
            // them must exceed the limit together with the proven IPs.
            $counts = array_map(static fn ($ip) => DeviceStateService::countDevices([...$proven, $ip]), $legacy);
            if (min($counts) > $limit) {
                $bans->banConfirmedDevices($userId, $node->id, $limit, [...$proven, ...$legacy]);
                $this->forget($userId, $state);
                return;
            }
        }
        $this->save($userId, $state, $state['sources'], false);
    }

    /**
     * The IPs of these nodes that are in use. A device that changed networks was
     * active on its earlier IP shortly before, so that does not count unless it
     * is the newcomer's or there is no other device it could have come from.
     *
     * @param array<int, list<string>> $sources
     * @return list<string>
     */
    private static function inUse(array $state, array $sources, int $now): array
    {
        $ips = array_values(array_unique(array_merge([], ...array_values($sources))));
        $newcomer = DeviceStateService::countDevices($ips) <= 1 ? $ips : self::slot($state['candidate'] ?? ['ip' => null]);
        return array_values(array_filter($ips, static fn ($ip) => max(
            $state['settled'][$ip] ?? 0, in_array($ip, $newcomer, true) ? $state['active'][$ip] ?? 0 : 0
        ) >= $now - self::ACTIVE_MS));
    }

    private static function count(array $sources): int
    {
        return DeviceStateService::countDevices(array_merge([], ...array_values($sources)));
    }

    private static function online(array $ips, array $sources): bool
    {
        return array_intersect($ips, array_merge([], ...array_values($sources))) !== [];
    }

    /** @return list<string> the IPs in these lists, each once */
    private static function ips(array $lists): array
    {
        return array_values(array_unique(array_merge([], ...array_values($lists))));
    }

    /** The candidate's addresses, which belong to one device. */
    private static function slot(array $candidate): array
    {
        return array_values(array_filter([$candidate['ip'], $candidate['also'] ?? null]));
    }

    /**
     * Whether $ip can be the candidate's address of the other family. It must
     * not raise the count. A node that reports it, or asks for it, while holding
     * other addresses but not the candidate's shows it is the earlier device's.
     */
    private static function companion(array $candidate, int $nodeId, string $ip, array $sources, array $reported): bool
    {
        if (count(self::slot($candidate)) > 1 || str_contains($ip, ':') === str_contains($candidate['ip'], ':')) {
            return false;
        }
        $without = array_map(static fn (array $ips) => array_diff($ips, [$ip]), $sources);
        foreach ($without as $id => $others) {
            $seen = in_array($ip, $reported[$id] ?? [], true) || ($id === $nodeId && $others !== []);
            if ($seen && !in_array($candidate['ip'], $others, true)) {
                return false;
            }
        }
        return self::count($sources) <= self::count($without);
    }

    /** When a check begins and ends, after the request. The first one is 0. */
    private static function checkTime(int $check): array
    {
        $begin = self::SETTLE_MS + self::WINDOW_MS + $check * self::WINDOW_MS - self::TIMER_SLACK_MS;
        return [$begin, $begin + self::EVIDENCE_MS];
    }

    /**
     * Add a sample to the evidence. It only ever grows, so the order in which
     * samples arrive does not matter.
     *
     * @param int $at when the sample was taken, at the earliest
     * @param int $until and at the latest
     * @param list<string> $live
     * @param array<string, int> $uplink IP => when it last sent, at the earliest
     */
    private static function record(array $state, int $nodeId, int $at, int $until, array $live, array $uplink, int $now): array
    {
        $start = $state['started_at'];
        // The check AFTER the fourth one can still carry its last uplink.
        $state['checks'] = array_filter(
            $state['checks'] ?? [],
            static fn (int $check) => $start + self::checkTime($check)[1] >= $now - self::LATE_MS - self::MIXED_CHECKS * self::WINDOW_MS,
            ARRAY_FILTER_USE_KEY
        );
        $check = (int) floor(($at - $start - self::checkTime(0)[0]) / self::WINDOW_MS);
        $end = $start + self::checkTime($check)[1];
        if ($check < 0 || $until > $end || $end < $now - self::LATE_MS || $at <= ($state['since'] ?? 0)) {
            return $state;
        }
        if ($live !== []) {
            sort($live);
            $samples = $state['checks'][$check]['live'][$nodeId] ?? [];
            $sample = ['ips' => $live, 'at' => $at, 'until' => $until];
            if (!in_array($sample, $samples, true)) {
                $samples[] = $sample;
                usort($samples, static fn (array $a, array $b) => [$a['at'], $a['until'], $a['ips']] <=> [$b['at'], $b['until'], $b['ips']]);
                $state['checks'][$check]['live'][$nodeId] = array_slice($samples, 0, self::SAMPLES_MAX);
            }
        }
        foreach ($uplink as $ip => $sent) {
            foreach ([$check, $check - 1] as $of) {
                // Not before the settle time, and after the end of the check before.
                $after = $start + ($of > 0 ? self::checkTime($of - 1)[1] : self::SETTLE_MS);
                if ($of >= 0 && $sent > max($after, $state['since'] ?? 0) && $sent + $until - $at <= $start + self::checkTime($of)[1]) {
                    $state['checks'][$of]['uplink'][$nodeId][$ip] = true;
                }
            }
        }
        return $state;
    }

    /**
     * Start over when the conditions change under which the evidence counts.
     * Nothing from before may be used again, in whatever form it is kept.
     */
    private static function withoutEvidence(array $state, int $now): array
    {
        return array_replace($state, ['checks' => [], 'active' => [], 'settled' => [], 'uplink' => [], 'since' => $now]);
    }

    /** What was seen under another limit does not show that this one is exceeded. */
    private static function underLimit(array $state, int $limit, int $now): array
    {
        if (($state['limit'] ?? $limit) !== $limit) {
            $state = self::withoutEvidence($state, $now);
        }
        return array_replace($state, ['limit' => $limit]);
    }

    /** Called with the user's lock held, including when the caller exits early. */
    private function rememberLimit(int $userId, ?array $state, int $limit, int $now): ?array
    {
        if ($limit === 0) {
            $this->forget($userId, $state);
            return null;
        }
        if ($state && $state['limit'] !== $limit) {
            $state = self::underLimit($state, $limit, $now);
            $this->save($userId, $state, $state['sources'], false);
        }
        return $state;
    }

    /**
     * The IPs of too many devices, if the evidence shows them.
     *
     * @return list<string>
     */
    private static function confirmed(array $state, array $sources, int $limit, int $now): array
    {
        $uplinks = [];
        $lastUplinkExcess = null;
        // The longer history can corroborate a mixed proof. Standalone checks
        // keep their original horizon, including uplink from the next check.
        $oldestEnd = $now - $state['started_at'] - self::LATE_MS - self::WINDOW_MS;
        ksort($state['checks']);
        foreach ($state['checks'] as $check => $evidence) {
            // A client that is still connected this long after the change is a
            // device of its own, in the first check that begins after it.
            [$begin, $end] = self::checkTime($check);
            $live = $end >= $oldestEnd && $begin + self::TIMER_SLACK_MS >= self::CONNECTED_MS ? $evidence['live'] ?? [] : [];
            $connected = self::exceeding([], $live, $state, $sources, $limit, timed: true);
            if ($connected === [] && $live !== [] && $end - self::WINDOW_MS >= $oldestEnd) {
                // A single staggered round can describe a network change. Use
                // it only for addresses also live on the same nodes in the
                // preceding round, which can already be the 65-second check.
                $repeated = [];
                foreach ($live as $nodeId => $samples) {
                    $earlier = self::ips(array_column($state['checks'][$check - 1]['live'][$nodeId] ?? [], 'ips'));
                    foreach ($samples as $sample) {
                        if ($ips = array_intersect($sample['ips'], $earlier)) {
                            $repeated[$nodeId][] = $ips;
                        }
                    }
                }
                $connected = self::exceeding([], $repeated, $state, $sources, $limit);
            }
            if ($connected !== []) {
                return $connected;
            }
            $uplink = [];
            foreach ($evidence['uplink'] ?? [] as $nodeId => $ips) {
                array_push($uplink, ...array_intersect(array_map('strval', array_keys($ips)), $sources[$nodeId] ?? []));
            }
            $uplinks[$check] = array_values(array_unique($uplink));
            if ($end < $oldestEnd) {
                continue;
            }
            $traffic = self::exceeding($uplinks[$check], [], $state, $sources, $limit);
            if ($traffic !== []) {
                if ($lastUplinkExcess === $check - 1) {
                    return $traffic;
                }
                $lastUplinkExcess = $check;
            }

            // In adjacent checks two live readings can come from the very
            // same ACK. Require the same uplink IPs and the same connected
            // clients on their nodes throughout the longer mixed proof.
            $first = $check - self::MIXED_CHECKS + 1;
            $common = $uplinks[$check];
            for ($i = $check - 1; $i >= $first && $common !== []; $i--) {
                $common = array_intersect($common, $uplinks[$i] ?? []);
            }
            if ($common !== []) {
                $rounds = [];
                for ($i = $first; $i <= $check; $i++) {
                    $rounds[] = $state['checks'][$i]['live'] ?? [];
                }
                $mixed = self::mixedExcess($common, self::persistentLive($rounds), $state, $sources, $limit);
                if ($mixed !== []) {
                    return $mixed;
                }
            }
        }
        return [];
    }

    /** A mixed proof needs both kinds of evidence in the family exceeding the limit. */
    private static function mixedExcess(array $uplink, array $live, array $state, array $sources, int $limit): array
    {
        if ($live === []) {
            return [];
        }
        // Either address of the reserved pair stands for both. Expand it
        // before splitting by family, including when its IPs are on different nodes.
        $slot = self::reportedSlot($state['candidate'], $sources);
        $traffic = DeviceStateService::ipsByFamily(self::withSlot($uplink, $slot));
        $choices = $eligible = [];
        foreach ($live as $node => $samples) {
            $held = $sources[$node] ?? [];
            $eligible[$node] = self::withSlot($held, $slot);
            foreach ($samples as $sample) {
                $seen = self::withSlot(array_intersect($sample, $held), $slot);
                foreach (DeviceStateService::ipsByFamily($seen) as $family => $ips) {
                    if ($ips !== [] && $traffic[$family] !== []) {
                        $choices[$family][$node][] = $ips;
                    }
                }
            }
        }
        ksort($choices);
        foreach ($choices as $family => $samples) {
            // If uplink already supplies enough addresses, a live IP of
            // the same family can occupy one place in the mixed proof.
            if (DeviceStateService::countDevices($traffic[$family]) > $limit) {
                ksort($samples);
                $nodeSamples = reset($samples);
                $proof = array_values(array_unique([...$traffic[$family], ...$nodeSamples[0]]));
                sort($proof);
                return $proof;
            }
            $proof = self::exceeding($traffic[$family], $samples, ['candidate' => null], $eligible, $limit);
            if ($proof !== []) {
                return $proof;
            }
        }
        return [];
    }

    /**
     * Each option contains IPs seen together in one sample on this node in
     * every round. Observations from different samples remain alternatives.
     */
    private static function persistentLive(array $rounds): array
    {
        $stable = [];
        foreach ($rounds[0] as $node => $first) {
            // One byte per address keeps the 16 x 16 intersections compact,
            // even at 4,096 IPs per sample. Only first-round IPs can survive.
            $ips = self::ips(array_column($first, 'ips'));
            sort($ips, SORT_STRING);
            $index = array_flip($ips);
            $empty = str_repeat("\0", count($ips));
            $sets = [];
            foreach ($rounds as $roundIndex => $round) {
                $next = [];
                foreach ($round[$node] ?? [] as $sample) {
                    $mask = $empty;
                    foreach ($sample['ips'] as $ip) {
                        if (isset($index[$ip])) {
                            $mask[$index[$ip]] = "\1";
                        }
                    }
                    if ($roundIndex === 0) {
                        $next[$mask] = count($sample['ips']);
                        continue;
                    }
                    foreach ($sets as $set) {
                        $common = $set & $mask;
                        if ($common !== $empty) {
                            $next[$common] = substr_count($common, "\1");
                        }
                    }
                }
                if ($next === []) {
                    continue 2;
                }
                // Prefer larger sets. On ties a 1 at an earlier (sorted) IP
                // wins. The same samples always give the same bounded result.
                krsort($next, SORT_STRING);
                arsort($next, SORT_NUMERIC);
                $sets = array_slice(array_keys($next), 0, self::SAMPLES_MAX);
            }
            foreach ($sets as $set) {
                $stable[$node][] = array_values(array_filter($ips, static fn ($i) => $set[$i] === "\1", ARRAY_FILTER_USE_KEY));
            }
        }
        return $stable;
    }

    /**
     * Whether the IPs exceed the limit together with those that were connected
     * in some sample of each node. A node's samples are alternatives: a device
     * can leave one IP and take another between them.
     *
     * @param list<string> $ips
     * @param array<int, list<list<string>|array{ips: list<string>, at: int, until: int}>> $live samples per node
     * @return list<string> the IPs, or none
     */
    private static function exceeding(array $ips, array $live, array $state, array $sources, int $limit, bool $timed = false): array
    {
        $slot = self::reportedSlot($state['candidate'], $sources);
        $union = static function (array $one, array $other) use ($slot): array {
            $union = self::withSlot(array_values(array_unique([...$one, ...$other])), $slot);
            sort($union);
            return $union;
        };
        $initial = $union($ips, []);
        if (DeviceStateService::countDevices($initial) > $limit) {
            return $initial;
        }
        $unions = [['ips' => $initial, 'at' => 0, 'until' => PHP_INT_MAX]];
        ksort($live);
        foreach ($live as $nodeId => $samples) {
            $next = [];
            foreach ($unions as $known) {
                if ($timed) {
                    // An unrelated node without a sample at this instant
                    // must not prevent the other nodes from proving sharing.
                    $next[$known['at'] . ':' . $known['until'] . ':' . implode(' ', $known['ips'])] = $known;
                }
                foreach ($samples as $sample) {
                    $at = $timed ? max($known['at'], $sample['at']) : 0;
                    $until = $timed ? min($known['until'], $sample['until']) : PHP_INT_MAX;
                    if ($at > $until) {
                        continue;
                    }
                    $one = $union($known['ips'], array_intersect($timed ? $sample['ips'] : $sample, $sources[$nodeId] ?? []));
                    if (DeviceStateService::countDevices($one) > $limit) {
                        return $one;
                    }
                    $next[$at . ':' . $until . ':' . implode(' ', $one)] = ['ips' => $one, 'at' => $at, 'until' => $until];
                }
            }
            usort($next, static fn (array $a, array $b) => (count($b['ips']) <=> count($a['ips']))
                ?: (($b['until'] - $b['at']) <=> ($a['until'] - $a['at']))
                ?: ($a['at'] <=> $b['at'])
                ?: ($a['ips'] <=> $b['ips']));
            $unions = [];
            foreach ($next as $one) {
                // One that another contains adds nothing.
                foreach ($unions as $larger) {
                    if ($larger['at'] <= $one['at'] && $larger['until'] >= $one['until'] && array_diff($one['ips'], $larger['ips']) === []) {
                        continue 2;
                    }
                }
                if (array_push($unions, $one) === self::UNIONS_MAX) {
                    break;
                }
            }
        }
        return [];
    }

    /** Whether the nodes holding the slot show that its device stopped using it. */
    private function slotIdle(array $state, array $candidate, array $reported, int $now): bool
    {
        $slot = self::slot($candidate);
        $nodes = array_keys(array_filter($reported, static fn (array $ips) => array_intersect($slot, $ips) !== []));
        if ($nodes === []) {
            return false;
        }
        // A legacy node never answers, so a slot it holds is never idle.
        foreach ($nodes as $nodeId) {
            if (($state['answered'][$nodeId] ?? 0) < $now - self::ANSWER_FRESH_MS) {
                return false;
            }
        }
        $used = array_map(static fn ($ip) => $state['active'][$ip] ?? 0, $slot);
        // Activity from before a change of conditions was forgotten.
        return max($candidate['allow_at'], $state['since'] ?? 0, ...$used) <= $now - self::IDLE_MS;
    }

    private static function reportedSlot(?array $candidate, array $sources): array
    {
        return $candidate ? array_intersect(self::slot($candidate), array_merge([], ...array_values($sources))) : [];
    }

    /** One of the candidate's addresses in use means its device is, which holds both. */
    private static function withSlot(array $proven, array $slot): array
    {
        return array_intersect($slot, $proven) === [] ? $proven : array_values(array_unique([...$proven, ...$slot]));
    }

    private function allCapable(array $nodeIds): bool
    {
        $values = Redis::mget(array_map($this->capability(...), $nodeIds));
        return array_filter($values, static fn ($value) => $value !== '1') === [];
    }

    /**
     * The panel can lose a legacy node's records without a report: they expire,
     * or its WebSocket reconnects. Until the node reports the IPs gone
     * (forgetOrigin) or the residual time passes, the same IPs can return as
     * leftovers, so the conflict is not over and the node stays tracked.
     *
     * @return array<int, array{}> node ID => no IPs
     */
    private function missingLegacy(array $state, array $sources, int $now): array
    {
        if ($now >= $state['conflict_at'] + self::RESIDUAL_MS) {
            return [];
        }
        $missing = array_filter(
            array_diff_key($state['origin'], $sources),
            fn (array $ips, int $nodeId) => $ips !== [] && !$this->allCapable([$nodeId]),
            ARRAY_FILTER_USE_BOTH
        );
        return array_fill_keys(array_keys($missing), []);
    }

    private function candidate(?array $state, array $sources, int $now): ?array
    {
        $candidate = $state['candidate'] ?? null;
        if ($candidate && ($candidate['reserve_until'] > $now
            || self::online(self::slot($candidate), $sources))) {
            return $candidate;
        }
        return null;
    }

    private function newState(array $sources, int $nodeId, int $now): array
    {
        return [
            'id' => (string) Str::uuid(), 'started_at' => $now, 'woken_at' => $now,
            // What samples showed in each check, from when on they count, under
            // which limit, and when each node last sampled.
            'checks' => [], 'since' => 0, 'limit' => null, 'answered' => [],
            // When the conflict began, the IPs each node reported then, the last
            // uplink report of each legacy node and the last activity of each IP,
            // at any time and once the change has settled.
            'conflict_at' => $now, 'origin' => $sources, 'uplink' => [], 'active' => [], 'settled' => [],
            // Uplink bytes in each legacy node's last report.
            'reported' => [],
            // Legacy node ID => end of its last disconnect and how many were sent.
            'disconnects' => [],
            // Every IP seen during the review.
            'known' => self::ips($sources),
            'sources' => $sources, 'candidate' => null, 'notify' => $nodeId,
        ];
    }

    /** Start the checks over. What is known of an unresolved conflict stays. */
    private function startOver(array $state, bool $unresolved, array $reported, array $sources, int $nodeId, int $now): array
    {
        return array_replace(
            $this->newState($state['sources'] ?? $sources, $nodeId, $now),
            ['origin' => $reported, 'known' => self::ips($sources), 'reported' => $state['reported'] ?? []],
            $unresolved ? array_intersect_key($state, [
                'conflict_at' => 1, 'origin' => 1, 'uplink' => 1, 'active' => 1, 'disconnects' => 1, 'since' => 1, 'known' => 1,
            ]) : []
        );
    }

    /**
     * A node that does not know of a conflict yet admits a device without
     * asking. It can have moved there just now, so what it left is given the
     * same time as after a request. Only an IP that is new to the review and
     * raises the count says so: one that reconnects, or the other address of a
     * device, does not.
     */
    private function noticeArrivals(array $state, array $sources, int $nodeId, int $limit, int $now): array
    {
        $online = self::ips($sources);
        $new = array_diff($online, $state['known']);
        if ($new === [] || count($state['known']) >= self::KNOWN_MAX) {
            return $state;
        }
        $known = [...$state['known'], ...array_values($new)];
        // Earlier addresses can rule out a return to a known IP, but they no
        // longer count towards the address families of the current conflict.
        $count = DeviceStateService::countDevices($online);
        if ($count > $limit && $count > DeviceStateService::countDevices(array_diff($online, $new))
            && $this->allCapable(array_keys(array_filter($sources, static fn (array $ips) => array_intersect($new, $ips) !== [])))) {
            $state = array_replace(
                $this->startOver($state, true, $sources, $sources, $nodeId, $now),
                array_intersect_key($state, ['candidate' => 1, 'limit' => 1])
            );
        }
        return array_replace($state, ['known' => $known]);
    }

    private function save(int $userId, array $state, array $sources, bool $wake): void
    {
        $now = self::now();
        $sources += $this->missingLegacy($state, $sources, $now);
        foreach (array_diff_key($state['sources'], $sources) as $id => $_) {
            Redis::zrem($this->index($id), $userId);
        }
        $state['sources'] = $sources;
        Redis::setex($this->key($userId), self::STATE_TTL, json_encode($state, JSON_THROW_ON_ERROR));
        foreach ($sources as $id => $_) {
            Redis::zadd($this->index($id), $now + self::STATE_TTL * 1000, $userId);
            Redis::expire($this->index($id), self::STATE_TTL);
            if ($wake && NodeSyncService::isNodeOnline($id)) {
                NodeSyncService::push($id, 'sync.devices', ['device_review' => true]);
            }
        }
    }

    private function forget(int $userId, ?array $state): void
    {
        if ($state) {
            Redis::del($this->key($userId));
            foreach ($state['sources'] as $id => $_) {
                Redis::zrem($this->index($id), $userId);
            }
        }
    }

    private function locked(int $userId, callable $callback): mixed
    {
        return Cache::store('redis')->lock("device:handoff:lock:{$userId}", 10)->get($callback);
    }

    private function load(int $userId): ?array
    {
        return self::decode(Redis::get($this->key($userId)));
    }

    /** An unreadable review is none, so that it stays that user's problem. */
    private static function decode(mixed $value): ?array
    {
        $state = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($state)) {
            return null;
        }
        // Not in reviews that an earlier version stored.
        $state += ['since' => 0, 'limit' => null, 'checks' => [], 'answered' => [], 'settled' => [], 'known' => [], 'reported' => [], 'candidate' => null];
        if (!self::wellFormed($state)) {
            return null;
        }
        // Earlier panels kept IPs without their sample times. Those readings
        // cannot establish overlap or strengthen a subsequent check.
        foreach ($state['checks'] as &$check) {
            foreach ($check['live'] ?? [] as $nodeId => $samples) {
                $check['live'][$nodeId] = array_values(array_filter($samples, static fn (array $sample) => !array_is_list($sample)));
            }
        }
        unset($check);
        return $state;
    }

    private static function wellFormed(array $state): bool
    {
        $all = static fn (callable $is) => static fn ($value) => is_array($value) && array_filter($value, static fn ($item) => !$is($item)) === [];
        $fields = static fn (array $fields) => static fn ($value) => is_array($value)
            && array_filter($fields, static fn (callable $is, $name) => !$is($value[$name] ?? null), ARRAY_FILTER_USE_BOTH) === [];
        $or = static fn (callable $is) => static fn ($value) => $value === null || $is($value);
        // Node IDs and numbers of checks.
        $byID = static fn (callable $is) => static fn ($value) => is_array($value) && $is($value)
            && array_filter(array_keys($value), is_string(...)) === [];
        $ips = $all(is_string(...));
        $sample = $fields(['ips' => $ips, 'at' => is_int(...), 'until' => is_int(...)]);
        $live = static fn ($value) => $ips($value) || ($sample($value) && $value['at'] >= 0 && $value['until'] >= $value['at']);
        $times = $all(is_int(...));
        return $fields([
            'id' => is_string(...), 'started_at' => is_int(...), 'woken_at' => is_int(...), 'since' => is_int(...),
            'limit' => $or(is_int(...)), 'conflict_at' => is_int(...), 'notify' => is_int(...),
            'checks' => $byID($all($fields([
                'live' => $or($byID($all($all($live)))), 'uplink' => $or($byID($all($all(is_bool(...))))),
            ]))),
            'answered' => $byID($times), 'uplink' => $byID($times), 'reported' => $byID($times), 'active' => $times, 'settled' => $times,
            'origin' => $byID($all($ips)), 'sources' => $byID($all($ips)), 'known' => $ips,
            'disconnects' => $byID($all($fields(['until' => is_int(...), 'tries' => is_int(...)]))),
            'candidate' => $or($fields([
                'node' => is_int(...), 'ip' => is_string(...), 'also' => $or(is_string(...)),
                'allow_at' => is_int(...), 'reserve_until' => is_int(...),
            ])),
        ])($state);
    }

    private function key(int $userId): string
    {
        return "device:handoff:user:{$userId}";
    }

    private function capability(int $nodeId): string
    {
        return "device:handoff:capability:{$nodeId}";
    }

    private function disconnectKey(int $nodeId): string
    {
        return "device:handoff:disconnect:{$nodeId}";
    }

    private function index(int $nodeId): string
    {
        return "device:handoff:node:{$nodeId}";
    }

    private static function now(): int
    {
        return now()->getTimestampMs();
    }
}
