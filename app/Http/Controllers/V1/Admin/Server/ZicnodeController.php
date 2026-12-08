<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Support\ServerLoadIps;
use App\Models\ServerZicnode;
use App\Services\Core\ProtectedFeatureService;
use App\Services\Core\RemoteTlsCertificate;
use Illuminate\Http\Request;

class ZicnodeController extends Controller
{
    public function save(Request $request)
    {
        $params = $request->validate([
            'group_id' => 'required',
            'route_id' => 'nullable|array',
            'name' => 'required',
            'parent_id' => 'nullable|integer',
            'host' => 'required',
            'listen_ip' => 'nullable',
            'port' => 'required',
            'server_port' => 'required',
            'protocol' => 'required|in:shadowsocks,vmess,vless,trojan,tuic,hysteria2,anytls',
            'tls' => 'required|in:0,1,2',
            'tls_settings' => 'nullable|array',
            'flow' => 'nullable|in:xtls-rprx-vision',
            'network' => 'required|in:tcp,ws,grpc,http,httpupgrade,xhttp',
            'network_settings' => 'nullable|array',
            'trusted_x_forwarded_for' => 'nullable|array|max:32',
            'trusted_x_forwarded_for.*' => 'nullable|string|max:255',
            'encryption' => 'nullable',
            'encryption_settings' => 'nullable|array',
            'disable_sni' => 'required|in:0,1',
            'udp_relay_mode' => 'nullable',
            'zero_rtt_handshake' => 'required|in:0,1',
            'congestion_control' => 'nullable',
            'cipher' => 'nullable',
            'up_mbps' => 'nullable|numeric',
            'down_mbps' => 'nullable|numeric',
            'obfs' => 'nullable',
            'obfs_password' => 'nullable',
            'padding_scheme' => 'nullable',
            'warp_settings' => 'nullable|array',
            'tags' => 'nullable|array',
            'load_ips' => 'nullable|array',
            'rate' => 'required',
            'show' => 'nullable|in:0,1',
            'check' => 'nullable|in:0,1',
            'sort' => 'nullable'
        ]);
        $params = ServerLoadIps::apply($params);
        $params = $this->normalizeTrustedXForwardedFor($params);

        $params = $this->normalizeImplicitTlsMode($params);

        $server = null;
        if ($request->input('id')) {
            $server = ServerZicnode::find($request->input('id'));
            if (!$server) {
                abort(500, 'Máy chủ không tồn tại');
            }
            $params = $this->preserveTlsSecrets($params, $server);
            $params = $this->preserveWarpSecrets($params, $server);
            $params = $this->dropStaleAutoCert($params, $server);
        }
        $params = $this->applyRemoteCertificate($params, $server);

        $params = $this->normalizeWarpSettings($params);
        $params = ProtectedFeatureService::sanitizeZicnodeTlsSettings($params);
        $params = (new ProtectedFeatureService())->prepareServerParams('zicnode', $params);

        // Admin v2board không biết WARP: /api/v1 không gửi thì giữ cấu hình đang lưu.
        if ($server && $request->is('api/v1/*') && !$request->exists('warp_settings')) {
            unset($params['warp_settings']);
        }

        if ($server) {
            try {
                $server->update($params);
            } catch (\Exception $e) {
                abort(500, 'Lưu thất bại');
            }
            return response([
                'data' => true
            ]);
        }

        if (!ServerZicnode::create($params)) {
            abort(500, 'Tạo thất bại');
        }
        return response([
            'data' => true
        ]);
    }

    private function normalizeTrustedXForwardedFor(array $params): array
    {
        // Không gửi trường này thì giữ nguyên giá trị đã lưu; gửi rỗng thì xóa.
        if (!array_key_exists('trusted_x_forwarded_for', $params)) {
            return $params;
        }
        $values = array_map(function ($value) {
            return trim((string)$value);
        }, (array)$params['trusted_x_forwarded_for']);
        $values = array_values(array_unique(array_filter($values, 'strlen')));
        $params['trusted_x_forwarded_for'] = $values ?: null;
        return $params;
    }

    private function applyRemoteCertificate(array $params, ?ServerZicnode $server): array
    {
        $existing = $server ? $server->getAttribute('tls_settings') : null;
        $existing = is_array($existing) ? $existing : [];
        $present = isset($params['tls_settings']) && is_array($params['tls_settings']);
        if (!$present && !RemoteTlsCertificate::isRemote($existing)) {
            return $params;
        }

        try {
            $params['tls_settings'] = RemoteTlsCertificate::apply(
                (int)$params['tls'],
                $present ? $params['tls_settings'] : [],
                $existing,
                (string)($params['host'] ?? '')
            );
        } catch (\RuntimeException $e) {
            abort(500, $e->getMessage());
        }
        return $params;
    }

