<?php
/**
 * CommentGuard 通用工具：编码、随机数、表名、异常。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Util
{
    /** 凭证字段名 */
    const FIELD_TOKEN = 'cg_token';
    /** 停留时间字段名（页面加载时刻，毫秒） */
    const FIELD_TIME = 'cg_t';
    /** 蜜罐字段名 */
    const FIELD_HONEYPOT = 'cg_hp';
    /** 凭证最大长度 */
    const MAX_TOKEN = 4096;

    /** 前缀 => 验证方式 */
    public static $prefixes = [
        'pow' => 'pow',
        'math' => 'math',
        'ali' => 'aliyun',
        'tc' => 'tencent',
        'cf' => 'turnstile'
    ];

    public static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** 解码 base64url，失败返回 false */
    public static function b64urlDecode(string $text)
    {
        if ($text === '' || !preg_match('/^[A-Za-z0-9\-_]*$/', $text)) {
            return false;
        }
        $base64 = strtr($text, '-_', '+/');
        $pad = strlen($base64) % 4;
        if ($pad) {
            $base64 .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($base64, true);
        return $raw === false ? false : $raw;
    }

    public static function db()
    {
        return Typecho_Db::get();
    }

    /** 带表前缀的表名 */
    public static function table(string $name): string
    {
        return Typecho_Db::get()->getPrefix() . $name;
    }

    public static function isMysql($db): bool
    {
        if (!is_object($db) || !method_exists($db, 'getAdapterName')) {
            return false;
        }
        return stripos((string)$db->getAdapterName(), 'mysql') !== false;
    }

    public static function randomHex(int $bytes): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /** 截断的 HMAC-SHA256（十六进制） */
    public static function hmac(string $key, string $data, int $length = 64): string
    {
        return substr(hash_hmac('sha256', $data, $key), 0, $length);
    }

    public static function clientIp(): string
    {
        try {
            $ip = (string)Typecho_Request::getInstance()->getIp();
        } catch (Throwable $e) {
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        }
        $ip = strtolower(trim($ip));
        if (strpos($ip, '::ffff:') === 0) {
            $ip = substr($ip, 7);
        }
        return substr($ip, 0, 64);
    }

    /** 站点地址里的主机名（不带端口，小写） */
    public static function siteHost(): string
    {
        try {
            $siteUrl = (string)Helper::options()->siteUrl;
        } catch (Throwable $e) {
            $siteUrl = '';
        }
        $host = (string)parse_url($siteUrl, PHP_URL_HOST);
        return strtolower($host);
    }

    /** 把用户请求里的主机名去掉端口 */
    public static function requestHost(): string
    {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        return preg_replace('/:\d+$/', '', $host);
    }

    /**
     * 从表单的 action 地址得到路径：去掉协议、域名、结尾的 /comment。
     * 返回以 / 开头的路径，无法识别返回空字符串。
     */
    public static function pathFromUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048) {
            return '';
        }
        if (strpos($url, '://') !== false) {
            $parts = parse_url($url);
            if (!is_array($parts) || empty($parts['path'])) {
                return '';
            }
            $url = $parts['path'];
        }
        $url = preg_replace('/^[?#].*$/', '', $url);
        $url = strtok($url, '?#');
        if (!is_string($url) || $url === '') {
            return '';
        }
        $url = '/' . ltrim($url, '/');
        $url = rtrim(preg_replace('#/comment/?$#', '', $url), '/');
        return $url === '' ? '/' : $url;
    }

    /** 是否同一个站点的主机名 */
    public static function isOwnHost(string $host): bool
    {
        $host = strtolower($host);
        return $host !== '' && ($host === self::siteHost() || $host === self::requestHost());
    }

    /** 抛出一个会把提示文字显示给访客的异常 */
    public static function reject(string $message)
    {
        if (class_exists('Typecho\\Widget\\Exception')) {
            throw new \Typecho\Widget\Exception($message);
        }
        if (class_exists('Typecho_Widget_Exception')) {
            throw new Typecho_Widget_Exception($message);
        }
        throw new Typecho_Exception($message);
    }

    /** 截断文本用于日志 */
    public static function clip($text, int $length = 200): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string)$text));
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $length, 'UTF-8');
        }
        return substr($text, 0, $length);
    }
}
