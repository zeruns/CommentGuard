<?php
/**
 * CommentGuard 设置的默认值、读取、保存，以及插件密钥。
 *
 * 设置存在独立选项 plugin:CommentGuard_settings 里（Typecho 停用插件时只会删除
 * plugin:CommentGuard 那一项），这样停用再启用后设置还在。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Config
{
    const OPTION = 'plugin:CommentGuard_settings';
    const OPTION_SECRET = 'plugin:CommentGuard_secret';

    /** 全部验证方式 */
    const PROVIDERS = ['pow', 'math', 'aliyun', 'tencent', 'turnstile'];
    /** 需要外部接口的验证方式 */
    const THIRD_PARTY = ['aliyun', 'tencent', 'turnstile'];
    /** 可以作为备用方式的（不依赖外部服务） */
    const FALLBACKS = ['pow', 'math'];

    public static $providerNames = [
        'pow' => '自建·工作量证明',
        'math' => '自建·算术图片',
        'aliyun' => '阿里云验证码',
        'tencent' => '腾讯云验证码',
        'turnstile' => 'Cloudflare Turnstile'
    ];

    public static function defaults(): array
    {
        return [
            'mode' => 'enforce',             // enforce 拦截；monitor 只记录
            'provider' => 'pow',
            'fallback' => '',
            'missingPolicy' => 'reject',     // 没带凭证：reject 拒绝；pending 转待审核
            'errorPolicy' => 'pending',      // 第三方接口出错：pending 转待审核；reject 拒绝
            'powBits' => '16',               // 难度（位数）
            'mathLevel' => 'normal',
            'minDwell' => '2',               // 最短停留时间（秒）
            'honeypot' => '1',
            'skipLoggedIn' => '1',
            'blockTrackback' => '0',
            'scope' => '',
            'aliMode' => 'popup',
            'aliSceneId' => '',
            'aliPrefix' => '',
            'aliAkId' => '',
            'aliAkSecret' => '',
            'tcAppId' => '',
            'tcAppKey' => '',
            'tcSecretId' => '',
            'tcSecretKey' => '',
            'cfSiteKey' => '',
            'cfSecretKey' => '',
            'logMax' => '2000'
        ];
    }

    /** 数据库里保存的原始设置（没有则返回空数组） */
    public static function saved(): array
    {
        try {
            $row = Typecho_Db::get()->fetchRow(
                Typecho_Db::get()->select('value')->from('table.options')
                    ->where('name = ? AND user = 0', self::OPTION)
            );
        } catch (Throwable $e) {
            return [];
        }
        if (empty($row['value'])) {
            return [];
        }
        $value = json_decode((string)$row['value'], true);
        return is_array($value) ? $value : [];
    }

    /** 一次请求内缓存的设置 */
    private static $cache = null;
    /** 插件密钥的缓存 */
    private static $secret = null;

    /** 清掉缓存（测试或保存设置后重新读取用） */
    public static function flush(): void
    {
        self::$cache = null;
        self::$secret = null;
    }

    /** 合并默认值并清洗后的设置（一次请求内缓存） */
    public static function load(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $cfg = array_merge(self::defaults(), self::saved());
        return self::$cache = self::sanitize($cfg);
    }

    public static function sanitize(array $cfg): array
    {
        $cfg = array_merge(self::defaults(), $cfg);
        $out = [];
        foreach (array_keys(self::defaults()) as $key) {
            $out[$key] = $cfg[$key];
        }
        $cfg = $out;
        $cfg['mode'] = ($cfg['mode'] === 'monitor') ? 'monitor' : 'enforce';
        $cfg['provider'] = in_array($cfg['provider'], self::PROVIDERS, true) ? $cfg['provider'] : 'pow';
        $cfg['fallback'] = in_array($cfg['fallback'], self::FALLBACKS, true) ? $cfg['fallback'] : '';
        if ($cfg['fallback'] === $cfg['provider']) {
            $cfg['fallback'] = '';
        }
        $cfg['missingPolicy'] = ($cfg['missingPolicy'] === 'pending') ? 'pending' : 'reject';
        $cfg['errorPolicy'] = ($cfg['errorPolicy'] === 'reject') ? 'reject' : 'pending';
        $cfg['powBits'] = in_array((string)$cfg['powBits'], ['12', '16', '20'], true) ? (string)$cfg['powBits'] : '16';
        $cfg['mathLevel'] = in_array($cfg['mathLevel'], ['easy', 'normal', 'hard'], true) ? $cfg['mathLevel'] : 'normal';
        $cfg['aliMode'] = ($cfg['aliMode'] === 'invisible') ? 'invisible' : 'popup';
        $cfg['minDwell'] = (string)max(0, min(60, (int)$cfg['minDwell']));
        $cfg['logMax'] = (string)max(100, min(50000, (int)$cfg['logMax']));
        foreach (['honeypot', 'skipLoggedIn', 'blockTrackback'] as $k) {
            $cfg[$k] = (string)(int)$cfg[$k] === '0' ? '0' : '1';
        }
        foreach (['scope', 'aliSceneId', 'aliPrefix', 'aliAkId', 'aliAkSecret', 'tcAppId', 'tcAppKey',
                  'tcSecretId', 'tcSecretKey', 'cfSiteKey', 'cfSecretKey'] as $k) {
            $cfg[$k] = trim(substr((string)$cfg[$k], 0, 512));
        }
        $cfg['tcAppId'] = preg_replace('/\D/', '', $cfg['tcAppId']);
        return $cfg;
    }

    /**
     * 保存设置。settings 里不认识的键会被丢掉。
     *
     * 同时写两处：
     *   plugin:CommentGuard          标准位置，后台“设置插件”页面从这里读已保存的值
     *   plugin:CommentGuard_settings 自己留一份，Typecho 停用插件时会删掉前一个，重新启用靠它恢复
     */
    public static function save(array $settings, bool $isInit): void
    {
        $current = self::saved();
        if ($isInit && $current) {
            // 重新启用：以之前保存的为准，表单里的默认值不覆盖
            $cfg = self::sanitize($current);
        } else {
            $cfg = self::sanitize(array_merge($current, $settings));
        }
        self::store('plugin:' . CommentGuard_Plugin::NAME, $cfg);
        self::store(self::OPTION, $cfg);
        self::flush();
    }

    /** 写一行选项（name 已带 plugin: 前缀） */
    private static function store(string $name, array $cfg): void
    {
        $db = Typecho_Db::get();
        $value = json_encode($cfg, JSON_UNESCAPED_UNICODE);
        $row = $db->fetchRow($db->select('name', 'user')->from('table.options')->where('name = ?', $name));
        if ($row) {
            $db->query($db->update('table.options')->rows(['value' => $value])
                ->where('name = ?', $name)->where('user = ?', $row['user']));
        } else {
            $db->query($db->insert('table.options')->rows(['name' => $name, 'value' => $value, 'user' => 0]));
        }
    }

    /** 第三方方式的密钥是否填全了 */
    public static function hasKeys(array $cfg, string $provider): bool
    {
        switch ($provider) {
            case 'aliyun':
                return $cfg['aliSceneId'] !== '' && $cfg['aliPrefix'] !== ''
                    && $cfg['aliAkId'] !== '' && $cfg['aliAkSecret'] !== '';
            case 'tencent':
                return $cfg['tcAppId'] !== '' && $cfg['tcAppKey'] !== ''
                    && $cfg['tcSecretId'] !== '' && $cfg['tcSecretKey'] !== '';
            case 'turnstile':
                return $cfg['cfSiteKey'] !== '' && $cfg['cfSecretKey'] !== '';
        }
        return true;
    }

    /** 插件密钥（64 位十六进制）。没有就生成一个。 */
    public static function secret(): string
    {
        if (self::$secret !== null) {
            return self::$secret;
        }
        $db = Typecho_Db::get();
        $row = $db->fetchRow($db->select('value')->from('table.options')
            ->where('name = ? AND user = 0', self::OPTION_SECRET));
        $secret = $row ? trim((string)$row['value']) : '';
        if (!preg_match('/^[0-9a-f]{64}$/', $secret)) {
            $secret = self::ensureSecret();
        }
        return self::$secret = $secret;
    }

    public static function ensureSecret(): string
    {
        $db = Typecho_Db::get();
        $row = $db->fetchRow($db->select('value')->from('table.options')
            ->where('name = ? AND user = 0', self::OPTION_SECRET));
        $secret = $row ? trim((string)$row['value']) : '';
        if (preg_match('/^[0-9a-f]{64}$/', $secret)) {
            return $secret;
        }
        $secret = bin2hex(random_bytes(32));
        if ($row) {
            $db->query($db->update('table.options')->rows(['value' => $secret])
                ->where('name = ?', self::OPTION_SECRET));
        } else {
            $db->query($db->insert('table.options')->rows([
                'name' => self::OPTION_SECRET, 'value' => $secret, 'user' => 0
            ]));
        }
        return $secret;
    }

    /** 按用途派生子密钥，让几个地方的 HMAC 互不相关 */
    public static function key(string $purpose): string
    {
        return hash_hmac('sha256', 'CommentGuard|' . $purpose, self::secret(), true);
    }

    /** 清空全部设置和密钥（“恢复默认设置”用） */
    public static function reset(): void
    {
        $db = Typecho_Db::get();
        $db->query($db->delete('table.options')->where('name = ?', self::OPTION));
        $db->query($db->delete('table.options')->where('name = ?', self::OPTION_SECRET));
    }
}
