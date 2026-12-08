<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthForget;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\Passport\AuthRegister;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\User;
use App\Services\AuthService;
use App\Services\SubscriptionService;
use App\Services\UserDeviceService;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use ReCaptcha\ReCaptcha;

class AuthController extends Controller
{
    // Tăng nguyên tử và trả về số lần thử tính cả lần này; phải gọi trước khi so mã/mật khẩu
    private function hitAttemptCounter(string $key, int $ttl): int
    {
        $ttl = max(1, $ttl);
        $created = Cache::add($key, 0, $ttl);
        $attempts = (int)Cache::increment($key);
        // Key hết hạn giữa add và increment sẽ được tạo lại không có TTL
        if (!$created && $attempts === 1) {
            Cache::put($key, 1, $ttl);
        }
        return $attempts;
    }

    public function register(AuthRegister $request)
    {
        if ((int)config('zicboard.register_limit_by_ip_enable', 0)) {
            $registerCountByIP = Cache::get(CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip())) ?? 0;
            if ((int)$registerCountByIP >= (int)config('zicboard.register_limit_count', 3)) {
                abort(500, __('Register frequently, please try again after :minute minute', [
                    'minute' => config('zicboard.register_limit_expire', 60)
                ]));
            }
        }
        if ((int)config('zicboard.recaptcha_enable', 0)) {
            $recaptcha = new ReCaptcha(config('zicboard.recaptcha_key'));
            $recaptchaResp = $recaptcha->verify($request->input('recaptcha_data'));
            if (!$recaptchaResp->isSuccess()) {
                abort(500, __('Invalid code is incorrect'));
            }
        }
        if ((int)config('zicboard.email_whitelist_enable', 0)) {
            if (!Helper::emailSuffixVerify(
                $request->input('email'),
                config('zicboard.email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT))
            ) {
                abort(500, __('Email suffix is not in the Whitelist'));
            }
        }
        if ((int)config('zicboard.email_gmail_limit_enable', 0)) {
            $prefix = explode('@', $request->input('email'))[0];
            if (strpos($prefix, '.') !== false || strpos($prefix, '+') !== false) {
                abort(500, __('Gmail alias is not supported'));
            }
        }
        if ((int)config('zicboard.stop_register', 0)) {
            abort(500, __('Registration has closed'));
        }
        if ((int)config('zicboard.invite_force', 0)) {
            if (empty($request->input('invite_code'))) {
                abort(500, __('You must use the invitation code to register'));
            }
        }
        $email = $request->input('email');
        $cacheKeyEmail = strtolower($email);
        if ((int)config('zicboard.email_verify', 0)) {
            $inputCode = $request->input('email_code');
            if (empty($inputCode)) {
                abort(500, __('Email verification code cannot be empty'));
            }
            // Key riêng, không ảnh hưởng luồng quên mật khẩu
            $codeLimitKey = CacheKey::get('REGISTER_CODE_LIMIT', $cacheKeyEmail);
            if ($this->hitAttemptCounter($codeLimitKey, 300) > 3) {
                abort(500, __('Register failed'));
            }
            // Giao diện gửi mã dạng số khi dùng JSON
            if (is_int($inputCode)) {
                $inputCode = (string)$inputCode;
            }
            $cachedCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
            if (!is_string($inputCode) || $cachedCode === null || $cachedCode === '' || !hash_equals((string)$cachedCode, $inputCode)) {
                abort(500, __('Incorrect email verification code'));
            }
            Cache::forget($codeLimitKey);
        }
        $password = $request->input('password');
        $exist = User::where('email', $email)->first();
        if ($exist) {
            abort(500, __('Email already exists'));
        }
        $user = new User();
        $user->email = $email;
        $user->password = password_hash($password, PASSWORD_DEFAULT);
        if ((int)config('zicboard.billing_info_enable', 0)) {
            $billingFields = [
                'billing_name',
                'billing_tax_code',
                'billing_phone',
                'billing_address'
            ];
            foreach ($billingFields as $field) {
                $value = trim((string)$request->input($field, ''));
                $user->{$field} = $value === '' ? null : $value;
            }
        }
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        $staff = Helper::activeWebcon($request);
        if ($staff) {
            $user->invite_user_id = $staff->user_id;
        }
        if (!$user->invite_user_id && $request->input('invite_code')) {
            $inviteCode = InviteCode::where('code', $request->input('invite_code'))
                ->where('status', 0)
                ->first();
            if (!$inviteCode) {
                if ((int)config('zicboard.invite_force', 0)) {
                    abort(500, __('Invalid invitation code'));
                }
            } else {
                $user->invite_user_id = $inviteCode->user_id ? $inviteCode->user_id : null;
                if (!(int)config('zicboard.invite_never_expire', 0)) {
                    $inviteCode->status = 1;
                    $inviteCode->save();
                }
            }
        }

        // try out
        if ((int)config('zicboard.try_out_plan_id', 0)) {
            $plan = Plan::find(config('zicboard.try_out_plan_id'));
            if ($plan) {
                $user->transfer_enable = $plan->transfer_enable * 1073741824;
                $user->device_limit = $plan->device_limit;
                $user->plan_id = $plan->id;
                $user->group_id = $plan->group_id;
                $user->expired_at = time() + (config('zicboard.try_out_hour', 1) * 3600);
                $user->speed_limit = $plan->speed_limit;
            }
        }

        if (!$user->save()) {
            abort(500, __('Register failed'));
        }
        $trialSubscription = (new SubscriptionService())->getPrimaryForUser($user);
        if ($trialSubscription) {
            (new UserDeviceService())->ensureWaitingSlot($trialSubscription);
        }
        if ((int)config('zicboard.email_verify', 0)) {
            Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
        }

        $user->last_login_at = time();
        $user->save();

        if ((int)config('zicboard.register_limit_by_ip_enable', 0)) {
            Cache::put(
                CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip()),
                (int)$registerCountByIP + 1,
                (int)config('zicboard.register_limit_expire', 60) * 60
            );
        }

        $authService = new AuthService($user);

        return response()->json([
            'data' => $authService->generateAuthData($request)
        ]);
    }

