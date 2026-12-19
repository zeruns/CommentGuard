<?php
/**
 * 后台“评论防护”页面的环境检查：插件有没有正确挂上钩子、数据表和依赖是否就绪。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Health
{
    /** @return array 每项 ['ok' => bool, 'warn' => bool, 'label' => string, 'note' => string] */
    public static function checks(array $cfg): array
    {
        $items = [];

        // 钩子
        $state = self::hookState();
        $items[] = [
            'ok' => $state['ok'], 'warn' => false,
            'label' => '评论钩子',
            'note' => $state['note']
        ];

        $missing = CommentGuard_Installer::missingTables(Typecho_Db::get());
        $items[] = [
            'ok' => !$missing, 'warn' => false,
            'label' => '数据表',
            'note' => $missing ? '缺少：' . implode('、', $missing) . '。停用再启用一次插件即可补上。' : 'cg_used、cg_math、cg_log 都在。'
        ];

        $secret = true;
        try {
            $secret = preg_match('/^[0-9a-f]{64}$/', CommentGuard_Config::secret()) === 1;
        } catch (Throwable $e) {
            $secret = false;
        }
        $items[] = ['ok' => $secret, 'warn' => false, 'label' => '插件密钥', 'note' => $secret ? '已生成。' : '生成失败，请停用再启用一次插件。'];

        $items[] = [
            'ok' => version_compare(PHP_VERSION, '7.2.0', '>='), 'warn' => false,
            'label' => 'PHP 版本', 'note' => PHP_VERSION . '（需要 7.2 及以上）'
        ];

        $gd = extension_loaded('gd');
        $ttf = function_exists('imagettftext');
        $fontFile = __DIR__ . '/assets/LiberationSans-Bold.ttf';
        $items[] = [
            'ok' => $gd, 'warn' => $gd && (!$ttf || !is_readable($fontFile)) && in_array($cfg['provider'], ['math'], true),
            'label' => '算术图片',
            'note' => !$gd ? '没有 GD 扩展，算术图片验证码用不了。'
                : ($ttf && is_readable($fontFile) ? 'GD 和字体都就绪。' : 'GD 可用，但字体加载不了，会改用点阵字体画（比较容易认）。')
        ];

        $curl = function_exists('curl_init');
        $items[] = [
            'ok' => $curl, 'warn' => !$curl && in_array($cfg['provider'], CommentGuard_Config::THIRD_PARTY, true),
            'label' => '访问外部接口',
            'note' => $curl ? 'curl 可用。' : '没有 curl 扩展，会改用 PHP 的流方式调用第三方接口。'
        ];

        foreach (CommentGuard_Config::THIRD_PARTY as $name) {
            $need = self::missingKeys($cfg, $name);
            $used = $cfg['provider'] === $name;
            $items[] = [
                'ok' => !$need || !$used, 'warn' => (bool)$need && !$used,
                'label' => CommentGuard_Config::$providerNames[$name] . '的密钥',
                'note' => !$need ? '已填全。' : '还没有填：' . implode('、', $need) . ($used ? '。当前正用这种方式，评论会按“接口出错”的策略处理！' : '。')
            ];
        }

        $items[] = [
            'ok' => true, 'warn' => $cfg['mode'] === 'monitor',
            'label' => '运行模式',
            'note' => $cfg['mode'] === 'enforce' ? '拦截。' : '只记录不拦截：前台照常做验证，但不拦评论，只记下每条评论“本来会不会被拦”。'
        ];

        return $items;
    }

    /** 评论钩子有没有注册、是不是排在最前面 */
    public static function hookState(): array
    {
        try {
            $row = Typecho_Db::get()->fetchRow(
                Typecho_Db::get()->select('value')->from('table.options')->where('name = ? AND user = 0', 'plugins')
            );
            $plugins = $row ? json_decode((string)$row['value'], true) : null;
        } catch (Throwable $e) {
            $plugins = null;
        }
        if (!is_array($plugins)) {
            return ['ok' => false, 'note' => '读不到已启用插件列表。'];
        }
        if (empty($plugins['activated']['CommentGuard'])) {
            return ['ok' => false, 'note' => '插件没有启用。'];
        }
        $list = isset($plugins['handles']['Widget_Feedback:comment']) && is_array($plugins['handles']['Widget_Feedback:comment'])
            ? $plugins['handles']['Widget_Feedback:comment'] : [];
        $position = 0;
        foreach ($list as $callback) {
            $class = is_array($callback) ? (string)($callback[0] ?? '') : (string)$callback;
            if (strpos($class, 'CommentGuard_Plugin') !== false) {
                return [
                    'ok' => $position === 0,
                    'note' => $position === 0
                        ? '已注册，排在所有其他插件前面（被拦的评论不会触发后面的 AI 审核、微信推送等）。'
                        : '已注册，但排在第 ' . ($position + 1) . ' 位，后面还有 ' . $position . ' 个插件会先处理被拦的评论。'
                ];
            }
            $position++;
        }
        return ['ok' => false, 'note' => '钩子没有注册上。停用再启用一次插件。'];
    }

    private static function missingKeys(array $cfg, string $provider): array
    {
        $map = [
            'aliyun' => ['aliSceneId' => 'Scene ID', 'aliPrefix' => 'prefix', 'aliAkId' => 'AccessKeyId', 'aliAkSecret' => 'AccessKey Secret'],
            'tencent' => ['tcAppId' => 'CaptchaAppId', 'tcAppKey' => 'AppSecretKey', 'tcSecretId' => 'SecretId', 'tcSecretKey' => 'SecretKey'],
            'turnstile' => ['cfSiteKey' => 'Site Key', 'cfSecretKey' => 'Secret Key']
        ];
        $missing = [];
        foreach ($map[$provider] as $key => $label) {
            if (trim((string)($cfg[$key] ?? '')) === '') {
                $missing[] = $label;
            }
        }
        return $missing;
    }
}
