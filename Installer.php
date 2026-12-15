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

        $created = [];
        foreach (self::schemas($prefix, $index, $tail) as $table => $sql) {
            $exists = self::tableExists($db, $table);
            $db->query($sql);
            if (!$exists) {
                $created[] = $table;
            }
        }
        return $created;
    }

    public static function schemas(string $prefix, string $index, string $tail): array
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
                PRIMARY KEY (id){$index}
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
                PRIMARY KEY (id){$index}
            ){$tail}"
        ];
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

    /** 清空全部数据（保留表结构） */
    public static function clearData($db): void
    {
        foreach (self::TABLES as $t) {
            if (self::tableExists($db, (string)$db->getPrefix() . $t)) {
                $db->query($db->delete('table.' . $t));
            }
        }
    }

    /** 删除数据表（卸载用）。返回删掉的表。 */
    public static function dropAll($db): array
    {
        $prefix = (string)$db->getPrefix();
        $dropped = [];
        foreach (self::TABLES as $t) {
            if (!self::tableExists($db, $prefix . $t)) {
                continue;
            }
            $db->query('DROP TABLE IF EXISTS ' . $prefix . $t);
            $dropped[] = $prefix . $t;
        }
        return $dropped;
    }
}