    public function login(AuthLogin $request)
    {
        $email = $request->input('email');
        $password = $request->input('password');

        $user = User::where('email', $email)->first();
        if (!$user) {
            abort(500, __('Incorrect email or password'));
        }

        // Đếm theo email lưu trong DB: đổi hoa/thường hoặc dấu vẫn khớp user nên phải dùng chung bộ đếm
        $passwordErrorKey = CacheKey::get('PASSWORD_ERROR_LIMIT', strtolower(trim($user->email)));
        if ((int)config('zicboard.password_limit_enable', 1)) {
            $attempts = $this->hitAttemptCounter($passwordErrorKey, 60 * (int)config('zicboard.password_limit_expire', 60));
            if ($attempts > (int)config('zicboard.password_limit_count', 5)) {
                abort(500, __('There are too many password errors, please try again after :minute minutes.', [
                    'minute' => config('zicboard.password_limit_expire', 60)
                ]));
            }
        }

        if (!Helper::multiPasswordVerify(
            $user->password_algo,
            $user->password_salt,
            $password,
            $user->password)
        ) {
            abort(500, __('Incorrect email or password'));
        }
        Cache::forget($passwordErrorKey);

        if ($user->banned) {
            abort(500, __('Your account has been suspended'));
        }

        $authService = new AuthService($user);
        return response([
            'data' => $authService->generateAuthData($request)
        ]);
    }

    public function token2Login(Request $request)
    {
        if ($request->input('token')) {
            if (!is_string($request->input('token'))) {
                abort(500, __('Token error'));
            }
            $redirect = '/#/login?verify=' . $request->input('token') . '&redirect=' . ($request->input('redirect') ? $request->input('redirect') : 'dashboard');
            if (config('zicboard.app_url')) {
                $location = config('zicboard.app_url') . $redirect;
            } else {
                $location = url($redirect);
            }
            return redirect()->to($location)->send();
        }

        if ($request->input('verify')) {
            if (!is_string($request->input('verify'))) {
                abort(500, __('Token error'));
            }
            $key =  CacheKey::get('TEMP_TOKEN', $request->input('verify'));
            $userId = Cache::get($key);
            if (!$userId) {
                abort(500, __('Token error'));
            }
            $user = User::find($userId);
            if (!$user) {
                abort(500, __('The user does not '));
            }
            if ($user->banned) {
                abort(500, __('Your account has been suspended'));
            }
            Cache::forget($key);
            $authService = new AuthService($user);
            return response([
                'data' => $authService->generateAuthData($request)
            ]);
        }
    }

    public function getQuickLoginUrl(Request $request)
    {
        $authorization = $request->input('auth_data') ?? $request->header('authorization');
        if (!$authorization) abort(403, 'Chưa đăng nhập hoặc phiên đăng nhập đã hết hạn');

        $user = AuthService::decryptAuthData($authorization);
        if (!$user) abort(403, 'Chưa đăng nhập hoặc phiên đăng nhập đã hết hạn');

        $code = Helper::guid();
        $key = CacheKey::get('TEMP_TOKEN', $code);
        Cache::put($key, $user['id'], 60);
        $redirect = '/#/login?verify=' . $code . '&redirect=' . ($request->input('redirect') ? $request->input('redirect') : 'dashboard');
        if (config('zicboard.app_url')) {
            $url = config('zicboard.app_url') . $redirect;
        } else {
            $url = url($redirect);
        }
        return response([
            'data' => $url
        ]);
    }

    public function forget(AuthForget $request)
    {
        $email     = strtolower(trim((string)$request->input('email')));
        $inputCode = $request->input('email_code');
        $password  = (string)$request->input('password');

        if (is_int($inputCode)) {
            $inputCode = (string)$inputCode;
        }
        if (!is_string($inputCode) || !preg_match('/^\d{6}$/', $inputCode)) {
            abort(500, __('Incorrect email verification code'));
        }

        $forgetRequestLimitKey = CacheKey::get('FORGET_REQUEST_LIMIT', $email);
        if ($this->hitAttemptCounter($forgetRequestLimitKey, 300) > 3) {
            abort(500, __('Reset failed, Please try again later'));
        }

        $cachedCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if ($cachedCode === null || $cachedCode === '' || !hash_equals((string)$cachedCode, $inputCode)) {
            abort(500, __('Incorrect email verification code'));
        }
        // Mã đúng không tính là một lần sai
        Cache::decrement($forgetRequestLimitKey);

        $user = User::where('email', $email)->first();
        if (!$user) {
            abort(500, __('This email is not registered in the system'));
        }
        // Collation của DB coi á và a là một: phải xác nhận đúng địa chỉ đã nhận mã
        if (strtolower($user->email) !== $email) {
            abort(500, __('Incorrect email verification code'));
        }

        $user->password      = password_hash($password, PASSWORD_DEFAULT);
        $user->password_algo = null;
        $user->password_salt = null;
        if (!$user->save()) {
            abort(500, __('Reset failed'));
        }

        Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        (new AuthService($user))->removeAllSession();

        return response(['data' => true]);
    }
}
