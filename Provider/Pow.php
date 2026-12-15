<?php
/**
 * 自建工作量证明。
 *
 * 流程：服务端发一道签过名的题 {n 随机数, e 过期时间, b 要求的十六进制 0 个数, s 签名}，
 * 浏览器找一个计数器 k，使 SHA-256(题目固定部分 + k 的 8 位十六进制) 开头有 b 个 0。
 * 服务端只做一次哈希就能核对，题目用过一次即作废。
 *
 * 固定部分恰好 64 字节（n|e|s| 后面补句点到 64），这样浏览器每试一个 k 只需做一次压缩。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Provider_Pow
{
    const NAME = 'pow';
    /** 题目有效期（秒） */
    const TTL = 600;
    /** 一次性记录的保留时间（秒） */
    const KEEP = 172800;

    /** 发题 */
    public static function issue(array $cfg, string $key): array
    {
        $hexZeros = self::zeros($cfg);
        $nonce = CommentGuard_Util::randomHex(8);
        $expire = time() + self::TTL;
        return [
            'n' => $nonce,
            'e' => $expire,
            'b' => $hexZeros,
            's' => self::sign($key, $nonce, $expire, $hexZeros)
        ];
    }

    /** 设置里的位数换成十六进制 0 的个数 */
    public static function zeros(array $cfg): int
    {
        return max(1, min(8, (int)$cfg['powBits'] / 4));
    }

    private static function sign(string $key, string $nonce, int $expire, int $hexZeros): string
    {
        return CommentGuard_Util::hmac($key, "pow|{$nonce}|{$expire}|{$hexZeros}", 32);
    }

    /** 浏览器要算的那 64 字节 */
    public static function fixed(string $nonce, int $expire, string $sig): string
    {
        return str_pad("{$nonce}|{$expire}|{$sig}|", 64, '.', STR_PAD_RIGHT);
    }

    /** 核对一个答案 */
    public static function verify(string $payload, array $cfg, string $key, string $ip): array
    {
        $raw = CommentGuard_Util::b64urlDecode($payload);
        $data = ($raw === false || strlen($raw) > 512) ? null : json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '凭证不是合法的 JSON'];
        }
        $nonce = (string)($data['n'] ?? '');
        $expire = (int)($data['e'] ?? 0);
        $zeros = (int)($data['b'] ?? 0);
        $sig = (string)($data['s'] ?? '');
        $counter = $data['k'] ?? null;

        if (!preg_match('/^[0-9a-f]{16}$/', $nonce) || !preg_match('/^[0-9a-f]{32}$/', $sig)) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '题目字段不合法'];
        }
        if ($zeros !== self::zeros($cfg)) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '难度与当前设置不一致'];
        }
        if (!hash_equals(self::sign($key, $nonce, $expire, $zeros), $sig)) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '题目签名不对'];
        }
        $now = time();
        if ($expire < $now) {
            return ['ok' => false, 'reason' => 'expired', 'detail' => '题目已过期'];
        }
        if ($expire > $now + self::TTL + 120) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '过期时间超出范围'];
        }
        if (!is_int($counter) || $counter < 0 || $counter > 0xFFFFFFFF) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '计数器不合法'];
        }

        $hash = hash('sha256', self::fixed($nonce, $expire, $sig) . sprintf('%08x', $counter));
        if (substr($hash, 0, $zeros) !== str_repeat('0', $zeros)) {
            return ['ok' => false, 'reason' => 'failed', 'detail' => '工作量不足'];
        }

        // 一次性：同一个随机数只能用一次
        $tok = hash('sha256', 'pow|' . $nonce);
        try {
            $db = CommentGuard_Util::db();
            $row = $db->fetchRow($db->select('tok')->from('table.cg_used')->where('tok = ?', $tok));
            if ($row) {
                return ['ok' => false, 'reason' => 'replay', 'detail' => '题目已经被用过'];
            }
            $db->query($db->insert('table.cg_used')->rows(['tok' => $tok, 'created' => $now, 'ip' => $ip]));
        } catch (Throwable $e) {
            // 插入失败：如果是并发重复（另一个请求刚用了这道题），按重复使用处理
            try {
                $again = CommentGuard_Util::db()->fetchRow(
                    CommentGuard_Util::db()->select('tok')->from('table.cg_used')->where('tok = ?', $tok)
                );
                if ($again) {
                    return ['ok' => false, 'reason' => 'replay', 'detail' => '题目已经被用过'];
                }
            } catch (Throwable $e2) {
                // 忽略
            }
            return ['ok' => false, 'reason' => 'unsupported', 'detail' => '记录一次性使用失败（数据表可能不存在）'];
        }
        if (mt_rand(1, 100) === 1) {
            try {
                $db->query($db->delete('table.cg_used')->where('created < ?', $now - self::KEEP));
            } catch (Throwable $e) {
                // 忽略
            }
        }
        return ['ok' => true, 'reason' => 'verified', 'detail' => '尝试次数 ' . $counter];
    }
}
