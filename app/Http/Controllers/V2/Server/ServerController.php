<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use App\Services\Core\ProtectedFeatureService;
use App\Services\Server\NodeConfigBuilder;
use App\Support\ServerLoadIpOnline;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    private $nodeInfo;
    private $nodeId;
    private $serverService;

    public function __construct(Request $request)
    {
        $token = $request->input('token');

        // token trống (nghiệp vụ lỗi, không ném exception)
        if (empty($token)) {
            $this->fail($request, 'Thiếu token', 'token is null');
        }

        // token lỗi
        if (!is_string($token) || !hash_equals((string)config('zicboard.server_token'), (string)$token)) {
            $this->fail($request, 'Token không hợp lệ', 'token is error');
        }

        $this->nodeId = $request->input('node_id');
        $this->serverService = new ServerService();
        $this->nodeInfo = $this->serverService->getServer($this->nodeId, "zicnode");

        // Node không tồn tại
        if (!$this->nodeInfo) {
            $this->fail($request, 'Máy chủ không tồn tại', 'server is not exist');
        }
    }

    // /api/v2 trả lỗi đúng như v2board; /api/v3 giữ định dạng của ZicBoard.
    private function fail(Request $request, string $message, string $legacyMessage)
    {
        $legacy = $request->is('api/v2/*');
        response()->json([
            'status' => $legacy ? 'fail' : 'Thất bại',
            'message' => $legacy ? $legacyMessage : $message
        ], 200)->send();
        exit;
    }

    // Backend lấy cấu hình
    public function config(Request $request)
    {
        ServerLoadIpOnline::recordSeen($request, $this->nodeInfo, 'zicnode');

        $routes = $this->nodeInfo['route_id']
            ? $this->serverService->getRoutes($this->nodeInfo['route_id'])->toArray()
            : null;
        $baseConfig = [
            'panel' => 'zicboard',
            'node_type' => 'zicnode',
            'push_interval' => (int)config('zicboard.server_push_interval', 60),
            'pull_interval' => (int)config('zicboard.server_pull_interval', 60),
            'node_report_min_traffic' => (int)config('zicboard.server_node_report_min_traffic', 0),
            'device_online_min_traffic' => (int)config('zicboard.server_device_online_min_traffic', 0)
        ];

        $server = $this->nodeInfo->toArray();
        $server['type'] = 'zicnode';
        if (ProtectedFeatureService::serverUsesProtected($server)) {
            $response = (new ProtectedFeatureService())->nodeConfig(
                'zicnode',
                $this->nodeInfo->toArray(),
                $baseConfig,
                $routes
            );
        } else {
            $response = (new NodeConfigBuilder())->build('zicnode', $this->nodeInfo, $baseConfig, $routes);
        }

        if ($request->is('api/v2/*')) {
            $response = $this->legacyConfig($response, $baseConfig, $routes);
        }

        $rsp = json_encode($response);
        $eTag = sha1($rsp);

        // Không dùng abort(304) để tránh nhánh exception
        if ($request->header('If-None-Match') === $eTag) {
            return response('', 304)->header('ETag', "\"{$eTag}\"");
        }

        return response($response)->header('ETag', "\"{$eTag}\"");
    }

    // Đọc được cả khi cột chưa tồn tại hoặc model chưa cast sang mảng.
    private function trustedForwardedFor()
    {
        $value = $this->nodeInfo->getAttribute('trusted_x_forwarded_for');
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            return null;
        }
        $value = array_values(array_filter($value, function ($item) {
            return is_string($item) && $item !== '';
        }));
        return $value ?: null;
    }

    // Đúng hình dạng /api/v2/server/config của v2board mà node v2node đọc.
    private function legacyConfig(array $config, array $baseConfig, ?array $routes = null): array
    {
        $node = $this->nodeInfo;
        $value = function (string $key) use ($config, $node) {
            return array_key_exists($key, $config) ? $config[$key] : $node->getAttribute($key);
        };
        $tls = (int)$value('tls');
        $cipher = $value('cipher');
        $upMbps = (int)$value('up_mbps');
        $downMbps = (int)$value('down_mbps');

        $response = [
            'listen_ip' => $value('listen_ip'),
            'server_port' => (int)$value('server_port'),
            'network' => $value('network'),
            'network_settings' => $this->arrayOrNull($value('network_settings')),
            'trusted_x_forwarded_for' => $this->trustedForwardedFor(),
            'protocol' => $value('protocol'),
            'tls' => $tls,
            'tls_settings' => $this->legacyTlsSettings($this->arrayOrNull($value('tls_settings')), $tls),
            'encryption' => $value('encryption'),
            'encryption_settings' => $this->arrayOrNull($value('encryption_settings')),
            'flow' => $value('flow'),
            'cipher' => $cipher,
            'congestion_control' => $value('congestion_control'),
            'zero_rtt_handshake' => $value('zero_rtt_handshake') ? true : false,
            'up_mbps' => $upMbps,
            'down_mbps' => $downMbps,
            'obfs' => $value('obfs'),
            'obfs_password' => $value('obfs_password'),
            'padding_scheme' => $this->arrayOrNull($value('padding_scheme'))
        ];

        if ($cipher === '2022-blake3-aes-128-gcm') {
            $response['server_key'] = Helper::getServerKey($node->created_at, 16);
        }
        if ($cipher === '2022-blake3-aes-256-gcm') {
            $response['server_key'] = Helper::getServerKey($node->created_at, 32);
        }

        $response['ignore_client_bandwidth'] = $upMbps === 0 && $downMbps === 0;
        $response['base_config'] = [
            'push_interval' => $baseConfig['push_interval'],
            'pull_interval' => $baseConfig['pull_interval'],
            'node_report_min_traffic' => $baseConfig['node_report_min_traffic'],
            'device_online_min_traffic' => $baseConfig['device_online_min_traffic']
        ];
        if ($routes !== null) {
            $response['routes'] = $routes;
        }

        return $response;
    }

    // Go không đọc được [] hay giá trị rỗng vào struct, nên trả null như v2board.
    private function arrayOrNull($value)
    {
        if ($value instanceof \stdClass) {
            $value = json_decode(json_encode($value), true);
        } elseif (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_array($value) && $value ? $value : null;
    }

    private function legacyTlsSettings($settings, int $tls)
    {
        if ($settings === null) {
            return null;
        }

        // v2node đọc các trường này dạng chuỗi (xver có tag ",string").
        $stringKeys = ['server_name', 'dest', 'server_port', 'short_id', 'private_key', 'mldsa65Seed',
            'xver', 'cert_mode', 'cert_file', 'key_file', 'provider', 'dns_env'];
        foreach ($stringKeys as $key) {
            if (isset($settings[$key]) && is_scalar($settings[$key])) {
                $settings[$key] = (string)$settings[$key];
            }
        }
        if (isset($settings['xver']) && !ctype_digit($settings['xver'])) {
            unset($settings['xver']);
        }
        if (isset($settings['reject_unknown_sni'])) {
            $settings['reject_unknown_sni'] = filter_var($settings['reject_unknown_sni'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }

        // cert_mode "auto" chỉ ZicNode hiểu; đổi sang chế độ v2node có sẵn.
        if ($tls === 1 && strtolower((string)($settings['cert_mode'] ?? '')) === 'auto') {
            if (empty($settings['server_name']) && empty($settings['server_names'])) {
                $settings['server_name'] = (string)$this->nodeInfo->host;
            }
            $target = (string)($settings['server_names'][0] ?? $settings['server_name'] ?? '');
            if (!empty($settings['provider']) && !empty($settings['dns_env'])) {
                $settings['cert_mode'] = 'dns';
                $settings['dns_env'] = implode(',', preg_split('/[\r\n,]+/', $settings['dns_env'], -1, PREG_SPLIT_NO_EMPTY));
            } elseif (!empty($settings['allow_insecure']) || filter_var($target, FILTER_VALIDATE_IP)) {
                $settings['cert_mode'] = 'self';
            } else {
                $settings['cert_mode'] = 'http';
            }
        }
        unset($settings['self_fallback'], $settings['auto_cert']);

        return $settings ?: null;
    }
}
