<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\DeviceBanService;
use App\Services\DeviceHandoffService;
use App\Services\DeviceStateService;
use App\Services\ServerService;
use App\Support\BestEffortLog;
use App\WebSocket\NodeWorker;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ServerController extends Controller
{
    // An account's IPs on one node. Both address families count towards the
    // same device limit, and a lowered limit leaves existing connections open.
    private const MAX_IPS = 4096;

    public function deviceHandoff(Request $request, DeviceHandoffService $handoff): JsonResponse
    {
        $node = $request->attributes->get('node_info');
        if (!$node instanceof Server) {
            return response()->json(['message' => 'A valid node is required'], 422);
        }
        if ($request->isMethod('GET')) {
            // The node tells the panel's time from now_ms when it answers.
            return response()->json(['checks' => $handoff->checks($node->id), 'now_ms' => now()->getTimestampMs()]);
        }
        // Laravel decodes both {} and [] to a PHP array. Keep the wire shape
        // for list validation, while validating the middleware-normalized values.
        $wire = $request->isJson() ? json_decode($request->getContent()) : null;
        $list = $request->exists('answers') ? 'answers' : 'local_ips';
        if (is_object($wire->$list ?? null)) {
            throw ValidationException::withMessages([$list => __('validation.list', ['attribute' => $list])]);
        }
        if ($request->exists('answers')) {
            $data = $request->validate([
                'answers' => 'required|list|max:128',
                'sampled_ms' => 'required|integer|min:1',
                'sampled_error_ms' => 'required|integer|min:0',
            ]);
            if (!$handoff->answers($node, self::validAnswers($data['answers'], $wire->answers ?? []), (int) $data['sampled_ms'], (int) $data['sampled_error_ms'])) {
                return response()->json(['message' => 'Some device checks are busy'], 503);
            }
            return response()->json(['checks' => []]);
        }
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'ip' => 'required|ip',
            'local_ips' => 'present|list|max:' . self::MAX_IPS,
            'local_ips.*' => 'required|ip',
            'ordered' => 'sometimes|boolean',
        ]);
        return response()->json($handoff->admit($node, $data['user_id'], $data['ip'], $data['local_ips'], (bool) ($data['ordered'] ?? false)));
    }

    /**
     * Each answer is about another user, so a malformed one is left out on its
     * own. A request without any valid answer is rejected.
     */
    private static function validAnswers(array $answers, array $wireAnswers): array
    {
        $valid = [];
        $errors = null;
        foreach ($answers as $index => $answer) {
            $validator = Validator::make(is_array($answer) ? $answer : [], [
                'user_id' => 'required|integer|min:1',
                'id' => 'required|uuid',
                'sequence' => 'required|integer|min:1',
                'ips' => 'present|list|max:' . self::MAX_IPS,
                'ips.*' => 'required|ip',
                'active' => 'present|list|max:' . self::MAX_IPS,
                'active.*.ip' => 'required|ip',
                'active.*.idle_ms' => 'required|integer|min:0',
                'live' => 'present|list|max:' . self::MAX_IPS,
                'live.*' => 'required|ip',
                'proxy_live' => 'sometimes|list|max:' . self::MAX_IPS,
                'proxy_live.*' => 'required|ip',
            ]);
            foreach (['ips', 'active', 'live', 'proxy_live'] as $field) {
                if (is_object($wireAnswers[$index]->$field ?? null)) {
                    $validator->after(static fn ($v) => $v->errors()->add($field, __('validation.list', ['attribute' => $field])));
                }
            }
            if ($validator->fails()) {
                $errors = $validator;
            } else {
                $valid[] = $validator->validated();
            }
        }
        if ($valid === []) {
            throw new ValidationException($errors);
        }
        if ($errors !== null) {
            BestEffortLog::write('warning', 'Ignored malformed device checks', ['count' => count($answers) - count($valid)]);
        }
        return $valid;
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
                'device_ban_duration_ms' => 'sometimes|integer|between:1000,86400000',
            ]);
            $bans->reportBans($node, $data['device_bans'], isset($data['device_ban_duration_ms']) ? (int) $data['device_ban_duration_ms'] : null);
        }

        return response()->json([
            'device_bans' => (object) $bans->activeBans($node),
            'device_ban_duration_ms' => DeviceBanService::durationMs(),
        ]);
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
                $request->boolean('device_full_snapshot'),
                $request->input('device_handoff_v1') === true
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
