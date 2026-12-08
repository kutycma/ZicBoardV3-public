<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManageController extends Controller
{
    public function getNodes(Request $request)
    {
        $serverService = new ServerService();
        $servers = $serverService->getAllServers();
        // Admin v2board chỉ biết node hợp nhất dưới tên v2node (sort đã nhận khóa này).
        if ($request->is('api/v1/*')) {
            foreach ($servers as $k => $server) {
                if ($server['type'] === 'zicnode') {
                    $servers[$k]['type'] = 'v2node';
                }
            }
        }
        return response([
            'data' => $servers
        ]);
    }

    public function sort(Request $request)
    {
        ini_set('post_max_size', '5m');
        $params = $request->only(
            'shadowsocks',
            'vmess',
            'vless',
            'trojan',
            'tuic',
            'hysteria',
            'anytls',
            'zicnode',
            'v2node'
        ) ?? [];
        if (empty($params)) {
            $params = [
                'shadowsocks' => $_POST['shadowsocks'] ?? null,
                'vmess'       => $_POST['vmess'] ?? null,
                'vless'       => $_POST['vless'] ?? null,
                'trojan'      => $_POST['trojan'] ?? null,
                'tuic'        => $_POST['tuic'] ?? null,
                'hysteria'    => $_POST['hysteria'] ?? null,
                'anytls'      => $_POST['anytls'] ?? null,
                'zicnode'     => $_POST['zicnode'] ?? null,
                'v2node'      => $_POST['v2node'] ?? null,
            ];
        }
        $modelMap = [
            'zicnode' => 'App\\Models\\ServerZicnode',
            'v2node' => 'App\\Models\\ServerZicnode',
        ];
        DB::beginTransaction();
        foreach ($params as $k => $v) {
            if (!$v) continue;
            $model = $modelMap[$k] ?? 'App\\Models\\Server' . ucfirst($k);
            foreach($v as $id => $sort) {
                if (!$model::find($id)->update(['sort' => $sort])) {
                    DB::rollBack();
                    abort(500, 'Lưu thất bại');
                }
            }
        }
        DB::commit();
        return response([
            'data' => true
        ]);
    }
}
