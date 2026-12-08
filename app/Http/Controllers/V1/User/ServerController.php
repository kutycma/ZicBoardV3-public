<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\User;
use App\Services\Core\ProtectedFeatureService;
use App\Services\ServerService;
use App\Services\SubscriptionService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    // Khóa chỉ phía máy chủ, không bao giờ trả cho người dùng.
    private const SERVER_ONLY_KEYS = [
        'private_key', 'privateKey', 'secret_key', 'secretKey', 'license_key', 'mldsa65Seed',
        'ech_key', 'tls_cert', 'tls_key', 'cert_file', 'key_file', 'certificates',
        'certificateFile', 'keyFile', 'provider', 'dns_env', 'cert_email', 'acme_email',
        'token', 'account_id', 'device_id',
        'warp_settings', 'trusted_x_forwarded_for', 'load_ips', 'load_ip_online', 'install_command'
    ];

    public function fetch(Request $request)
    {
        if ($request->is('api/v1/*')) {
            return $this->legacyFetch($request);
        }

        $eTag = sha1('hwid-protected');
        if (strpos((string)$request->header('If-None-Match'), $eTag) !== false ) {
            abort(304);
        }

        return response([
            'data' => []
        ])->header('ETag', "\"{$eTag}\"");
    }

    // Danh sách node kiểu v2board cho app/theme cũ, theo gói chính của người dùng.
    private function legacyFetch(Request $request)
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }

        $servers = [];
        $subscriptionService = new SubscriptionService();
        $subscription = $subscriptionService->getPrimaryForUser($user);
        // Gói cấm lộ link thuê bao thì cũng không trả node, như với uuid/token.
        if ($subscription && $subscriptionService->isAvailable($subscription)
            && Helper::canExposeSubscribeUrl($subscription->plan_id ? Plan::find($subscription->plan_id) : null, $request)
        ) {
            $user = $subscriptionService->applyToUser($user, $subscription);
            foreach ((new ServerService())->getAvailableServers($user) as $server) {
                $servers[] = $this->toLegacyServer($server);
            }
        }

        $eTag = sha1(json_encode(array_column($servers, 'cache_key')));
        if (strpos((string)$request->header('If-None-Match'), $eTag) !== false) {
            abort(304);
        }

        return response([
            'data' => $servers
        ])->header('ETag', "\"{$eTag}\"");
    }

    private function toLegacyServer(array $server): array
    {
        // Bộ lọc dùng chung trước, rồi chặn thêm những khóa nó không bao quát (load IP, ss/vmess).
        $server = $this->stripServerOnlyKeys(ProtectedFeatureService::redactServerSecrets($server));

        foreach (['tls_settings', 'tlsSettings'] as $field) {
            // Lỗi xin chứng chỉ có thể chứa đường dẫn hoặc thông tin nhà cung cấp DNS.
            if (isset($server[$field]['auto_cert']['error'])) {
                unset($server[$field]['auto_cert']['error']);
            }
        }

        // App v2board cũ chỉ biết node hợp nhất dưới tên v2node.
        if (($server['type'] ?? '') === 'zicnode') {
            $server['type'] = 'v2node';
            $server['cache_key'] = "v2node-{$server['id']}-{$server['updated_at']}-{$server['is_online']}";
        }

        return $server;
    }

    private function stripServerOnlyKeys(array $value): array
    {
        foreach ($value as $key => $child) {
            if (in_array((string)$key, self::SERVER_ONLY_KEYS, true)) {
                unset($value[$key]);
                continue;
            }
            if (is_array($child)) {
                $value[$key] = $this->stripServerOnlyKeys($child);
            }
        }
        return $value;
    }
}
