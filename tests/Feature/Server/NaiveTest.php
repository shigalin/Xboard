<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V1\Client\ClientController;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class NaiveTest extends TestCase
{
    use RefreshDatabase;

    private function node(int $tls = 1): array
    {
        return [
            'type' => 'naive', 'name' => 'test-naive', 'host' => '192.0.2.1',
            'port' => '443', 'server_port' => 8443, 'rate' => 1,
            'protocol_settings' => ['tls' => $tls, 'tls_settings' => [
                'server_name' => 'edge.example.org', 'allow_insecure' => true,
                'ech' => ['enabled' => false, 'key' => 'never-export-this'],
            ]],
        ];
    }

    private function subscribe(string $flag, string $ua, array $nodes, array $query = [])
    {
        $user = ['id' => 42, 'uuid' => '11111111-1111-4111-8111-111111111111',
            'u' => 0, 'd' => 0, 'transfer_enable' => 100, 'expired_at' => null];
        $request = Request::create('/api/v1/client/subscribe', 'GET', ['flag' => $flag] + $query, [], [], ['HTTP_USER_AGENT' => $ua]);
        $response = app(ClientController::class)->doSubscribe($request, $user, $nodes);
        $this->assertStringNotContainsString('never-export-this', $response->getContent());
        return $response;
    }

    public function test_admin_accepts_only_the_two_tls_modes(): void
    {
        foreach ([0, 1, 2, -1] as $tls) {
            $data = $this->node($tls);
            $validator = Validator::make($data, ServerSave::create('/', 'POST', $data)->rules());
            if ($tls !== 0 && $tls !== 1) {
                $this->assertTrue($validator->fails());
                continue;
            }
            $server = Server::create($validator->validated())->fresh();
            $this->assertSame($tls, ServerService::buildNodeConfig($server)['tls']);
        }
    }

    public function test_native_export_uses_the_public_port_and_requested_node(): void
    {
        $other = array_replace($this->node(), ['name' => 'other', 'host' => 'other.example.org', 'port' => 444]);
        $response = $this->subscribe('naive', '', [$other, $this->node()], ['filter' => 'test-naive']);
        $config = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('socks://127.0.0.1:1080', $config['listen']);
        $this->assertSame('https://42:11111111-1111-4111-8111-111111111111@edge.example.org:443', $config['proxy']);
        $this->assertSame('MAP edge.example.org 192.0.2.1', $config['host-resolver-rules']);
        $this->assertSame(404, $this->subscribe('naive', '', [], [])->getStatusCode());
    }

    public function test_sing_box_gates_by_core_and_preserves_other_nodes(): void
    {
        $http = array_replace($this->node(), ['type' => 'http', 'name' => 'control-http', 'password' => 'test']);
        foreach ([
            ['sing-box/1.14.4', '', false],
            ['sing-box/1.14.4', 'Hiddify/2.0', false],
            ['sing-box', 'sing-box/1.14.6', false],
            ['sing-box', 'sing-box/1.13.0 with_naive_outbound', true],
            ['sing-box', 'SFM/1.0 (sing-box v1.14.4)', true],
            ['sing-box-naive', 'sing-box/1.12.0', false],
            ['sing-box-naive', 'sing-box/1.13.0-rc.1', false],
            ['sing-box-naive/1.13.0-rc.1', '', false],
            ['sing-box-naive', 'sing-box/1.13.0', true],
            ['sing-box-naive', '', true],
        ] as [$flag, $ua, $supported]) {
            $response = $this->subscribe($flag, $ua, [$this->node(), $http]);
            $proxies = collect(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['outbounds'])->keyBy('tag');
            $this->assertTrue($proxies->has('control-http'));
            $this->assertSame($supported, $proxies->has('test-naive'), $ua);
            if ($supported) {
                $node = $proxies['test-naive'];
                $this->assertSame('naive', $node['type']);
                $this->assertSame('42', $node['username']);
                $this->assertSame('11111111-1111-4111-8111-111111111111', $node['password']);
                $this->assertSame(443, $node['server_port']);
                $this->assertSame(['enabled' => true, 'server_name' => 'edge.example.org'], $node['tls']);
            }
        }
    }

    public function test_mihomo_uses_the_real_core_version_and_https_for_a_tls_terminator(): void
    {
        foreach (['clash.meta/v1.19.35' => false, 'mihomo/1.19.36' => true, 'clash-verge/v2.4' => false] as $ua => $supported) {
            $http = array_replace($this->node(), ['type' => 'http', 'name' => 'control', 'password' => 'test']);
            $response = $this->subscribe('meta', $ua, [$this->node(0), $http]);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertContains('control', array_column(Yaml::parse($response->getContent())['proxies'], 'name'));
            $proxy = collect(Yaml::parse($response->getContent())['proxies'])->firstWhere('name', 'test-naive');
            $this->assertSame($supported, $proxy !== null, $ua);
            if ($supported) {
                $this->assertSame('naive', $proxy['type']);
                $this->assertSame('https', $proxy['protocol']);
                $this->assertSame('42', $proxy['username']);
                $this->assertSame(443, $proxy['port']);
                $this->assertSame('edge.example.org', $proxy['sni']);
            }
        }
    }

    public function test_bad_legacy_node_cannot_replace_a_valid_backend(): void
    {
        $bad = array_replace($this->node(2), ['host' => 'invalid.example.org']);
        $response = $this->subscribe('naive', '', [$bad, $this->node(0)]);
        $config = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('MAP edge.example.org 192.0.2.1', $config['host-resolver-rules']);
    }

    public function test_no_compatible_nodes_does_not_return_an_empty_urltest(): void
    {
        $response = $this->subscribe('sing-box', 'sing-box/1.12.0', [$this->node()]);
        $this->assertSame(422, $response->getStatusCode());
        $snell = array_replace($this->node(), ['name' => 'other', 'type' => 'snell', 'protocol_settings' => ['version' => 6]]);
        $this->assertSame(422, $this->subscribe('sing-box', 'sing-box/1.13.0', [$snell, $this->node()])->getStatusCode());
        $this->assertSame(422, $this->subscribe('meta', 'mihomo/1.19.34', [$this->node()])->getStatusCode());
    }

    public function test_naive_names_respect_nodes_suffixes_and_template_groups(): void
    {
        $http = array_replace($this->node(), ['type' => 'http', 'name' => 'HK', 'password' => 'test']);
        $hk = array_replace($this->node(), ['name' => 'HK']);
        $suffix = array_replace($this->node(), ['name' => 'HK · Naive']);
        foreach ([[$http, $hk], [$hk, $http]] as $nodes) {
            $nodes = [...$nodes, $suffix, $hk, array_replace($hk, ['name' => '自动选择']), array_replace($hk, ['name' => 'direct'])];
            $sb = $this->subscribe('sing-box-naive', 'sing-box/1.13.0', $nodes);
            $out = collect(json_decode($sb->getContent(), true, 512, JSON_THROW_ON_ERROR)['outbounds']);
            $mh = $this->subscribe('meta', 'mihomo/1.19.36', $nodes);
            $yaml = Yaml::parse($mh->getContent());
            foreach ([
                [$out, 'tag', $out->firstWhere('type', 'urltest')['outbounds']],
                [collect($yaml['proxies']), 'name', collect($yaml['proxy-groups'])->firstWhere('type', 'url-test')['proxies']],
            ] as [$entries, $key, $members]) {
                $names = $entries->pluck($key)->all();
                $this->assertSame(array_values(array_unique($names)), $names);
                $this->assertSame('HK', $entries->firstWhere('type', 'http')[$key]);
                $this->assertContains('HK · Naive', $names);
                $this->assertNotContains('自动选择', $members);
                $this->assertEqualsCanonicalizing($entries->whereIn('type', ['naive', 'http'])->pluck($key)->all(), $members);
            }
        }
    }

    public function test_naive_cannot_take_a_snell_detour_tag(): void
    {
        $snell = array_replace($this->node(), ['name' => 'HK', 'type' => 'snell', 'protocol_settings' => [
            'version' => 6, 'psk_mode' => 'user',
            'shadow_tls' => ['enabled' => true, 'server' => 'example.org'],
        ]]);
        $tag = 'HK · ShadowTLS';
        foreach (['sing-box', 'sing-box-naive'] as $flag) {
            $response = $this->subscribe($flag, 'sing-box/1.14.4', [array_replace($this->node(), ['name' => $tag]), $snell]);
            $out = collect(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['outbounds']);
            $this->assertSame($tag, $out->firstWhere('type', 'snell')['detour']);
            $this->assertSame('shadowtls', $out->firstWhere('tag', $tag)['type']);
        }
    }

    public function test_naive_opt_in_does_not_export_xhttp_as_tcp(): void
    {
        $nodes = [$this->node()];
        foreach (['vmess', 'trojan'] as $type) {
            foreach (['xhttp', 'splithttp', 'tcp'] as $network) {
                $nodes[] = array_replace($this->node(), ['type' => $type, 'name' => "$type-$network",
                    'protocol_settings' => ['network' => $network, 'tls' => 1]]);
            }
        }
        foreach (['sing-box-naive', 'sing-box-naive/1.13.0', 'sing-box/1.13.0'] as $flag) {
            $response = $this->subscribe($flag, 'sing-box/1.13.0', $nodes);
            $tags = array_column(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['outbounds'], 'tag');
            foreach (['vmess', 'trojan'] as $type) {
                $this->assertContains("$type-tcp", $tags);
                $this->assertNotContains("$type-xhttp", $tags);
                $this->assertNotContains("$type-splithttp", $tags);
            }
        }
    }
}
