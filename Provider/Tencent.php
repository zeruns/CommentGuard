<?php
/**
 * 腾讯云验证码（验证码 2.0）的服务端核对。
 *
 * 前端拿到 ticket 和 randstr 后，服务端调用 DescribeCaptchaResult 核对。
 * 接口：captcha.tencentcloudapi.com，版本 2019-07-22。
 *
 * 2026-12-19（1.0.5）对齐 discourse-captcha-guard 的做法：
 *  - 请求体加 NeedGetCaptchaTime（可选参数，接口会顺带返回验证耗时 CaptchaTime）
 *  - 无感验证按 EvilLevel 判定：CaptchaCode=1 但 EvilLevel>=100 时仍判为不通过
 *  - 腾讯云组件自己出错时返回的容灾票据（trerror 开头）按“验证接口异常”处理，不算访客验证失败
 *  - 取不到合法访客 IP 时用 127.0.0.1 兜底，避免接口按参数错误拒绝
 *  - 自检先调 DescribeCaptchaUserAllAppId 确认 SecretId / CaptchaAppId 是否有效，再给出更准确的提示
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
    const ACTION_APPS = 'DescribeCaptchaUserAllAppId';
    const TIMEOUT = 3500;

    /**
     * 请求体。UserIp 不是合法 IP 时用 127.0.0.1 兜底（取不到访客 IP 的情况下不至于被接口按参数错误拒绝）。
     */
    public static function payload(string $ticket, string $randstr, string $userIp, array $cfg): string
    {
        if (!filter_var($userIp, FILTER_VALIDATE_IP)) {
            $userIp = '127.0.0.1';
        }
        return json_encode([
            'CaptchaType' => 9,
            'Ticket' => $ticket,
            'Randstr' => $randstr,
            'UserIp' => $userIp,
            'CaptchaAppId' => (int)$cfg['tcAppId'],
            'AppSecretKey' => (string)$cfg['tcAppKey'],
            'NeedGetCaptchaTime' => 1
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 把接口返回的 JSON 解析成结论（不联网，可单测）。
     *
     * @param mixed $data json_decode 后的数组
     * @return array ['state' => pass|fail|expired|replay|auth_error|bad_request|transport, 'detail' => string, 'code' => int|string]
     */
    public static function interpret($data, int $status): array
    {
        $response = is_array($data) && isset($data['Response']) && is_array($data['Response']) ? $data['Response'] : null;
        if ($response === null) {
            return ['state' => 'transport', 'detail' => 'HTTP ' . $status . '，返回里没有 Response', 'code' => 0];
        }

        if (isset($response['Error']) && is_array($response['Error'])) {
            $code = (string)($response['Error']['Code'] ?? '');
            $errMsg = (string)($response['Error']['Message'] ?? '');
            $detail = 'HTTP ' . $status . '，' . $code . '，' . CommentGuard_Util::clip($errMsg, 120);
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
        $evil = isset($response['EvilLevel']) ? (int)$response['EvilLevel'] : -1;
        $detail = 'HTTP ' . $status . '，CaptchaCode=' . $captchaCode
            . ($evil >= 0 ? '，EvilLevel=' . $evil : '')
            . (isset($response['CaptchaTime']) ? '，CaptchaTime=' . (int)$response['CaptchaTime'] . 'ms' : '')
            . '，' . CommentGuard_Util::clip((string)($response['CaptchaMsg'] ?? ''), 120);
        // 官方说明：1 通过；8 票据过期；9 票据已使用；其余都是不通过
        if ($captchaCode === 1) {
            // 无感验证：EvilLevel>=100 表示判定为恶意（discourse-captcha-guard 同样按不通过处理）
            if ($evil >= 100) {
                return ['state' => 'fail', 'detail' => $detail . '（无感验证判定为高风险）', 'code' => $captchaCode];
            }
            return ['state' => 'pass', 'detail' => $detail, 'code' => $captchaCode];
        }
        if ($captchaCode === 8) {
            return ['state' => 'expired', 'detail' => $detail, 'code' => $captchaCode];
        }
        if ($captchaCode === 9) {
            return ['state' => 'replay', 'detail' => $detail, 'code' => $captchaCode];
        }
        return ['state' => 'fail', 'detail' => $detail, 'code' => $captchaCode];
    }

    /**
     * 调用接口。
     *
     * @return array ['state' => pass|fail|expired|replay|auth_error|bad_request|transport, 'detail' => string, 'code' => int|string]
     */
    public static function call(string $ticket, string $randstr, string $userIp, array $cfg): array
    {
        $payload = self::payload($ticket, $randstr, $userIp, $cfg);
        $headers = CommentGuard_Sign_Tc3::post(
            (string)$cfg['tcSecretId'], (string)$cfg['tcSecretKey'], 'captcha', self::HOST, self::ACTION, self::VERSION, $payload
        );
        $res = CommentGuard_Http::request('POST', 'https://' . self::HOST . '/', $payload, $headers, self::TIMEOUT);
        if (!$res['ok']) {
            return ['state' => 'transport', 'detail' => $res['error'] . '，耗时 ' . $res['ms'] . 'ms', 'code' => 0];
        }
        return self::interpret(CommentGuard_Http::json($res['body']), (int)$res['status']);
    }

    /**
     * 查询这对 SecretId / SecretKey 所属账号下的验证码应用（只读接口，自检用）。
     *
     * @return array ['ok' => bool, 'apps' => string[], 'detail' => string]
     */
    public static function apps(array $cfg): array
    {
        $headers = CommentGuard_Sign_Tc3::post(
            (string)$cfg['tcSecretId'], (string)$cfg['tcSecretKey'], 'captcha', self::HOST, self::ACTION_APPS, self::VERSION, '{}'
        );
        $res = CommentGuard_Http::request('POST', 'https://' . self::HOST . '/', '{}', $headers, self::TIMEOUT);
        if (!$res['ok']) {
            return ['ok' => false, 'apps' => [], 'detail' => $res['error']];
        }
        $data = CommentGuard_Http::json($res['body']);
        $response = is_array($data) && isset($data['Response']) && is_array($data['Response']) ? $data['Response'] : null;
        if ($response === null) {
            return ['ok' => false, 'apps' => [], 'detail' => 'HTTP ' . $res['status'] . '，返回里没有 Response'];
        }
        if (isset($response['Error']) && is_array($response['Error'])) {
            return ['ok' => false, 'apps' => [],
                'detail' => 'HTTP ' . $res['status'] . '，' . (string)($response['Error']['Code'] ?? '') . '，'
                    . CommentGuard_Util::clip((string)($response['Error']['Message'] ?? ''), 120)];
        }
        $apps = [];
        foreach ((array)($response['Data'] ?? []) as $app) {
            if (is_array($app) && isset($app['CaptchaAppId'])) {
                $apps[] = (string)$app['CaptchaAppId'];
            }
        }
        return ['ok' => true, 'apps' => $apps, 'detail' => 'HTTP ' . $res['status']];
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
        // 腾讯云组件自己出错（入口脚本加载失败、服务不可用等）时返回 trerror 开头的容灾票据：
        // 这是验证没有完成，不是访客没通过，按“验证接口异常”交给“第三方验证接口出错时”的设置处理。
        if (stripos($ticket, 'trerror') === 0) {
            return ['ok' => false, 'reason' => 'api_error', 'detail' => '腾讯云组件返回了容灾票据（trerror），验证没有完成'];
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

    /** 后台自检：用一个无效票据调一次接口，看密钥和签名是否被接受；先查账号下的应用，让提示更准确 */
    public static function selftest(array $cfg): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'message' => '腾讯云验证码的密钥没有填全：CaptchaAppId、AppSecretKey、SecretId、SecretKey 都要填。'];
        }
        $apps = self::apps($cfg);
        if (!$apps['ok']) {
            return ['ok' => false,
                'message' => 'SecretId / SecretKey 没有通过腾讯云鉴权（查询账号下验证码应用的接口失败）：请检查这对 API 密钥是否属于同一个账号、是否已启用，子账号是否被授予验证码权限。',
                'detail' => $apps['detail']];
        }
        $r = self::call('commentguard-selftest-invalid-ticket', 'cg', CommentGuard_Util::clientIp(), $cfg);
        $judged = self::judge($r);
        $found = in_array((string)$cfg['tcAppId'], $apps['apps'], true);
        $count = count($apps['apps']);
        if ($r['state'] === 'auth_error' && self::isNoPackage($r)) {
            $judged['message'] = ($found
                ? 'SecretId / SecretKey 和 CaptchaAppId 都有效（这个账号下有 ' . $count . ' 个验证码应用，包含当前这个），但腾讯云对核对接口返回“无有效套餐包/账户已欠费”：这个账号没有可用的验证码套餐包，或者账户已欠费。'
                : 'SecretId / SecretKey 有效（这个账号下有 ' . $count . ' 个验证码应用），但当前填的 CaptchaAppId 不在其中；腾讯云同时返回“无有效套餐包/账户已欠费”。')
                . '需要在腾讯云控制台“验证码 → 套餐管理”开通或续费套餐（免费体验包是 2 万次、7 天；也可以购买套餐包或提交工单开通后付费），处理完再点“测试”。'
                . '在套餐生效之前腾讯云验证不会真正生效，评论会按“第三方验证接口出错时”的设置处理，建议同时把“备用验证方式”设为工作量证明。';
        } elseif (!$found) {
            $judged['message'] .= '（另外：这个账号下有 ' . $count . ' 个验证码应用，但当前填的 CaptchaAppId 不在其中，请对照控制台确认。）';
        }
        return $judged;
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
