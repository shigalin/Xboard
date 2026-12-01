<?php

namespace App\WebSocket;

use App\Models\Server;
use App\Services\DeviceBanService;
use App\Services\DeviceHandoffService;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use App\Support\BestEffortLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Workerman\Connection\TcpConnection;

class NodeEventHandlers
{
    /**
     * Handle pong heartbeat
     */
    public static function handlePong(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);
    }

    /**
     * Handle node status update
     */
    public static function handleNodeStatus(TcpConnection $conn, int $nodeId, array $data): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $nodeType = strtoupper($node->type);
        Cache::put(\App\Utils\CacheKey::get('SERVER_' . $nodeType . '_LAST_CHECK_AT', $nodeId), time(), 3600);
        ServerService::updateMetrics($node, $data);

        BestEffortLog::write('debug', "[WS] Node#{$nodeId} status updated");
    }

    /**
     * Handle device report from node
     * 
     * 数据格式: {"event": "report.devices", "data": {userId: [ip1, ip2, ...], ...}}
     */
    public static function handleDeviceReport(TcpConnection $conn, int $nodeId, array $data): void
    {
        $service = app(DeviceStateService::class);

        $sequence = max(0, (int) ($data['device_sequence'] ?? 0));
        $supportsHandoff = ($data['device_handoff_v1'] ?? null) === true;

        if (isset($data['devices']) && is_array($data['devices'])) {
            $data = $data['devices'];
        }

        $affectedUserIds = $service->syncNodeDevices($nodeId, $data, $sequence, true);
        if ($affectedUserIds === null) {
            BestEffortLog::write('debug', "[WS] Node#{$nodeId} ignored stale device report", ['sequence' => $sequence]);
            return;
        }

        if ($sequence > 0) {
            if ($supportsHandoff) {
                app(DeviceHandoffService::class)->rememberCapability($nodeId, true);
            }
            $deviceSequences = $conn->deviceSequences ?? [];
            $deviceSequences[$nodeId] = $sequence;
            $conn->deviceSequences = $deviceSequences;
        }

        Redis::sadd('device:push_pending_nodes', $nodeId);
        app(DeviceBanService::class)->checkReportedDevices($nodeId, $data, $affectedUserIds, true);
        BestEffortLog::write('debug', "[WS] Node#{$nodeId} applied device report", [
            'sequence' => $sequence,
            'reported_users' => count($data),
            'affected_users' => count($affectedUserIds),
        ]);
    }

    /**
     * Handle device state request from node
     */
    public static function handleDeviceRequest(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $users = ServerService::getAvailableUsers($node)
            ->where('device_limit', '>', 0);
        $userIds = $users->pluck('id')->toArray();

        $count = self::sendDeviceSnapshot($nodeId, $userIds);
        if ($count !== null) {
            BestEffortLog::write('debug', "[WS] Node#{$nodeId} requested devices, sent {$count} users");
        }
    }

    /**
     * Push device state to node
     */
    public static function pushDeviceStateToNode(int $nodeId): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $users = ServerService::getAvailableUsers($node)
            ->where('device_limit', '>', 0);
        $userIds = $users->pluck('id')->toArray();
        $count = self::sendDeviceSnapshot($nodeId, $userIds);
        if ($count !== null) {
            BestEffortLog::write('debug', "[WS] Pushed device state to node#{$nodeId}: {$count} users");
        }
    }

    private static function sendDeviceSnapshot(int $nodeId, array $userIds): ?int
    {
        $sourceNode = (NodeRegistry::get($nodeId)?->deviceSourcesV1 ?? false) ? $nodeId : null;
        $snapshot = app(DeviceBanService::class)->getDeviceSnapshot($userIds, $sourceNode);
        if (NodeRegistry::send($nodeId, 'sync.devices', ['users' => (object) $snapshot['users']] + $snapshot)) {
            return count($snapshot['users']);
        }
        if ($sourceNode !== null) {
            // A full Workerman queue can refuse even the small REST hint.
            Redis::sadd('device:push_pending_nodes', $nodeId);
        }
        return null;
    }

    /**
     * Push full config + users to newly connected node
     */
    public static function pushFullSync(TcpConnection $conn, Server $node): void
    {
        $nodeId = (int) $node->id;

        // Push config
        $config = ServerService::buildNodeConfig($node);
        NodeRegistry::send($nodeId, 'sync.config', [
            'config' => $config,
        ]);

        // Push users
        $users = ServerService::getAvailableUsers($node)->toArray();
        NodeRegistry::send($nodeId, 'sync.users', [
            'users' => $users,
        ]);

        BestEffortLog::write('info', "[WS] Full sync pushed to node#{$nodeId}", [
            'users' => count($users),
        ]);
    }
}
