<?php
/**
 * 自建算术图片验证码。
 *
 * 算式由「插件密钥 + 题目编号」确定性地生成，数据库里只存答案的散列。
 * 每道题 5 分钟有效、最多答 3 次、用后作废；每个 IP 发题次数有限制，
 * 连续答错太多会被暂时限制。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Provider_Math
{
    const NAME = 'math';
    /** 题目有效期（秒） */
    const TTL = 300;
    /** 过期题目的清理时间（秒） */
    const KEEP = 1800;
    /** 每道题最多答错次数 */
    const MAX_TRIES = 3;
    /** 每个 IP 在发题窗口内最多拿到的题数 */
    const MAX_ISSUE = 6;
    const ISSUE_WINDOW = 600;
    /** 每个 IP 在窗口内答错这么多次，就暂时不给题 */
    const MAX_WRONG = 5;
    const WRONG_WINDOW = 1800;

    public static function available(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    // ---------- 出题 ----------

    /** 发一道题。返回 ['ok' => bool, 'id' => string, 'reason' => string] */
    public static function issue(array $cfg, string $key, string $ip): array
    {
        if (!self::available()) {
            return ['ok' => false, 'reason' => 'unsupported'];
        }
        $db = CommentGuard_Util::db();
        $now = time();
        try {
            if (mt_rand(1, 20) === 1) {
                $db->query($db->delete('table.cg_math')->where('created < ?', $now - self::KEEP));
            }
            $issued = $db->fetchAll($db->select('COUNT(*) AS n')->from('table.cg_math')
                ->where('ip = ?', $ip)->where('created > ?', $now - self::ISSUE_WINDOW));
            if ($issued && (int)$issued[0]['n'] >= self::MAX_ISSUE) {
                return ['ok' => false, 'reason' => 'ratelimit'];
            }
            if (CommentGuard_Log::countSince($ip, self::NAME, 'wrong', $now - self::WRONG_WINDOW) >= self::MAX_WRONG) {
                return ['ok' => false, 'reason' => 'locked'];
            }
            $id = CommentGuard_Util::randomHex(8);
            $expr = self::expression($key, $id, (string)$cfg['mathLevel']);
            $db->query($db->insert('table.cg_math')->rows([
                'id' => $id,
                'ans' => self::answerHash($key, $id, (int)$expr['answer']),
                'ip' => $ip,
                'created' => $now,
                'tries' => 0
            ]));
            return ['ok' => true, 'id' => $id, 'reason' => ''];
        } catch (Throwable $e) {
            return ['ok' => false, 'reason' => 'unsupported'];
        }
    }

    /** 由题目编号确定算式：['tokens' => ['12', '+', '34'], 'answer' => 46] */
    public static function expression(string $key, string $id, string $level): array
    {
        if ($level === 'easy') {
            $a = 1 + self::pick($key, $id, 'a', 9);
            $b = 1 + self::pick($key, $id, 'b', 9);
            return ['tokens' => [(string)$a, '+', (string)$b], 'answer' => $a + $b];
        }
        if ($level === 'hard') {
            $a = 100 + self::pick($key, $id, 'a', 900);
            $b = 10 + self::pick($key, $id, 'b', 80);
            $c = 10 + self::pick($key, $id, 'c', 80);
            if (self::pick($key, $id, 'o', 2) === 0) {
                return ['tokens' => [(string)$a, '+', (string)$b, '-', (string)$c], 'answer' => $a + $b - $c];
            }
            return ['tokens' => [(string)$a, '-', (string)$b, '+', (string)$c], 'answer' => $a - $b + $c];
        }
        if (self::pick($key, $id, 'o', 2) === 0) {
            $a = 11 + self::pick($key, $id, 'a', 79);
            $b = 11 + self::pick($key, $id, 'b', 79);
            return ['tokens' => [(string)$a, '+', (string)$b], 'answer' => $a + $b];
        }
        $a = 20 + self::pick($key, $id, 'a', 80);
        $b = 1 + self::pick($key, $id, 'b', $a - 1);
        return ['tokens' => [(string)$a, '-', (string)$b], 'answer' => $a - $b];
    }

    private static function pick(string $key, string $id, string $tag, int $mod): int
    {
        $raw = hash_hmac('sha256', "CommentGuard|math|{$id}|{$tag}", $key, true);
        $value = unpack('N', substr($raw, 0, 4));
        return $mod < 1 ? 0 : ($value[1] % $mod);
    }

    private static function answerHash(string $key, string $id, int $answer): string
    {
        return CommentGuard_Util::hmac($key, "ans|{$id}|{$answer}");
    }

    // ---------- 用户在验证面板里作答 ----------

    /**
     * 核对用户输入的答案。
     * 成功返回 ['ok' => true, 'token' => 'math:编号.答案']；
     * 失败返回 ['ok' => false, 'code' => wrong|expired|invalid|toomany]。
     */
    public static function check(string $id, string $answer, string $key, string $ip): array
    {
        $id = strtolower(trim($id));
        $answer = trim($answer);
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        $db = CommentGuard_Util::db();
        try {
            $row = $db->fetchRow($db->select()->from('table.cg_math')->where('id = ?', $id));
            if (!$row) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            if (time() > (int)$row['created'] + self::TTL) {
                $db->query($db->delete('table.cg_math')->where('id = ?', $id));
                return ['ok' => false, 'code' => 'expired'];
            }
            $tries = (int)$row['tries'];
            if ($tries >= self::MAX_TRIES) {
                $db->query($db->delete('table.cg_math')->where('id = ?', $id));
                return ['ok' => false, 'code' => 'toomany'];
            }
            $valid = preg_match('/^\d{1,4}$/', $answer)
                && hash_equals((string)$row['ans'], self::answerHash($key, $id, (int)$answer));
            if (!$valid) {
                $tries++;
                CommentGuard_Log::add($ip, self::NAME, CommentGuard_Log::RESULT_REJECT, 'wrong', [
                    'detail' => '第 ' . $tries . ' 次答错'
                ]);
                if ($tries >= self::MAX_TRIES) {
                    $db->query($db->delete('table.cg_math')->where('id = ?', $id));
                    return ['ok' => false, 'code' => 'wrong', 'retry' => false];
                }
                $db->query($db->update('table.cg_math')->rows(['tries' => $tries])->where('id = ?', $id));
                return ['ok' => false, 'code' => 'wrong', 'retry' => true, 'triesLeft' => self::MAX_TRIES - $tries];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        return ['ok' => true, 'token' => 'math:' . $id . '.' . $answer];
    }

    // ---------- 评论提交时的核对 ----------

    /**
     * 核对凭证（math:编号.答案）。答错会消耗一次作答机会并记一条记录，
     * 这样绕过验证面板、直接往评论接口猜答案的也要受限。
     */
    public static function verify(string $payload, string $key, string $ip): array
    {
        $pos = strpos($payload, '.');
        $id = $pos === false ? '' : substr($payload, 0, $pos);
        $answer = $pos === false ? '' : substr($payload, $pos + 1);
        if (!preg_match('/^[0-9a-f]{16}$/', $id) || !preg_match('/^\d{1,4}$/', $answer)) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '凭证格式不对'];
        }
        $db = CommentGuard_Util::db();
        try {
            $row = $db->fetchRow($db->select()->from('table.cg_math')->where('id = ?', $id));
        } catch (Throwable $e) {
            return ['ok' => false, 'reason' => 'unsupported', 'detail' => '读取题目失败'];
        }
        if (!$row) {
            return ['ok' => false, 'reason' => 'invalid', 'detail' => '题目不存在或已作废'];
        }
        if (time() > (int)$row['created'] + self::TTL) {
            return ['ok' => false, 'reason' => 'expired', 'detail' => '题目已过期'];
        }
        $tries = (int)$row['tries'];
        if ($tries >= self::MAX_TRIES) {
            return ['ok' => false, 'reason' => 'failed', 'detail' => '作答次数已用完'];
        }
        if (!hash_equals((string)$row['ans'], self::answerHash($key, $id, (int)$answer))) {
            $tries++;
            try {
                if ($tries >= self::MAX_TRIES) {
                    $db->query($db->delete('table.cg_math')->where('id = ?', $id));
                } else {
                    $db->query($db->update('table.cg_math')->rows(['tries' => $tries])->where('id = ?', $id));
                }
            } catch (Throwable $e) {
                // 忽略
            }
            // 记录由调用方（判定流程）统一写入，这里不再重复写一条
            return ['ok' => false, 'reason' => 'wrong', 'detail' => '答案不对'];
        }
        // 一次性：并发提交同一份答案时，只有占位成功的那个请求算通过
        $claim = CommentGuard_Util::claimOnce('math', $id, $ip);
        if ($claim === 'used') {
            return ['ok' => false, 'reason' => 'replay', 'detail' => '这道题已经被用过了'];
        }
        if ($claim === 'error') {
            return ['ok' => false, 'reason' => 'unsupported', 'detail' => '记录一次性使用失败（数据表可能不存在）'];
        }
        self::consume($payload);
        return ['ok' => true, 'reason' => 'verified', 'detail' => '算术题通过'];
    }

    /** 验证通过后作废这道题，避免同一个凭证重复使用 */
    public static function consume(string $payload): void
    {
        $pos = strpos($payload, '.');
        $id = $pos === false ? '' : substr($payload, 0, $pos);
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            return;
        }
        try {
            CommentGuard_Util::db()->query(
                CommentGuard_Util::db()->delete('table.cg_math')->where('id = ?', $id)
            );
        } catch (Throwable $e) {
            // 忽略
        }
    }

    /** 题目是否还可以显示图片 */
    public static function isLive(string $id): bool
    {
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            return false;
        }
        try {
            $row = CommentGuard_Util::db()->fetchRow(
                CommentGuard_Util::db()->select('created')->from('table.cg_math')->where('id = ?', $id)
            );
        } catch (Throwable $e) {
            return false;
        }
        return $row && time() <= (int)$row['created'] + self::TTL;
    }

    // ---------- 画图 ----------

    /**
     * 输出验证码图片（PNG）。每次调用噪点、颜色、位置都不同，算式不变。
     *
     * @return bool 成功输出返回 true
     */
    public static function render(string $key, string $id, string $level): bool
    {
        if (!self::available()) {
            return false;
        }
        $expr = self::expression($key, $id, $level);
        $font = dirname(__DIR__) . '/assets/LiberationSans-Bold.ttf';
        $ttf = function_exists('imagettfbbox') && is_readable($font);
        $scale = $ttf ? 1 : 3;    // 没有字体文件时用内置点阵字体，先画小图再放大 3 倍
        $height = 56;
        $size = $ttf ? 25 : 5;
        $gap = $ttf ? 12 : 4;
        $pad = $ttf ? 16 : 5;

        $widths = [];
        $sum = 2 * $pad + 10;
        foreach ($expr['tokens'] as $token) {
            $w = $ttf ? self::textWidth($size, $font, $token) : strlen($token) * imagefontwidth($size) * 2;
            if ($token === '+' || $token === '-') {
                $w += $gap;
                $sum += $gap;
            }
            $widths[] = $w;
            $sum += $w;
        }
        $smallWidth = (int)ceil($sum / $scale);
        $smallHeight = (int)ceil($height / $scale);
        $width = $smallWidth * $scale;

        $canvas = imagecreatetruecolor(max(1, $smallWidth), max(1, $smallHeight));
        $bg = imagecolorallocate($canvas, 251, 251, 248);
        imagefill($canvas, 0, 0, $bg);

        $x = (int)ceil($pad / $scale);
        $baseY = $ttf ? 38 : 4;
        foreach ($expr['tokens'] as $i => $token) {
            if ($token === '+' || $token === '-') {
                $x += (int)ceil($gap / $scale);
            }
            $color = imagecolorallocate($canvas, mt_rand(25, 105), mt_rand(25, 105), mt_rand(25, 105));
            if ($ttf) {
                imagettftext($canvas, $size, mt_rand(-16, 16), $x, $baseY + mt_rand(-4, 4), $color, $font, $token);
            } else {
                imagestring($canvas, $size, $x, $baseY + mt_rand(-1, 1), $token, $color);
            }
            $x += (int)ceil(($widths[$i] + ($ttf ? 4 : 2)) / $scale);
        }

        if ($scale === 1) {
            $img = $canvas;
        } else {
            $img = imagecreatetruecolor($width, $height);
            $bg2 = imagecolorallocate($img, 251, 251, 248);
            imagefill($img, 0, 0, $bg2);
            imagecopyresized($img, $canvas, 0, 0, 0, 0, $width, $height, $smallWidth, $smallHeight);
            imagedestroy($canvas);
        }

        // 噪点：几条波浪线和散点，颜色浅，不遮字
        for ($line = 0; $line < 3; $line++) {
            $gray = mt_rand(150, 205);
            $color = imagecolorallocate($img, $gray, $gray, $gray);
            $amp = mt_rand(5, 13);
            $period = mt_rand(40, 90);
            $phase = mt_rand(0, 628) / 100;
            $base = mt_rand(14, $height - 14);
            $prevY = null;
            for ($px = 0; $px < $width; $px++) {
                $py = (int)round($base + $amp * sin($px / $period + $phase));
                if ($prevY !== null) {
                    imageline($img, $px - 1, $prevY, $px, $py, $color);
                }
                $prevY = $py;
            }
        }
        for ($i = 0; $i < 90; $i++) {
            $gray = mt_rand(120, 235);
            imagesetpixel($img, mt_rand(0, $width - 1), mt_rand(0, $height - 1), imagecolorallocate($img, $gray, $gray, $gray));
        }

        imagepng($img, null, 7);
        imagedestroy($img);
        return true;
    }

    private static function textWidth(int $size, string $font, string $text): int
    {
        $box = imagettfbbox($size, 0, $font, $text);
        if (!is_array($box)) {
            return strlen($text) * (int)($size * 0.6);
        }
        return max(1, (int)abs($box[2] - $box[0]));
    }
}
