<?php
/**
 * CommentGuard 的判定流程：一次评论提交要不要拦、放行还是转待审核。
 *
 * 这里只做判断，不直接抛异常；抛异常和写记录由 Plugin.php 负责。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Guard
{
    /** 拦截原因 => 给访客看的提示 */
    public static $messages = [
        'noscript' => '评论没有提交：没有通过人机验证。请刷新页面后重试；如果仍然不行，请确认浏览器已启用 JavaScript。',
        'invalid' => '人机验证没有通过，请重新提交。',
        'expired' => '验证已过期，请重新提交。',
        'replay' => '这次的验证已经用过了，请重新提交。',
        'failed' => '人机验证没有通过，请重试。',
        'wrong' => '算术题答案不对，请重新提交。',
        'honeypot' => '评论没有提交成功，请刷新页面后重试。',
        'toofast' => '操作太快了，请稍等几秒再提交评论。',
        'ratelimit' => '获取验证的次数太多，请 10 分钟后再试。',
        'locked' => '验证答错的次数太多，请 30 分钟后再试。',
        'api_error' => '验证服务暂时不可用，请稍后重试。',
        'config_error' => '验证码配置有误，请联系站长。',
        'unsupported' => '服务器暂不支持当前的验证方式，请联系站长。'
    ];

    /** 需要调用外部接口时才会出现的原因 */
    const OUTAGE = ['api_error', 'config_error', 'unsupported'];

    public static function isLoggedIn(): bool
    {
        try {
            return (bool)Typecho_Widget::widget('Widget_User')->hasLogin();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** 把路径变成统一的写法：以 / 开头、去掉结尾的 /、去掉开头的 /index.php */
    public static function normalizePath(string $path): string
    {
        $path = '/' . ltrim(trim($path), '/');
        $path = preg_replace('#^/index\.php#i', '', $path);
        $path = preg_replace('#/comment/?$#', '', $path);
        $path = rtrim($path, '/');
        return $path === '' ? '/' : $path;
    }

    /**
     * 设置里的“仅对以下内容生效”：每一项可以是文章 cid，也可以是路径。
     * 路径能直接比对；cid 这里比对不了时返回 true（由服务端评论钩子按 cid 再判断一次）。
     */
    public static function pathInScope(array $cfg, string $path): bool
    {
        $items = self::scopeItems((string)$cfg['scope']);
        if ($items === null) {
            return true;
        }
        $path = self::normalizePath($path);
        foreach ($items as $item) {
            if (ctype_digit($item)) {
                return true;
            }
            if (self::normalizePath($item) === $path) {
                return true;
            }
        }
        return false;
    }

    /** 服务端评论钩子用的判断（能拿到 cid） */
    public static function inScope(array $cfg, int $cid, string $path): bool
    {
        $items = self::scopeItems((string)$cfg['scope']);
        if ($items === null) {
            return true;
        }
        $path = self::normalizePath($path);
        foreach ($items as $item) {
            if (ctype_digit($item)) {
                if ($cid > 0 && (int)$item === $cid) {
                    return true;
                }
            } elseif (self::normalizePath($item) === $path) {
                return true;
            }
        }
        return false;
    }

    /** 设置里的条目是否全都是文章 cid（数字） */
    public static function scopeIsCidOnly(array $cfg): bool
    {
        $items = self::scopeItems((string)$cfg['scope']);
        if ($items === null || $items === []) {
            return false;
        }
        foreach ($items as $item) {
            if (!ctype_digit($item)) {
                return false;
            }
        }
        return true;
    }

    /** 返回设置里的条目；没填返回 null（表示全部生效） */
    private static function scopeItems(string $scope)
    {
        $scope = trim($scope);
        if ($scope === '') {
            return null;
        }
        $items = [];
        foreach (preg_split('/[\s,，;；]+/u', $scope) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * 判定一次评论提交。
     *
     * @param array $comment Typecho 组装好的评论数组
     * @param array $post 原始的 POST 数据
     * @param string $path 评论地址去掉结尾 /comment 之后的路径
     * @return array ['action' => pass|reject|pending, 'provider' => string, 'reason' => string,
     *               'detail' => string, 'log' => bool, 'message' => string]
     */
    public static function evaluate(array $comment, array $post, string $path, string $ip): array
    {
        $cfg = CommentGuard_Config::load();
        $cid = isset($comment['cid']) ? (int)$comment['cid'] : 0;
        if (!self::inScope($cfg, $cid, $path)) {
            return self::decision('pass', '', 'noscope', '', false);
        }
        if ($cfg['skipLoggedIn'] === '1' && self::isLoggedIn()) {
            return self::decision('pass', '', 'skipped', '已登录用户', false);
        }

        // 蜜罐：这个字段对人来说是隐藏的，被填了就是机器人
        if ($cfg['honeypot'] === '1' && trim((string)($post[CommentGuard_Util::FIELD_HONEYPOT] ?? '')) !== '') {
            return self::decision('reject', '', 'honeypot', '隐藏字段被填写', true);
        }

        // 停留时间：页面加载后不到设定的秒数就提交
        $loaded = (string)($post[CommentGuard_Util::FIELD_TIME] ?? '');
        if (preg_match('/^\d{1,16}$/', $loaded)) {
            $elapsedMs = (int)round(microtime(true) * 1000) - (int)$loaded;
            if ($elapsedMs >= 0 && $elapsedMs < (int)$cfg['minDwell'] * 1000) {
                return self::decision('reject', '', 'toofast', '页面加载后 ' . $elapsedMs . ' 毫秒就提交', true);
            }
        }

        $token = trim((string)($post[CommentGuard_Util::FIELD_TOKEN] ?? ''));
        if ($token === '') {
            if ($cfg['missingPolicy'] === 'pending') {
                return self::decision('pending', '', 'noscript', '没带凭证，按设置转为待审核', true);
            }
            return self::decision('reject', '', 'noscript', '没带凭证', true);
        }
        if (strlen($token) > CommentGuard_Util::MAX_TOKEN
            || !preg_match('/^(pow|math|ali|tc|cf):(.+)$/s', $token, $m)) {
            return self::decision('reject', '', 'invalid', '凭证不是本插件签发的格式', true);
        }

        $provider = CommentGuard_Util::$prefixes[$m[1]];
        $payload = $m[2];
        $allowed = [$cfg['provider']];
        if ($cfg['fallback'] !== '') {
            $allowed[] = $cfg['fallback'];
        }
        if (!in_array($provider, $allowed, true)) {
            return self::decision('reject', $provider, 'invalid', '不在允许的验证方式内', true);
        }

        try {
            switch ($provider) {
                case 'pow':
                    $r = CommentGuard_Provider_Pow::verify($payload, $cfg, CommentGuard_Config::key('pow'), $ip);
                    break;
                case 'math':
                    $r = CommentGuard_Provider_Math::verify($payload, CommentGuard_Config::key('math'), $ip);
                    break;
                case 'aliyun':
                    $r = CommentGuard_Provider_Aliyun::verify($payload, $cfg, $ip);
                    break;
                case 'tencent':
                    $parts = explode('|', $payload, 2);
                    $r = CommentGuard_Provider_Tencent::verify($parts[0], $parts[1] ?? '', $cfg, $ip);
                    break;
                default:
                    // 只认站点地址里的主机名：请求头里的 Host 可以伪造
                    $r = CommentGuard_Provider_Turnstile::verify($payload, $cfg, $ip, [CommentGuard_Util::siteHost()]);
            }
        } catch (Throwable $e) {
            $r = ['ok' => false, 'reason' => 'unsupported', 'detail' => '核对时出错：' . CommentGuard_Util::clip($e->getMessage(), 120)];
        }

        if (!empty($r['ok'])) {
            return self::decision('pass', $provider, 'verified', (string)($r['detail'] ?? ''), true);
        }
        $reason = (string)($r['reason'] ?? 'failed');
        $detail = (string)($r['detail'] ?? '');
        if (in_array($reason, self::OUTAGE, true)) {
            if ($cfg['errorPolicy'] === 'reject') {
                return self::decision('reject', $provider, $reason, $detail, true);
            }
            return self::decision('pending', $provider, $reason, $detail, true);
        }
        return self::decision('reject', $provider, $reason, $detail, true);
    }

    private static function decision(string $action, string $provider, string $reason, string $detail, bool $log): array
    {
        return [
            'action' => $action,
            'provider' => $provider,
            'reason' => $reason,
            'detail' => $detail,
            'log' => $log,
            'message' => (string)(self::$messages[$reason] ?? self::$messages['failed'])
        ];
    }
}
