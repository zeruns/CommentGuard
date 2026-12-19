<?php
/**
 * CommentGuard 数据表的创建与清理。
 *
 * 三张表（都带站点表前缀）：
 *   cg_used  工作量证明题目的一次性记录
 *   cg_math  算术题（只存答案的散列）
 *   cg_log   防护记录
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Installer
{
    const TABLES = ['cg_used', 'cg_math', 'cg_log'];

    /** 建表（已存在则跳过）。返回新建的表名。失败抛异常。 */
    public static function install($db): array
    {
        $prefix = (string)$db->getPrefix();
        $mysql = CommentGuard_Util::isMysql($db);
        $index = $mysql ? ', KEY idx_created (created)' : '';
        $tail = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        if ($mysql) {
            // 排序规则跟评论表保持一致，避免以后关联查询时出现排序规则冲突
            $collation = self::commentsCollation($db, $prefix . 'comments');
            if ($collation !== '') {
                $tail .= ' COLLATE ' . $collation;
            }
        }

        $ipIndex = $mysql ? ', KEY idx_ip (ip)' : '';
        $created = [];
        foreach (self::schemas($prefix, $index, $tail, $ipIndex) as $table => $sql) {
            $exists = self::tableExists($db, $table);
            $db->query($sql);
            if (!$exists) {
                $created[] = $table;
            }
        }
        if ($mysql) {
            self::ensureIpIndex($db, $prefix);
        }
        return $created;
    }

    public static function schemas(string $prefix, string $index, string $tail, string $ipIndex = ''): array
    {
        return [
            $prefix . 'cg_used' => "CREATE TABLE IF NOT EXISTS {$prefix}cg_used (
                tok CHAR(64) NOT NULL,
                created BIGINT NOT NULL DEFAULT 0,
                ip VARCHAR(64) NOT NULL DEFAULT '',
                PRIMARY KEY (tok){$index}
            ){$tail}",

            $prefix . 'cg_math' => "CREATE TABLE IF NOT EXISTS {$prefix}cg_math (
                id CHAR(16) NOT NULL,
                ans VARCHAR(64) NOT NULL,
                ip VARCHAR(64) NOT NULL DEFAULT '',
                created BIGINT NOT NULL DEFAULT 0,
                tries INT NOT NULL DEFAULT 0,
                PRIMARY KEY (id){$index}{$ipIndex}
            ){$tail}",

            $prefix . 'cg_log' => "CREATE TABLE IF NOT EXISTS {$prefix}cg_log (
                id CHAR(16) NOT NULL,
                created BIGINT NOT NULL DEFAULT 0,
                ip VARCHAR(64) NOT NULL DEFAULT '',
                provider VARCHAR(16) NOT NULL DEFAULT '',
                result VARCHAR(12) NOT NULL DEFAULT '',
                reason VARCHAR(24) NOT NULL DEFAULT '',
                cid INT NOT NULL DEFAULT 0,
                author VARCHAR(64) NOT NULL DEFAULT '',
                detail VARCHAR(255) NOT NULL DEFAULT '',
                PRIMARY KEY (id){$index}{$ipIndex}
            ){$tail}"
        ];
    }

    /** 老版本建的表没有 ip 索引：启用插件时顺手补上（只处理 MySQL） */
    private static function ensureIpIndex($db, string $prefix): void
    {
        foreach (['cg_math', 'cg_log'] as $name) {
            $table = $prefix . $name;
            try {
                $has = false;
                foreach ((array)$db->fetchAll('SHOW INDEX FROM `' . $table . '`') as $row) {
                    if ((string)($row['Key_name'] ?? '') === 'idx_ip') {
                        $has = true;
                        break;
                    }
                }
                if (!$has) {
                    $db->query('ALTER TABLE `' . $table . '` ADD KEY idx_ip (ip)');
                }
            } catch (Throwable $e) {
                // 补索引失败不影响插件使用
            }
        }
    }

    private static function commentsCollation($db, string $table): string
    {
        try {
            $rows = $db->fetchAll("SELECT TABLE_COLLATION AS c FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . str_replace("'", "''", $table) . "'");
            $collation = $rows ? (string)$rows[0]['c'] : '';
            return preg_match('/^(utf8mb4|utf8)_[0-9a-z_]+$/i', $collation) ? $collation : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function tableExists($db, string $table): bool
    {
        try {
            $db->fetchAll($db->select()->from($table)->limit(1));
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** 还没建的表 */
    public static function missingTables($db): array
    {
        $prefix = (string)$db->getPrefix();
        $missing = [];
        foreach (self::TABLES as $t) {
            if (!self::tableExists($db, $prefix . $t)) {
                $missing[] = $prefix . $t;
            }
        }
        return $missing;
    }
}
