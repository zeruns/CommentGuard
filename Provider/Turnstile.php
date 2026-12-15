<?php
/**
 * Cloudflare Turnstile 的服务端核对。
 *
 * 前端拿到 token 后，服务端 POST 到 siteverify 核对。token 有效期 300 秒，只能用一次。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Provider_Turnstile
{
    const NAME = 'turnstile';
    const URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    const TIMEOUT = 3500;

    /**
     * 调用接口。
     *
     * @param string[] $hosts 允许的站点主机名
     * @return array ['state' => pass|fail|replay|config_error|transport, 'detail' => string]
     */
    public static function call(string $token, string $secret, string $remoteIp, array $hosts): array
    {
        $body = http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => $remoteIp]);
        $res = CommentGuard_Http::request('POST', self::URL, $body,
            ['Content-Type' => 'application/x-www-form-urlencoded'], self::TIMEOUT);
        if (!$res['ok']) {
            return ['state' => 'transport', 'detail' => $res['error'] . '，耗时 ' . $res['ms'] . 'ms'];
        }
        $data = CommentGuard_Http::json($res['body']);
        if (!is_array($data)) {
            return ['state' => 'transport', 'detail' => 'HTTP ' . $res['status'] . '，返回的不是 JSON'];
        }
        $errors = array_map('strval', (array)($data['error-codes'] ?? []));
        $detail = 'HTTP ' . $res['status'] . '，error-codes=' . CommentGuard_Util::clip(implode(',', $errors), 100);

        if (!empty($data['success'])) {
            $hostname = strtolower((string)($data['hostname'] ?? ''));
            if ($hostname !== '' && !in_array($hostname, $hosts, true)) {
                return ['state' => 'fail', 'detail' => '通过，但主机名不符：' . $hostname];
            }
            return ['state' => 'pass', 'detail' => '通过，主机名 ' . ($hostname ?: '(未知)')];
        }
        if (in_array('invalid-input-secret', $errors, true) || in_array('missing-input-secret', $errors, true)) {
            return ['state' => 'config_error', 'detail' => $detail . '（Secret Key 不对）'];
        }
        if (in_array('internal-error', $errors, true)) {
            return ['state' => 'transport', 'detail' => $detail];
        }
        if (in_array('timeout-or-duplicate', $errors, true)) {
            return ['state' => 'replay', 'detail' => $detail];
        }
        return ['state' => 'fail', 'detail' => $detail];
    }

    /** 核对凭证 */
    public static function verify(string $token, array $cfg, string $ip, array $hosts): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'reason' => 'config_error', 'detail' => 'Turnstile 的密钥没有填全'];
        }
        $token = trim($token);
        if ($token === '' || strlen($token) > 2048) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '凭证为空或过长'];
        }
        $r = self::call($token, (string)$cfg['cfSecretKey'], $ip, $hosts);
        switch ($r['state']) {
            case 'pass':
                return ['ok' => true, 'reason' => 'verified', 'detail' => $r['detail']];
            case 'fail':
            case 'replay':
                return ['ok' => false, 'reason' => $r['state'], 'detail' => $r['detail']];
            case 'config_error':
                return ['ok' => false, 'reason' => 'config_error', 'detail' => $r['detail']];
        }
        return ['ok' => false, 'reason' => 'api_error', 'detail' => $r['detail']];
    }

    /** 后台自检：用一个无效凭证调一次接口，看 Secret Key 是否有效 */
    public static function selftest(array $cfg): array
    {
        if (!CommentGuard_Config::hasKeys($cfg, self::NAME)) {
            return ['ok' => false, 'message' => 'Turnstile 的密钥没有填全：Site Key 和 Secret Key 都要填。'];
        }
        $r = self::call('commentguard-selftest-invalid', (string)$cfg['cfSecretKey'], CommentGuard_Util::clientIp(), []);
        switch ($r['state']) {
            case 'fail':
                return ['ok' => true, 'message' => 'Secret Key 有效：用一个无效凭证测试，接口正确地判为不通过。', 'detail' => $r['detail']];
            case 'config_error':
                return ['ok' => false, 'message' => 'Cloudflare 认为Secret Key 无效，请检查后重新填写。', 'detail' => $r['detail']];
            case 'pass':
            case 'replay':
                return ['ok' => true, 'message' => 'Secret Key 有效。', 'detail' => $r['detail']];
        }
        return ['ok' => false, 'message' => '连不上 Cloudflare 的校验接口。国内服务器到 challenges.cloudflare.com 可能不稳定，请稍后重试。', 'detail' => $r['detail']];
    }
}
