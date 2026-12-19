<?php
/**
 * 阿里云验证码 2.0 的服务端核对。
 *
 * 前端拿到 captchaVerifyParam 后，服务端调用 VerifyIntelligentCaptcha 核对。
 * 接口：captcha.cn-shanghai.aliyuncs.com，版本 2023-03-05。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Provider_Aliyun
{
    const NAME = 'aliyun';
    const HOST = 'captcha.cn-shanghai.aliyuncs.com';
    const VERSION = '2023-03-05';
    const ACTION = 'VerifyIntelligentCaptcha';
    const TIMEOUT = 3500;

    /**
     * 调用接口。
     *
     * @return array ['state' => pass|fail|auth_error|bad_request|transport, 'detail' => string, 'code' => string]
     */
    public static function call(string $param, string $sceneId, array $cfg): array
    {
        $signed = CommentGuard_Sign_Acs3::get(
            (string)$cfg['aliAkId'], (string)$cfg['aliAkSecret'], self::HOST, self::ACTION, self::VERSION,
            ['CaptchaVerifyParam' => $param, 'SceneId' => $sceneId]
        );
        $res = CommentGuard_Http::request('GET', $signed['url'], '', $signed['headers'], self::TIMEOUT);
        if (!$res['ok']) {
            return ['state' => 'transport', 'detail' => $res['error'] . '，耗时 ' . $res['ms'] . 'ms', 'code' => ''];
        }
        $data = CommentGuard_Http::json($res['body']);
        if (!is_array($data)) {
            return ['state' => 'transport', 'detail' => 'HTTP ' . $res['status'] . '，返回的不是 JSON', 'code' => ''];
        }

        $code = (string)($data['Code'] ?? ($data['ErrorCode'] ?? ''));
        $message = CommentGuard_Util::clip((string)($data['Message'] ?? ''), 120);
        $detail = 'HTTP ' . $res['status'] . '，Code=' . $code . ($message !== '' ? '，' . $message : '');

        if (preg_match('/Signature|AccessKey|Forbidden|Unauthorized|NoPermission|SecurityToken|TimeStamp/i', $code)) {
            return ['state' => 'auth_error', 'detail' => $detail, 'code' => $code];
        }
        // 参数不合法里，验证参数（CaptchaVerifyParam）被改动属于这一次凭证不可用，按不通过处理；
        // 其他请求层面的错误（缺参数、场景配置不对等）仍按接口出错处理
        if (preg_match('/^InvalidParameter/i', $code)
            && preg_match('/CaptchaVerifyParam|VerifyParam|验证参数|verify\s*param/i', $message)) {
            return ['state' => 'fail', 'detail' => $detail, 'code' => $code];
        }
        if (!isset($data['Result']) || !is_array($data['Result'])) {
            return ['state' => 'bad_request', 'detail' => $detail, 'code' => $code];
        }
        $verifyCode = (string)($data['Result']['VerifyCode'] ?? '');
        $detail .= '，VerifyCode=' . $verifyCode;
        if (!empty($data['Result']['VerifyResult'])) {
            return ['state' => 'pass', 'detail' => $detail, 'code' => $verifyCode];
        }
        return ['state' => 'fail', 'detail' => $detail, 'code' => $verifyCode];
    }

    /** 核对凭证 */
    public static function verify(string $param, array $cfg, string $ip): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'reason' => 'config_error', 'detail' => '阿里云验证码的密钥没有填全'];
        }
        $param = trim($param);
        if ($param === '' || strlen($param) > 4000) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '凭证为空或过长'];
        }
        $r = self::call($param, (string)$cfg['aliSceneId'], $cfg);
        switch ($r['state']) {
            case 'pass':
                return ['ok' => true, 'reason' => 'verified', 'detail' => $r['detail']];
            case 'fail':
                return ['ok' => false, 'reason' => 'failed', 'detail' => $r['detail']];
            case 'auth_error':
                return ['ok' => false, 'reason' => 'config_error', 'detail' => $r['detail']];
        }
        return ['ok' => false, 'reason' => 'api_error', 'detail' => $r['detail']];
    }

    /** 后台自检：用一个无效凭证调一次接口，看密钥和签名是否被接受 */
    public static function selftest(array $cfg): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'message' => '阿里云验证码的密钥没有填全：SceneId、prefix、AccessKeyId、AccessKey Secret 都要填。'];
        }
        return self::judge(self::call('commentguard-selftest-invalid-param', (string)$cfg['aliSceneId'], $cfg));
    }

    /** 把一次自检调用的结果翻译成给站长看的提示 */
    public static function judge(array $r): array
    {
        switch ($r['state']) {
            case 'fail':
                return ['ok' => true, 'message' => '密钥和签名有效：用一个无效凭证测试，接口正确地判为不通过。', 'detail' => $r['detail']];
            case 'bad_request':
                return ['ok' => true, 'message' => '密钥和签名有效：接口接受了这次调用（只是认为测试凭证无效）。', 'detail' => $r['detail']];
            case 'pass':
                return ['ok' => false, 'message' => '请注意：无效的测试凭证居然被判为通过，请检查 SceneId 是否正确。', 'detail' => $r['detail']];
            case 'auth_error':
                // 阿里云先验密钥再看权限：密钥不对报的是 InvalidAccessKeyId / IncompleteSignature，轮不到 NoPermission
                if (preg_match('/NoPermission|RAMUserAccessDenied|Forbidden/i', (string)$r['code'])) {
                    return ['ok' => false, 'message' => 'AccessKeyId / AccessKey Secret 是对的，但这个 RAM 用户没有调用验证码服务的权限：到 RAM 访问控制给这个用户添加系统策略 AliyunYundunAFSFullAccess（或者只授权 VerifyIntelligentCaptcha 的自定义策略），再点“测试”。', 'detail' => $r['detail']];
                }
                return ['ok' => false, 'message' => '阿里云拒绝了这次调用，请检查 AccessKeyId / AccessKey Secret 是否正确。', 'detail' => $r['detail']];
        }
        return ['ok' => false, 'message' => '连不上阿里云接口，请稍后重试；如果一直失败，请检查服务器到 captcha.cn-shanghai.aliyuncs.com 的网络。', 'detail' => $r['detail']];
    }
}
