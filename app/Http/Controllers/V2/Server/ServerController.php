<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\DeviceBanService;
use App\Services\DeviceHandoffService;
use App\Services\DeviceStateService;
use App\Services\ServerService;
use App\WebSocket\NodeWorker;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ServerController extends Controller
{
    public function deviceHandoff(Request $request, DeviceHandoffService $handoff): JsonResponse
    {
        $node = $request->attributes->get('node_info');
        if (!$node instanceof Server) {
            return response()->json(['message' => 'A valid node is required'], 422);
        }
        if ($request->isMethod('GET')) {
            return response()->json(['checks' => $handoff->checks($node->id)]);
        }
        if ($request->exists('answers')) {
            $data = $request->validate([
                'answers' => 'required|array|max:128',
                'answers.*.user_id' => 'required|integer|min:1',
                'answers.*.id' => 'required|uuid',
                'answers.*.sequence' => 'required|integer|min:1',
                'answers.*.ips' => 'present|array|max:256',
                'answers.*.ips.*' => 'required|ip',
                'answers.*.active' => 'present|array|max:256',
                'answers.*.active.*.ip' => 'required|ip',
                'answers.*.active.*.idle_ms' => 'required|integer|min:0',
                'answers.*.live' => 'present|array|max:256',
                'answers.*.live.*' => 'required|ip',
            ]);
            if (!$handoff->answers($node, $data['answers'])) {
                return response()->json(['message' => 'Some device checks are busy'], 503);
            }
            return response()->json(['checks' => $handoff->checks($node->id)]);
        }
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'ip' => 'required|ip',
            'local_ips' => 'present|array|max:256',
            'local_ips.*' => 'required|ip',
        ]);
        return response()->json($handoff->admit($node, $data['user_id'], $data['ip'], $data['local_ips']));
    }

    public function deviceBans(Request $request, DeviceBanService $bans): JsonResponse
    {
        $node = $request->attributes->get('node_info');
        if (!$node instanceof Server) {
            return response()->json(['message' => 'A valid node is required'], 422);
        }
        if ($request->isMethod('POST')) {
            $data = $request->validate([
                'device_bans' => 'required|array',
                'device_bans.*' => 'required|integer|min:1',
                'device_ban_duration_ms' => 'sometimes|integer|in:180000,300000',
            ]);
            $bans->reportBans($node, $data['device_bans'], (int) ($data['device_ban_duration_ms'] ?? DeviceBanService::LEGACY_DURATION_MS));
        }

        return response()->json(['device_bans' => (object) $bans->activeBans($node)]);
    }

    /**
     * server handshake api
     */
    public function handshake(Request $request): JsonResponse
    {
        $websocket = ['enabled' => false];

        if ((bool) admin_setting('server_ws_enable', 1) && Cache::has(NodeWorker::HEARTBEAT_CACHE_KEY)) {
            $customUrl = trim((string) admin_setting('server_ws_url', ''));

            if ($customUrl !== '') {
                $wsUrl = rtrim($customUrl, '/');
            } else {
                $wsScheme = $request->isSecure() ? 'wss' : 'ws';
                $wsUrl = "{$wsScheme}://{$request->getHttpHost()}/ws";
            }

            $websocket = [
                'enabled' => true,
                'ws_url' => $wsUrl,
            ];
        }

        $response = ['websocket' => $websocket];
        $node = $request->attributes->get('node_info');
        if ($node instanceof Server) {
            $supported = $request->boolean('device_handoff_v1');
            app(DeviceHandoffService::class)->rememberCapability($node->id, $supported);
            if ($supported) {
                $response['device_handoff_v1'] = true;
            }
        }
        if ($request->boolean('device_sequence_v1')) {
            $node = $request->attributes->get('node_info');
            if ($node && isset($node->id)) {
                $response['device_sequence_base'] = app(DeviceStateService::class)
                    ->reserveNodeSequence((int) $node->id);
            }
        }

        return response()->json($response);
    }

    /**
     * node report api - merge traffic + alive + status + metrics
     */
    public function report(Request $request): JsonResponse
    {
        $node = $request->attributes->get('node_info');

        ServerService::touchNode($node);

        $traffic = $request->input('traffic');
        if (is_array($traffic) && !empty($traffic)) {
            ServerService::processTraffic($node, $traffic);
        }

        $alive = $request->input('alive');
        if (is_array($alive)) {
            ServerService::processAlive(
                $node,
                $alive,
                (int) $request->input('device_sequence', 0),
                $request->boolean('device_full_snapshot')
            );
        }

        $online = $request->input('online');
        if (is_array($online) && !empty($online)) {
            ServerService::processOnline($node, $online);
        }

        $status = $request->input('status');
        if (is_array($status) && !empty($status)) {
            ServerService::processStatus($node, $status);
        }

        $metrics = $request->input('metrics');
        if (is_array($metrics) && !empty($metrics)) {
            ServerService::updateMetrics($node, $metrics);
        }

        return response()->json(['data' => true]);
    }
}