    private function normalizeImplicitTlsMode(array $params): array
    {
        $params['tls'] = $this->normalizeTlsModeForProtocol($params['protocol'] ?? '', (int)($params['tls'] ?? 0));
        return $params;
    }

    private function effectiveTlsMode(array $params, ServerZicnode $server): int
    {
        return $this->normalizeTlsModeForProtocol(
            $params['protocol'] ?? $server->getAttribute('protocol') ?? '',
            (int)($params['tls'] ?? $server->getAttribute('tls') ?? 0)
        );
    }

    private function normalizeTlsModeForProtocol($protocol, int $tlsMode): int
    {
        $protocol = strtolower(trim((string)$protocol));
        if ($protocol === '') {
            return $tlsMode;
        }
        if ($protocol === 'shadowsocks') {
            return 0;
        }
        if ($tlsMode === 2) {
            return in_array($protocol, ['vless', 'anytls'], true) ? 2 : 1;
        }
        if ($this->zicnodeProtocolUsesNormalTls($protocol)) {
            return 1;
        }
        return $tlsMode;
    }

    private function zicnodeProtocolUsesNormalTls($protocol): bool
    {
        return in_array(strtolower(trim((string)$protocol)), ['trojan', 'hysteria', 'hysteria2', 'tuic', 'anytls'], true);
    }

    private function preserveTlsSecrets(array $params, ServerZicnode $server): array
    {
        $tlsSettingsKey = 'tls' . '_settings';
        $tlsMode = $this->effectiveTlsMode($params, $server);
        $secretKeys = [];

        $existing = $server->getAttribute($tlsSettingsKey);
        if (!is_array($existing)) {
            return $params;
        }

        $incoming = isset($params[$tlsSettingsKey]) && is_array($params[$tlsSettingsKey])
            ? $params[$tlsSettingsKey]
            : [];

        if ($tlsMode === 2) {
            $secretKeys = ['private' . '_key', 'ech' . '_key'];
        } elseif ($tlsMode === 1) {
            $secretKeys = ['auto_cert'];
            if (!array_key_exists('cert_mode', $incoming) && RemoteTlsCertificate::isRemote($existing)) {
                $secretKeys[] = 'cert_mode';
            }
            $certMode = $this->normalizedCertMode($incoming['cert_mode'] ?? $existing['cert_mode'] ?? '');
            if ($certMode === 'dns') {
                $secretKeys[] = 'dns' . '_env';
            }
        }

        foreach ($secretKeys as $key) {
            $incomingEmpty = !array_key_exists($key, $incoming)
                || $incoming[$key] === ''
                || $incoming[$key] === null
                || (is_array($incoming[$key]) && !$incoming[$key]);
            if (
                array_key_exists($key, $existing)
                && $incomingEmpty
            ) {
                $incoming[$key] = $existing[$key];
            }
        }

        $params[$tlsSettingsKey] = $incoming;
        return $params;
    }

    private function preserveWarpSecrets(array $params, ServerZicnode $server): array
    {
        $existing = $server->getAttribute('warp_settings');
        if (!is_array($existing)) {
            return $params;
        }

        $incoming = isset($params['warp_settings']) && is_array($params['warp_settings'])
            ? $params['warp_settings']
            : [];

        foreach (['private_key', 'token', 'account_id', 'device_id'] as $key) {
            $incomingEmpty = !array_key_exists($key, $incoming)
                || $incoming[$key] === ''
                || $incoming[$key] === null
                || (is_array($incoming[$key]) && !$incoming[$key]);
            if (array_key_exists($key, $existing) && $incomingEmpty) {
                $incoming[$key] = $existing[$key];
            }
        }

        $params['warp_settings'] = $incoming;
        return $params;
    }

    private function normalizeWarpSettings(array $params): array
    {
        $settings = isset($params['warp_settings']) && is_array($params['warp_settings'])
            ? $params['warp_settings']
            : [];

        $settings['enable'] = $this->boolish($settings['enable'] ?? false);
        if (!$settings['enable']) {
            $params['warp_settings'] = [];
            return $params;
        }

        $mode = strtolower($this->normalizedScalar($settings['mode'] ?? 'auto'));
        $settings['mode'] = in_array($mode, ['auto', 'manual'], true) ? $mode : 'auto';

        $failPolicy = strtolower($this->normalizedScalar($settings['fail_policy'] ?? 'direct'));
        $settings['fail_policy'] = in_array($failPolicy, ['direct', 'block'], true) ? $failPolicy : 'direct';

        $mtu = (int)($settings['mtu'] ?? 1280);
        $settings['mtu'] = $mtu > 0 ? $mtu : 1280;

        $domainStrategy = $this->normalizedScalar($settings['domain_strategy'] ?? 'ForceIPv4v6');
        $settings['domain_strategy'] = $domainStrategy !== '' ? $domainStrategy : 'ForceIPv4v6';

        if (isset($settings['addresses']) && is_string($settings['addresses'])) {
            $settings['addresses'] = array_values(array_filter(array_map('trim', explode(',', $settings['addresses']))));
        }
        if (isset($settings['reserved']) && is_string($settings['reserved'])) {
            $settings['reserved'] = array_values(array_filter(array_map('trim', explode(',', $settings['reserved'])), 'strlen'));
        }

        foreach ($settings as $key => $value) {
            if ($value === '' || $value === null || (is_array($value) && !$value)) {
                unset($settings[$key]);
            }
        }

        $params['warp_settings'] = $settings;
        return $params;
    }

