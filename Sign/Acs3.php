<?php
/**
 * 阿里云 OpenAPI 3.0 签名（ACS3-HMAC-SHA256）。
 * 算法按阿里云官方文档《V3 请求结构和签名》：对规范请求做 SHA-256，
 * 再用 AccessKey Secret 直接做一次 HMAC-SHA256（这里没有逐级派生密钥的步骤）。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Sign_Acs3
{
    /**
     * 生成一个 GET 请求的地址和请求头。
     *
     * @return array ['url' => string, 'headers' => array]
     */
    public static function get(string $accessKeyId, string $accessKeySecret, string $host, string $action,
                               string $version, array $params, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        ksort($params);
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs[] = rawurlencode((string)$name) . '=' . rawurlencode((string)$value);
        }
        $query = implode('&', $pairs);

        $payloadHash = hash('sha256', '');
        $signed = [
            'host' => $host,
            'x-acs-action' => $action,
            'x-acs-content-sha256' => $payloadHash,
            'x-acs-date' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'x-acs-signature-nonce' => CommentGuard_Util::randomHex(16),
            'x-acs-version' => $version
        ];
        ksort($signed);

        $canonicalHeaders = '';
        foreach ($signed as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim($value) . "\n";
        }
        $signedHeaders = implode(';', array_keys($signed));

        $canonicalRequest = "GET\n/\n{$query}\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $stringToSign = "ACS3-HMAC-SHA256\n" . hash('sha256', $canonicalRequest);
        $signature = hash_hmac('sha256', $stringToSign, $accessKeySecret);

        $headers = [
            'Authorization' => "ACS3-HMAC-SHA256 Credential={$accessKeyId},"
                . "SignedHeaders={$signedHeaders},Signature={$signature}"
        ];
        foreach ($signed as $name => $value) {
            $headers[$name === 'host' ? 'Host' : $name] = $value;
        }
        return ['url' => "https://{$host}/?{$query}", 'headers' => $headers];
    }
}
