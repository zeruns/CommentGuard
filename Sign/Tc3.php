<?php
/**
 * 腾讯云 API 3.0 签名（TC3-HMAC-SHA256）。
 * 算法按腾讯云官方文档《签名方法 v3》，写法与官方示例一致：
 * 参与签名的头是 content-type、host、x-tc-action 三个。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Sign_Tc3
{
    /**
     * 生成一个 POST JSON 请求的请求头。
     *
     * @param string $service 产品简称（域名第一段），例如 captcha
     * @param int $timestamp 请求时间戳（秒），不传取当前时间
     * @return array
     */
    public static function post(string $secretId, string $secretKey, string $service, string $host, string $action,
                                string $version, string $payload, int $timestamp = 0): array
    {
        $timestamp = $timestamp > 0 ? $timestamp : time();
        $algorithm = 'TC3-HMAC-SHA256';
        $date = gmdate('Y-m-d', $timestamp);

        $canonicalHeaders = 'content-type:application/json; charset=utf-8'
            . "\nhost:{$host}\nx-tc-action:" . strtolower($action) . "\n";
        $signedHeaders = 'content-type;host;x-tc-action';
        $canonicalRequest = "POST\n/\n\n{$canonicalHeaders}\n{$signedHeaders}\n" . hash('sha256', $payload);

        $credentialScope = "{$date}/{$service}/tc3_request";
        $stringToSign = "{$algorithm}\n{$timestamp}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $secretDate = hash_hmac('sha256', $date, 'TC3' . $secretKey, true);
        $secretService = hash_hmac('sha256', $service, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature = hash_hmac('sha256', $stringToSign, $secretSigning);

        return [
            'Authorization' => "{$algorithm} Credential={$secretId}/{$credentialScope}, "
                . "SignedHeaders={$signedHeaders}, Signature={$signature}",
            'Content-Type' => 'application/json; charset=utf-8',
            'Host' => $host,
            'X-TC-Action' => $action,
            'X-TC-Version' => $version,
            'X-TC-Timestamp' => (string)$timestamp
        ];
    }
}
