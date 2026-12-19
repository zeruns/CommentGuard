<?php
/**
 * 腾讯云验证码（验证码 2.0）的服务端核对。
 *
 * 前端拿到 ticket 和 randstr 后，服务端调用 DescribeCaptchaResult 核对。
 * 接口：captcha.tencentcloudapi.com，版本 2019-07-22。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Provider_Tencent
{
    const NAME = 'tencent';
    const HOST = 'captcha.tencentcloudapi.com';
    const VERSION = '2019-07-22';
    const ACTION = 'DescribeCaptchaResult';
    const TIMEOUT = 3500;

    /**
     * 调用接口。
     *
     * @return array ['state' => pass|fail|expired|replay|auth_error|bad_request|transport, 'detail' => string, 'code' => int]
     */
    public static function call(string $ticket, string $randstr, string $userIp, array $cfg): array
    {
        $payload = json_encode([
            'CaptchaType' => 9,
            'Ticket' => $ticket,
            'Randstr' => $randstr,
            'UserIp' => $userIp,
            'CaptchaAppId' => (int)$cfg['tcAppId'],
            'AppSecretKey' => (string)$cfg['tcAppKey']
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = CommentGuard_Sign_Tc3::post(
            (string)$cfg['tcSecretId'], (string)$cfg['tcSecretKey'], 'captcha', self::HOST, self::ACTION, self::VERSION, $payload
        );
        $res = CommentGuard_Http::request('POST', 'https://' . self::HOST . '/', (string)$payload, $headers, self::TIMEOUT);
        if (!$res['ok']) {
            return ['state' => 'transport', 'detail' => $res['error'] . '，耗时 ' . $res['ms'] . 'ms', 'code' => 0];
        }
        $data = CommentGuard_Http::json($res['body']);
        $response = is_array($data) && isset($data['Response']) && is_array($data['Response']) ? $data['Response'] : null;
        if ($response === null) {
            return ['state' => 'transport', 'detail' => 'HTTP ' . $res['status'] . '，返回里没有 Response', 'code' => 0];
        }

        if (isset($response['Error']) && is_array($response['Error'])) {
            $code = (string)($response['Error']['Code'] ?? '');
            $errMsg = (string)($response['Error']['Message'] ?? '');
            $detail = 'HTTP ' . $res['status'] . '，' . $code . '，' . CommentGuard_Util::clip($errMsg, 120);
            if (strpos($code, 'AuthFailure') === 0 || strpos($code, 'UnauthorizedOperation') !== false) {
                return ['state' => 'auth_error', 'detail' => $detail, 'code' => $code];
            }
            // 票据 / Randstr 这类入参被判为不合法：是这一次凭证的问题，按不通过处理
            if (preg_match('/^InvalidParameter/i', $code)
                && preg_match('/Ticket|Randstr|Captcha/i', $errMsg . ' ' . $code)) {
                return ['state' => 'fail', 'detail' => $detail, 'code' => $code];
            }
            return ['state' => 'bad_request', 'detail' => $detail, 'code' => $code];
        }

        $captchaCode = (int)($response['CaptchaCode'] ?? 0);
        $detail = 'HTTP ' . $res['status'] . '，CaptchaCode=' . $captchaCode . '，'
            . CommentGuard_Util::clip((string)($response['CaptchaMsg'] ?? ''), 120);
        // 官方说明：1 通过；8 票据过期；9 票据已使用；其余都是不通过
        if ($captchaCode === 1) {
            $state = 'pass';
        } elseif ($captchaCode === 8) {
            $state = 'expired';
        } elseif ($captchaCode === 9) {
            $state = 'replay';
        } else {
            $state = 'fail';
        }
        return ['state' => $state, 'detail' => $detail, 'code' => $captchaCode];
    }

    /** 核对凭证 */
    public static function verify(string $ticket, string $randstr, array $cfg, string $ip): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'reason' => 'config_error', 'detail' => '腾讯云验证码的密钥没有填全'];
        }
        $ticket = trim($ticket);
        if ($ticket === '' || strlen($ticket) > 512 || strlen($randstr) > 64) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '票据为空或格式不对'];
        }
        $r = self::call($ticket, $randstr, $ip, $cfg);
        switch ($r['state']) {
            case 'pass':
                return ['ok' => true, 'reason' => 'verified', 'detail' => $r['detail']];
            case 'fail':
            case 'expired':
            case 'replay':
                return ['ok' => false, 'reason' => $r['state'], 'detail' => $r['detail']];
            case 'auth_error':
                return ['ok' => false, 'reason' => 'config_error', 'detail' => $r['detail']];
        }
        return ['ok' => false, 'reason' => 'api_error', 'detail' => $r['detail']];
    }

    /** 后台自检：用一个无效票据调一次接口，看密钥和签名是否被接受 */
    public static function selftest(array $cfg): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'message' => '腾讯云验证码的密钥没有填全：CaptchaAppId、AppSecretKey、SecretId、SecretKey 都要填。'];
        }
        return self::judge(self::call('commentguard-selftest-invalid-ticket', 'cg', CommentGuard_Util::clientIp(), $cfg));
    }

    /** 腾讯云在“账号没有套餐包或已欠费”时也返回 UnauthorizedOperation.Unauthorized，只能从消息文字上认 */
    public static function isNoPackage(array $r): bool
    {
        return (bool)preg_match('/套餐|欠费|未开通|arrears|overdue|no\s*valid\s*package/i',
            (string)($r['detail'] ?? '') . ' ' . (string)($r['code'] ?? ''));
    }

    /** 把一次自检调用的结果翻译成给站长看的提示 */
    public static function judge(array $r): array
    {
        switch ($r['state']) {
            case 'fail':
            case 'expired':
            case 'replay':
                if (in_array((int)$r['code'], [16, 100], true)) {
                    return ['ok' => false, 'message' => '腾讯云没有认出 CaptchaAppId / AppSecretKey：请对照验证码控制台里这个应用的 ID 和密钥，并确认开通的是“验证码 2.0”。', 'detail' => $r['detail']];
                }
                return ['ok' => true, 'message' => '密钥和签名有效：用一个无效票据测试，接口正确地判为不通过。', 'detail' => $r['detail']];
            case 'pass':
                return ['ok' => false, 'message' => '请注意：无效的测试票据居然被判为通过，请检查 CaptchaAppId。', 'detail' => $r['detail']];
            case 'auth_error':
                if (self::isNoPackage($r)) {
                    return ['ok' => false, 'message' => 'SecretId / SecretKey 是对的（签名已通过），但腾讯云提示这个账号没有可用的验证码套餐包（或未开通验证码服务）。免费体验包是 2 万次、7 天；腾讯云验证码不能单独开通按量付费，可以购买套餐包（购买时账户有余额会自动开通后付费：0.005 元/次，按日结算，套餐包超量或过期后继续服务），也可以提交工单让客服开通后付费。处理完再点“测试”。在这之前腾讯云验证不会真正生效，评论会按“第三方验证接口出错时”的设置处理。', 'detail' => $r['detail']];
                }
                if (strpos((string)$r['code'], 'AuthFailure') === 0) {
                    return ['ok' => false, 'message' => '腾讯云认为签名或 SecretId / SecretKey 不正确，请检查这对密钥是否属于同一个账号、是否已启用，然后重新填写再点“测试”。', 'detail' => $r['detail']];
                }
                return ['ok' => false, 'message' => '腾讯云拒绝了这次调用：SecretId / SecretKey 可能不正确，或者这个子账号没有被授予验证码服务的权限。', 'detail' => $r['detail']];
            case 'bad_request':
                return ['ok' => false, 'message' => '请求被接口拒绝，请检查 CaptchaAppId 是否为纯数字、验证码 2.0 是否已开通。', 'detail' => $r['detail']];
        }
        return ['ok' => false, 'message' => '连不上腾讯云接口，请稍后重试；如果一直失败，请检查服务器到 captcha.tencentcloudapi.com 的网络。', 'detail' => $r['detail']];
    }
}
