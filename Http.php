<?php
/**
 * CommentGuard 的 HTTP 请求（只用于调用第三方验证接口，地址是写死的）。
 * 只走 https，严格校验证书，短超时，不跟随跳转。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Http
{
    /**
     * @return array ['ok' => bool, 'status' => int, 'body' => string, 'error' => string, 'ms' => int]
     */
    public static function request(string $method, string $url, string $body, array $headers, int $timeoutMs): array
    {
        $start = microtime(true);
        if (!preg_match('#^https://[A-Za-z0-9.\-]+/#', $url)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => '只允许 https 地址', 'ms' => 0];
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        if (function_exists('curl_init')) {
            $result = self::withCurl($method, $url, $body, $lines, $timeoutMs);
        } else {
            $result = self::withStream($method, $url, $body, $lines, $timeoutMs);
        }
        $result['ms'] = (int)round((microtime(true) - $start) * 1000);
        return $result;
    }

    private static function withCurl(string $method, string $url, string $body, array $lines, int $timeoutMs): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'curl 初始化失败'];
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, $timeoutMs),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'CommentGuard/1.0 (Typecho)'
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            $reason = ($errno === CURLE_OPERATION_TIMEOUTED) ? '连接或响应超时' : '无法连接（curl ' . $errno . '）';
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $reason];
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['ok' => true, 'status' => $status, 'body' => (string)$response, 'error' => ''];
    }

    private static function withStream(string $method, string $url, string $body, array $lines, int $timeoutMs): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => max(1, (int)ceil($timeoutMs / 1000)),
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
        ]);
        $response = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ((array)($http_response_header ?? []) as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int)$m[1];
            }
        }
        if ($response === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => '无法连接（没有 curl，改用流方式也失败）'];
        }
        return ['ok' => true, 'status' => $status, 'body' => (string)$response, 'error' => ''];
    }

    /** 解析 JSON 响应；不是 JSON 时返回 null */
    public static function json(string $body)
    {
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    }
}
