<?php

namespace App\Services;


use App\Models\Payment;

class PaymentService
{
    public $method;
    protected $class;
    protected $config;
    protected $payment;

    public function __construct($method, $id = NULL, $uuid = NULL)
    {
        $this->method = $method;
        $this->class = '\\App\\Payments\\' . $this->method;
        // $method đến từ URL: kiểm trước khi autoloader ghép nó thành đường dẫn file
        if (!is_string($method) || !preg_match('/^[A-Za-z0-9_]+\z/', $method) || !class_exists($this->class)) abort(500, 'Không tìm thấy cổng thanh toán');
        if ($id) $payment = Payment::find($id)->toArray();
        if ($uuid !== NULL) {
            // Cấu hình phải đúng loại cổng ghi trên URL, nếu không cổng này sẽ xác minh bằng khoá của cổng khác
            $record = Payment::where('uuid', $uuid)->where('payment', $this->method)->first();
            if (!$record) abort(500, 'Không tìm thấy cổng thanh toán');
            $payment = $record->toArray();
        }
        $this->config = [];
        if (isset($payment)) {
            $this->config = $payment['config'];
            $this->config['enable'] = $payment['enable'];
            $this->config['id'] = $payment['id'];
            $this->config['uuid'] = $payment['uuid'];
            $this->config['notify_domain'] = $payment['notify_domain'];
        };
        $this->payment = new $this->class($this->config);
    }

    public function notify($params)
    {
        if (!$this->config['enable']) abort(500, 'Cổng thanh toán chưa được bật');
        return $this->payment->notify($params);
    }

    public function pay($order)
    {
        // custom notify domain name
        $notifyUrl = url("/api/v3/guest/payment/notify/{$this->method}/{$this->config['uuid']}");
        if ($this->config['notify_domain']) {
            $parseUrl = parse_url($notifyUrl);
            $notifyUrl = $this->config['notify_domain'] . $parseUrl['path'];
        }

        return $this->payment->pay([
            'notify_url' => $notifyUrl,
            'return_url' => $this->orderReturnUrl($order['trade_no']),
            'trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'user_id' => $order['user_id'],
            'order_id' => $order['order_id'] ?? ($order['id'] ?? null),
            'stripe_token' => $order['stripe_token'] ?? null
        ]);
    }

    public function form()
    {
        $form = $this->payment->form();
        $keys = array_keys($form);
        foreach ($keys as $key) {
            if (isset($this->config[$key])) $form[$key]['value'] = $this->config[$key];
        }
        return $form;
    }

    private function orderReturnUrl($tradeNo): string
    {
        $path = '/#/order/' . $tradeNo;
        $base = $this->splitFrontendBaseUrl((string)request()->headers->get('Origin', ''));
        return $base !== '' ? $base . $path : url($path);
    }

    /**
     * Tên miền giao diện khi frontend tách khỏi API. Chỉ nhận app_url hoặc webcon/CTV đang bật;
     * trả về chuỗi rỗng thì giữ cách tạo return_url cũ (tránh open redirect).
     */
    private function splitFrontendBaseUrl(string $origin): string
    {
        if (!preg_match('#\Ahttps?://([a-z0-9.\-]+|\[[0-9a-f:.]+\])(:[0-9]{1,5})?\z#i', $origin)) {
            return '';
        }

        $authority = $this->normalizeAuthority($origin);
        if ($authority === '' || $authority === $this->normalizeAuthority(request()->getSchemeAndHttpHost())) {
            return '';
        }

        $appUrl = rtrim(trim((string)config('zicboard.app_url')), '/');
        if ($appUrl !== '' && $authority === $this->normalizeAuthority($appUrl)) {
            return preg_match('#\Ahttps?://#i', $appUrl) ? $appUrl : $origin;
        }

        try {
            foreach (\App\Models\Staff::where('status', 1)->pluck('domain') as $domain) {
                if ($authority === $this->normalizeAuthority((string)$domain)) {
                    return $origin;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return '';
    }

    private function normalizeAuthority(string $url): string
    {
        // normalizeWebconDomain trả về host[:port]; bỏ cổng mặc định để so khớp với header Origin.
        return preg_replace('/:(80|443)\z/', '', \App\Utils\Helper::normalizeWebconDomain($url));
    }
}
