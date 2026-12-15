<?php
/**
 * CommentGuard 防护记录的写入、统计与查询。
 * 写记录永远不抛异常，不能因为记录失败影响评论。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Log
{
    const RESULT_PASS = 'pass';
    const RESULT_REJECT = 'reject';
    const RESULT_PENDING = 'pending';

    /** 原因代码 => 中文名 */
    public static $reasonNames = [
        'verified' => '验证通过',
        'noscript' => '没带验证凭证',
        'invalid' => '凭证无效',
        'expired' => '凭证过期',
        'replay' => '凭证被重复使用',
        'failed' => '验证未通过',
        'honeypot' => '蜜罐被填',
        'toofast' => '停留时间太短',
        'ratelimit' => '获取验证太频繁',
        'locked' => '连续答错被限制',
        'wrong' => '算术题答错',
        'api_error' => '验证接口异常',
        'config_error' => '密钥或配置有误',
        'unsupported' => '服务器不支持',
        'trackback' => '引用通知被拦'
    ];

    public static function add(string $ip, string $provider, string $result, string $reason, array $extra = []): void
    {
        try {
            $db = CommentGuard_Util::db();
            $db->query($db->insert('table.cg_log')->rows([
                'id' => CommentGuard_Util::randomHex(8),
                'created' => time(),
                'ip' => substr($ip, 0, 64),
                'provider' => substr($provider, 0, 16),
                'result' => substr($result, 0, 12),
                'reason' => substr($reason, 0, 24),
                'cid' => (int)($extra['cid'] ?? 0),
                'author' => CommentGuard_Util::clip($extra['author'] ?? '', 64),
                'detail' => CommentGuard_Util::clip($extra['detail'] ?? '', 255)
            ]));
            if (mt_rand(1, 50) === 1) {
                self::prune((int)CommentGuard_Config::load()['logMax']);
            }
        } catch (Throwable $e) {
            // 忽略
        }
    }

    /** 只保留最新的 $max 条 */
    public static function prune(int $max): void
    {
        try {
            $max = max(100, (int)$max);
            $db = CommentGuard_Util::db();
            $rows = $db->fetchAll($db->select('created')->from('table.cg_log')
                ->order('created', Typecho_Db::SORT_DESC)->offset($max)->limit(1));
            if ($rows) {
                $db->query($db->delete('table.cg_log')->where('created <= ?', (int)$rows[0]['created']));
            }
        } catch (Throwable $e) {
            // 忽略
        }
    }

    public static function clear(): void
    {
        CommentGuard_Util::db()->query(CommentGuard_Util::db()->delete('table.cg_log'));
    }

    /** 某个 IP 在一段时间内某种记录的条数 */
    public static function countSince(string $ip, string $provider, string $reason, int $since): int
    {
        try {
            $db = CommentGuard_Util::db();
            $rows = $db->fetchAll($db->select('COUNT(*) AS n')->from('table.cg_log')
                ->where('ip = ?', $ip)->where('provider = ?', $provider)
                ->where('reason = ?', $reason)->where('created > ?', $since));
            return $rows ? (int)$rows[0]['n'] : 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** 统计：今天、近 7 天的各结果数量，以及拦截原因分布 */
    public static function stats(): array
    {
        $empty = [
            'today' => ['pass' => 0, 'reject' => 0, 'pending' => 0],
            'week' => ['pass' => 0, 'reject' => 0, 'pending' => 0],
            'reasons' => [],
            'providers' => []
        ];
        try {
            $db = CommentGuard_Util::db();
            $now = time();
            $dayStart = mktime(0, 0, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
            $rows = $db->fetchAll($db->select('provider, result, reason, COUNT(*) AS n')->from('table.cg_log')
                ->where('created >= ?', $now - 7 * 86400)->group('provider, result, reason'));
        } catch (Throwable $e) {
            return $empty;
        }
        try {
            $today = $db->fetchAll($db->select('result, COUNT(*) AS n')->from('table.cg_log')
                ->where('created >= ?', $dayStart)->group('result'));
        } catch (Throwable $e) {
            $today = [];
        }
        foreach ((array)$today as $r) {
            if (isset($empty['today'][$r['result']])) {
                $empty['today'][$r['result']] = (int)$r['n'];
            }
        }
        foreach ((array)$rows as $r) {
            if (isset($empty['week'][$r['result']])) {
                $empty['week'][$r['result']] += (int)$r['n'];
            }
            if ($r['result'] === self::RESULT_REJECT) {
                $empty['reasons'][$r['reason']] = ($empty['reasons'][$r['reason']] ?? 0) + (int)$r['n'];
            }
            if ($r['result'] !== self::RESULT_REJECT) {
                $empty['providers'][$r['provider']] = ($empty['providers'][$r['provider']] ?? 0) + (int)$r['n'];
            }
        }
        arsort($empty['reasons']);
        arsort($empty['providers']);
        return $empty;
    }

    /**
     * 记录列表。
     *
     * @return array ['rows' => array, 'total' => int, 'pages' => int]
     */
    public static function page(int $pageNo, int $size, array $filter = []): array
    {
        $db = CommentGuard_Util::db();
        $size = max(5, min(100, $size));
        $pageNo = max(1, $pageNo);

        $condition = static function ($select) use ($filter) {
            if (!empty($filter['result'])) {
                $select->where('result = ?', $filter['result']);
            }
            if (!empty($filter['provider'])) {
                $select->where('provider = ?', $filter['provider']);
            }
            if (!empty($filter['ip'])) {
                $select->where('ip LIKE ?', '%' . substr(trim($filter['ip']), 0, 64) . '%');
            }
            if (!empty($filter['q'])) {
                $word = '%' . substr(trim($filter['q']), 0, 64) . '%';
                $select->where('author LIKE ? OR detail LIKE ?', $word, $word);
            }
            return $select;
        };

        $rows = $db->fetchAll($condition($db->select()->from('table.cg_log'))
            ->order('created', Typecho_Db::SORT_DESC)->order('id', Typecho_Db::SORT_DESC)
            ->offset(($pageNo - 1) * $size)->limit($size));
        $totalRows = $db->fetchAll($condition($db->select('COUNT(*) AS n')->from('table.cg_log')));
        $total = $totalRows ? (int)$totalRows[0]['n'] : 0;

        return ['rows' => (array)$rows, 'total' => $total, 'pages' => (int)ceil($total / $size)];
    }
}