    private function boolish($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int)$value === 1;
        }
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function dropStaleAutoCert(array $params, ServerZicnode $server): array
    {
        $tlsSettingsKey = 'tls' . '_settings';
        $existing = $server->getAttribute($tlsSettingsKey);
        $incoming = isset($params[$tlsSettingsKey]) && is_array($params[$tlsSettingsKey])
            ? $params[$tlsSettingsKey]
            : [];

        if ($this->effectiveTlsMode($params, $server) !== 1) {
            unset($incoming['auto_cert']);
            $params[$tlsSettingsKey] = $incoming;
            return $params;
        }

        if (!is_array($existing) || empty($incoming['auto_cert'] ?? $existing['auto_cert'] ?? null)) {
            return $params;
        }

        if (!$this->autoCertContextChanged($params, $server, $incoming, $existing)) {
            return $params;
        }

        unset($incoming['auto_cert']);
        $params[$tlsSettingsKey] = $incoming;
        return $params;
    }

    private function autoCertContextChanged(array $params, ServerZicnode $server, array $incoming, array $existing): bool
    {
        if ($this->effectiveTlsMode($params, $server) !== $this->effectiveTlsMode([], $server)) {
            return true;
        }

        if ($this->effectiveCertTarget($params, $server, $incoming) !== $this->effectiveCertTarget([], $server, $existing)) {
            return true;
        }

        if ($this->normalizedCertMode($incoming['cert_mode'] ?? '') !== $this->normalizedCertMode($existing['cert_mode'] ?? '')) {
            return true;
        }

        foreach (['cert_file', 'key_file'] as $key) {
            if ($this->normalizedScalar($incoming[$key] ?? '') !== $this->normalizedScalar($existing[$key] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function effectiveCertTarget(array $params, ServerZicnode $server, array $tlsSettings): string
    {
        $serverName = $this->firstServerName($tlsSettings);
        if ($serverName !== '') {
            return strtolower($serverName);
        }
        return strtolower($this->normalizedScalar($params['host'] ?? $server->getAttribute('host')));
    }

    private function firstServerName(array $tlsSettings): string
    {
        if (!empty($tlsSettings['server_names']) && is_array($tlsSettings['server_names'])) {
            foreach ($tlsSettings['server_names'] as $serverName) {
                $serverName = $this->normalizedScalar($serverName);
                if ($serverName !== '') {
                    return $serverName;
                }
            }
        }
        return $this->normalizedScalar($tlsSettings['server_name'] ?? $tlsSettings['serverName'] ?? '');
    }

    private function normalizedCertMode($value): string
    {
        $mode = strtolower($this->normalizedScalar($value));
        return $mode === '' ? 'auto' : $mode;
    }

    private function normalizedScalar($value): string
    {
        if (is_array($value)) {
            return trim(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        return trim((string)$value);
    }

    public function drop(Request $request)
    {
        $server = ServerZicnode::find($request->input('id'));
        if (!$server) {
            abort(500, 'Node không tồn tại');
        }
        return response([
            'data' => $server->delete()
        ]);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'show' => 'nullable|in:0,1',
            'check' => 'nullable|in:0,1',
        ]);

        $server = ServerZicnode::find($request->input('id'));
        if (!$server) {
            abort(500, 'Máy chủ không tồn tại');
        }

        try {
            $server->update($params);
        } catch (\Exception $e) {
            abort(500, 'Lưu thất bại');
        }
        return response([
            'data' => true
        ]);
    }

    public function copy(Request $request)
    {
        $server = ServerZicnode::find($request->input('id'));
        if (!$server) {
            abort(500, 'Máy chủ không tồn tại');
        }
        $server->show = 0;
        $server->check = 0;
        if (!ServerZicnode::create($server->toArray())) {
            abort(500, 'Sao chép thất bại');
        }

        return response([
            'data' => true
        ]);
    }
}
