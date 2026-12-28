<?php

namespace App\Protocols;

use App\Models\Server;
use App\Support\AbstractProtocol;
use App\Utils\Helper;

class Naive extends AbstractProtocol
{
    public $flags = ['naive', 'naiveproxy'];
    public $allowedProtocols = [Server::TYPE_NAIVE];

    // Reserve existing names first so a Naive node cannot displace a later node
    // or a template group. Allocate names before building group references.
    public static function disambiguate(array &$nodes, string $key, array $reserved, ?string $appName = null): void
    {
        $used = array_fill_keys($reserved, true);
        $pending = [];
        foreach ($nodes as $index => $node) {
            $name = $node[$key];
            if ($appName !== null) {
                $name = str_replace('$app_name', $appName, $name);
            }
            if ($node['type'] === Server::TYPE_NAIVE) {
                $pending[$index] = $name;
            } else {
                $used[$name] = true;
            }
        }
        $reserved = $used + array_fill_keys($pending, true);
        $next = [];
        foreach ($pending as $index => $name) {
            if (isset($used[$name])) {
                $number = $next[$name] ?? 1;
                do {
                    $candidate = $name . ' · Naive' . ($number === 1 ? '' : ' ' . $number);
                    $number++;
                } while (isset($reserved[$candidate]));
                $next[$name] = $number;
                $nodes[$index][$key] = $candidate;
                $reserved[$candidate] = true;
            }
            $used[$name] = true;
        }
    }

    // A native proxy list is a chain, so export only the first matching endpoint.
    public function handle()
    {
        foreach ($this->servers as $server) {
            $endpoint = self::endpoint($this->user, $server);
            if (!$endpoint) {
                continue;
            }
            $name = $endpoint['server_name'] ?: $endpoint['host'];
            $config = [
                'listen' => 'socks://127.0.0.1:1080',
                'proxy' => sprintf('https://%s:%s@%s:%d', $endpoint['username'],
                    rawurlencode($endpoint['password']), Helper::wrapIPv6($name), $endpoint['port']),
            ];
            if (strcasecmp($name, $endpoint['host']) !== 0) {
                $config['host-resolver-rules'] = 'MAP ' . $name . ' ' . Helper::wrapIPv6($endpoint['host']);
            }
            return response()->json($config)->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['error' => 'No matching Naive node'], 404);
    }

    // Public TLS is required even when a frontend terminates it before xboard-node.
    public static function endpoint($user, array $server): ?array
    {
        $id = filter_var($user['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $password = $user['uuid'] ?? null;
        $port = filter_var($server['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $host = $server['host'] ?? null;
        if (!$id || !is_string($password) || $password === '' || !$port || !is_string($host)) {
            return null;
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        $tls = data_get($server, 'protocol_settings.tls', 0);
        if (!in_array($tls, [0, 1, '0', '1'], true)) {
            return null;
        }
        $name = data_get($server, 'protocol_settings.tls_settings.server_name');
        if ((!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
            || ($name !== null && $name !== '' && (!is_string($name) || !filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))) {
            return null;
        }

        return ['host' => $host, 'port' => $port, 'username' => (string) $id, 'password' => $password, 'server_name' => $name];
    }
}
