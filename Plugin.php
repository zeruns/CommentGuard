<?php
/**
 * CommentGuard 评论防垃圾
 *
 * 访客提交评论时做一次人机验证，验证方式可以选：自建工作量证明（无感）、自建算术图片、
 * 阿里云验证码、腾讯云验证码、Cloudflare Turnstile。没带验证凭证的评论默认直接拒绝。
 *
 * @package CommentGuard
 * @author zeruns
 * @copyright 2026 zeruns
 * @license GNU General Public License v2.0 (see LICENSE)
 * @version 1.0.5
 * @since 1.2.0
 * @link https://blog.zeruns.com
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Plugin implements Typecho_Plugin_Interface
{
    const VERSION = '1.0.5';
    const NAME = 'CommentGuard';
    const ACTION = 'comment-guard';
    const PANEL = 'CommentGuard/records.php';
    /** 后台“管理”菜单的编号 */
    const MENU_MANAGE = 3;

    /** 蜜罐输入框的样式类名（前端脚本按这个类名往评论表单里放一个隐藏输入框） */
    const HONEYPOT_CLASS = 'cg-hp';

    public static function activate()
    {
        try {
            CommentGuard_Installer::install(Typecho_Db::get());
            CommentGuard_Config::ensureSecret();
        } catch (Throwable $e) {
            throw new Typecho_Plugin_Exception(_t('CommentGuard 建表失败：%s', $e->getMessage()));
        }
        Helper::addAction(self::ACTION, 'CommentGuard_Action');
        Helper::addPanel(self::MENU_MANAGE, self::PANEL, '评论防护', '评论防垃圾记录与自检', 'administrator');
        return _t('CommentGuard 已启用：默认用自建的工作量证明，没带验证凭证的评论会被直接拒绝。'
            . '可以先在插件设置里把运行模式改成“只记录不拦截”观察几天。');
    }

    public static function deactivate()
    {
        Helper::removeAction(self::ACTION);
        Helper::removePanel(self::MENU_MANAGE, self::PANEL);
        return _t('CommentGuard 已停用。验证不再进行；数据表、记录和设置都保留着，重新启用后继续有效。');
    }

    /**
     * 设置保存。存在独立的选项里，停用插件不会被 Typecho 删掉。
     */
    public static function configHandle($settings, $isInit)
    {
        CommentGuard_Config::save(is_array($settings) ? $settings : [], (bool)$isInit);
    }

    /** 保存设置后给站长的提醒 */
    public static function configCheck($settings)
    {
        if (!is_array($settings)) {
            return '';
        }
        $cfg = CommentGuard_Config::sanitize($settings);
        if (in_array($cfg['provider'], CommentGuard_Config::THIRD_PARTY, true)) {
            if (!CommentGuard_Config::hasKeys($cfg, $cfg['provider'])) {
                return _t('当前验证方式需要的密钥还没有填全，请到“评论防护”页面的自检里补齐并测试。');
            }
            if ($cfg['fallback'] === '') {
                return _t('当前用的是第三方验证码，建议把“备用验证方式”设为工作量证明：'
                    . '第三方组件加载失败时可以自动顶上，否则那段时间访客无法提交评论。');
            }
        }
        if ($cfg['provider'] === 'math' && !CommentGuard_Provider_Math::available()) {
            return _t('当前 PHP 环境没有 GD 扩展，算术图片验证码用不了，请换一种验证方式。');
        }
        return '';
    }

    /**
     * 设置表单。已保存的值会作为表单的当前值显示出来。
     */
    public static function config(Typecho_Widget_Helper_Form $form)
    {
        $saved = CommentGuard_Config::sanitize(CommentGuard_Config::saved());
        $onOff = ['1' => '开启', '0' => '关闭'];

        $form->addItem((new Typecho_Widget_Helper_Layout('h3'))->html('基本'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('mode', [
            'enforce' => '拦截（验证不通过的评论不会入库）',
            'monitor' => '只记录不拦截（观察期用：照常验证但不拦评论，只记下会不会被拦）'
        ], $saved['mode'], '运行模式', '刚装上时建议先用“只记录不拦截”看几天记录，确认没有误拦再切换成拦截。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('provider', [
            'pow' => '自建 · 工作量证明（无感，访客不用做任何操作）',
            'math' => '自建 · 算术图片验证码（图片里是一道加减算式）',
            'aliyun' => '阿里云验证码 2.0',
            'tencent' => '腾讯云验证码',
            'turnstile' => 'Cloudflare Turnstile'
        ], $saved['provider'], '验证方式', '自建的两种不需要任何密钥。第三方验证码需要在下面填好密钥，'
            . '并到“管理 → 评论防护”里点自检确认能调通。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('fallback', [
            '' => '不用备用方式',
            'pow' => '工作量证明（无感）',
            'math' => '算术图片'
        ], $saved['fallback'], '备用验证方式', '主验证方式的组件加载失败时自动改用它；算术图片面板里也会给访客一个“改用自动验证”的入口。'
            . '<br>注意：开了备用方式，自动化程序也可以直接走备用方式，第三方的防护会被绕开。只用自建方式时可以不填。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('missingPolicy', [
            'reject' => '直接拒绝（推荐）',
            'pending' => '放行，但转为待审核'
        ], $saved['missingPolicy'], '没带验证凭证的评论', '不开 JavaScript 的程序提交的评论没有凭证。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('errorPolicy', [
            'pending' => '放行，并转为待审核（推荐）',
            'reject' => '拒绝'
        ], $saved['errorPolicy'], '第三方验证接口出错时', '接口连不上或密钥不对时怎么处理。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('scope', null, $saved['scope'], '仅对以下内容生效',
            '留空表示全部文章和页面。只想先在一部分内容上试用时，在这里填文章的 cid 或路径，用逗号分隔，例如：<code>12, 34, /about.html</code>'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('minDwell', null, $saved['minDwell'], '最短停留时间（秒）',
            '页面打开后不到这个时间就提交的，视为机器人。填 0 表示不检查。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('honeypot', $onOff, $saved['honeypot'], '蜜罐',
            '评论表单里放一个对人隐藏的输入框，被填了就是机器人。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('skipLoggedIn', $onOff, $saved['skipLoggedIn'], '已登录用户免验证',
            '登录后的用户（比如站长本人回复评论）不用验证。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('blockTrackback', [
            '0' => '不拦截（保持现状）',
            '1' => '全部拦截'
        ], $saved['blockTrackback'], '引用通知（trackback / pingback）', '引用通知是另一个不需要验证的写入入口，'
            . '打开后 trackback / pingback 会被全部拒绝。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('logMax', null, $saved['logMax'], '保留记录条数',
            '防护记录最多保留的条数（100 到 50000），超过后自动删掉最早的。'));

        $form->addItem((new Typecho_Widget_Helper_Layout('h3'))->html('自建验证的细节'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('powBits', [
            '12' => '低（3 个十六进制 0）：很快，防护较弱',
            '16' => '标准（4 个 0，推荐）：桌面浏览器一般 0.05 到 0.4 秒，手机会慢几倍',
            '20' => '高（5 个 0）：桌面约 1 到 4 秒，慢手机可能要十几秒'
        ], $saved['powBits'], '工作量证明的难度', '难度越高，机器人每发一条评论要花的计算越多，但访客等待也越久。数字是在一台台式机上实测的，仅供参照。'));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('mathLevel', [
            'easy' => '简单：10 以内加法',
            'normal' => '标准：两位数加减',
            'hard' => '较难：三位数连加减'
        ], $saved['mathLevel'], '算术图片的难度', '需要 PHP 的 GD 扩展。每道题 5 分钟内有效，最多答 3 次。'));

        $form->addItem((new Typecho_Widget_Helper_Layout('h3'))->html('阿里云验证码 2.0'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('aliSceneId', null, $saved['aliSceneId'], 'Scene ID',
            '验证码控制台里这个场景的 SceneId。'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('aliPrefix', null, $saved['aliPrefix'], 'prefix',
            '接入时脚本地址里的那串 prefix（o.alicdn.com/captcha-frontend/aliyunCaptcha/ 之后、/AliyunCaptcha.js 之前）。'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Password('aliAkId', null, $saved['aliAkId'], 'AccessKeyId',
            '建议用只有验证码权限的 RAM 子账号。'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Password('aliAkSecret', null, $saved['aliAkSecret'], 'AccessKey Secret', ''));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio('aliMode', [
            'popup' => '弹窗（滑块、拼图等）',
            'invisible' => '无痕'
        ], $saved['aliMode'], '场景类型', '和阿里云控制台里这个场景配置的一致。'));

        $form->addItem((new Typecho_Widget_Helper_Layout('h3'))->html('腾讯云验证码'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('tcAppId', null, $saved['tcAppId'], 'CaptchaAppId', '验证码控制台里的“验证码应用ID”，纯数字。'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Password('tcAppKey', null, $saved['tcAppKey'], 'AppSecretKey', '同一个应用里的“验证码应用密钥”。'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('tcSecretId', null, $saved['tcSecretId'], 'SecretId', '调用云 API 用的密钥，建议用子账号。'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Password('tcSecretKey', null, $saved['tcSecretKey'], 'SecretKey', ''));

        $form->addItem((new Typecho_Widget_Helper_Layout('h3'))->html('Cloudflare Turnstile'));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('cfSiteKey', null, $saved['cfSiteKey'], 'Site Key', ''));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Password('cfSecretKey', null, $saved['cfSecretKey'], 'Secret Key',
            '官方说明免费版不包含中国大陆境内的使用，国内访客可能加载不出来。'));
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    // ---------- 评论提交 ----------

    /**
     * 评论入库前（排在所有其他插件之前）。
     * 参数顺序由 Typecho 决定：($comment, $content, $comment)，返回处理后的 $comment。
     */
    public static function onComment(...$args)
    {
        $comment = $args[0] ?? null;
        if (!is_array($comment)) {
            return $comment;
        }
        try {
            $cfg = CommentGuard_Config::load();
            $path = self::requestPath();
            $ip = CommentGuard_Util::clientIp();
            $decision = CommentGuard_Guard::evaluate($comment, (array)$_POST, $path, $ip);
        } catch (Throwable $e) {
            // 判定过程自己出错时不拦评论，只记一笔
            CommentGuard_Log::add(CommentGuard_Util::clientIp(), '', CommentGuard_Log::RESULT_PASS, 'unsupported', [
                'cid' => (int)($comment['cid'] ?? 0),
                'detail' => CommentGuard_Util::clip($e->getMessage(), 200)
            ]);
            return $comment;
        }

        if ($decision['log']) {
            $result = $decision['action'] === 'reject' ? CommentGuard_Log::RESULT_REJECT
                : ($decision['action'] === 'pending' ? CommentGuard_Log::RESULT_PENDING : CommentGuard_Log::RESULT_PASS);
            CommentGuard_Log::add($ip, $decision['provider'], $result, $decision['reason'], [
                'cid' => (int)($comment['cid'] ?? 0),
                'author' => (string)($comment['author'] ?? ''),
                'detail' => $cfg['mode'] === 'monitor' ? '[只记录] ' . $decision['detail'] : $decision['detail']
            ]);
        }
        if ($cfg['mode'] !== 'enforce') {
            return $comment;
        }
        if ($decision['action'] === 'reject') {
            CommentGuard_Util::reject($decision['message']);
        }
        if ($decision['action'] === 'pending') {
            $comment['status'] = 'waiting';
        }
        return $comment;
    }

    /** 引用通知（trackback / pingback） */
    public static function onTrackback(...$args)
    {
        $data = $args[0] ?? null;
        try {
            $cfg = CommentGuard_Config::load();
            if ($cfg['blockTrackback'] !== '1' || $cfg['mode'] !== 'enforce' || !is_array($data)) {
                return $data;
            }
            $ip = CommentGuard_Util::clientIp();
            CommentGuard_Log::add($ip, '', CommentGuard_Log::RESULT_REJECT, 'trackback', [
                'cid' => (int)($data['cid'] ?? 0),
                'detail' => CommentGuard_Util::clip((string)($data['url'] ?? $data['title'] ?? ''), 200)
            ]);
        } catch (Throwable $e) {
            return $data;
        }
        CommentGuard_Util::reject('引用通知已被关闭');
    }

    private static function requestPath(): string
    {
        try {
            $pathInfo = (string)Typecho_Request::getInstance()->getPathInfo();
        } catch (Throwable $e) {
            $pathInfo = '';
        }
        if ($pathInfo === '') {
            $pathInfo = (string)($_SERVER['REQUEST_URI'] ?? '');
        }
        return CommentGuard_Guard::normalizePath($pathInfo);
    }

    // ---------- 前台 ----------

    /** 页面底部：输出前端需要的公开配置，并加载脚本和样式 */
    public static function footer($archive)
    {
        try {
            $cfg = CommentGuard_Config::load();
            if (is_object($archive) && method_exists($archive, 'is') && $archive->is('feed')) {
                return;
            }
            if ($cfg['skipLoggedIn'] === '1' && CommentGuard_Guard::isLoggedIn()) {
                return;
            }
            // 只按 cid 限定了范围时，不在范围内的文章/页面不必加载脚本
            if (CommentGuard_Guard::scopeIsCidOnly($cfg)) {
                $cid = 0;
                if (is_object($archive) && method_exists($archive, 'is') && $archive->is('single')) {
                    $cid = (int)($archive->cid ?? 0);
                }
                if (!CommentGuard_Guard::inScope($cfg, $cid, '')) {
                    return;
                }
            }
            $base = rtrim((string)Helper::options()->pluginUrl, '/') . '/' . self::NAME . '/assets';
            $conf = self::publicConfig($cfg);
            $json = json_encode($conf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                return;
            }
            echo '<script type="application/json" id="cg-config">' . $json . '</script>' . "\n";
            echo '<link rel="stylesheet" href="' . htmlspecialchars($base . '/guard.css?v=' . self::VERSION, ENT_QUOTES, 'UTF-8') . '">' . "\n";
            echo '<script src="' . htmlspecialchars($base . '/guard.js?v=' . self::VERSION, ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
        } catch (Throwable $e) {
            // 前台输出失败不影响页面
        }
    }

    /**
     * 接口地址：站点地址 + （没开固定链接时加 index.php）+ /action/comment-guard。
     * 用站点地址自己拼，不依赖 $options->index 在不同入口下的取值。
     */
    public static function actionUrl(): string
    {
        $options = Helper::options();
        $site = rtrim((string)$options->siteUrl, '/');
        $index = empty($options->rewrite) ? '/index.php' : '';
        return $site . $index . '/action/' . self::ACTION;
    }

    /** 给前端脚本用的配置。只包含公开信息，不含任何密钥。 */
    public static function publicConfig(array $cfg): array
    {
        $url = self::actionUrl();
        $delimiter = strpos($url, '?') === false ? '?' : '&';
        return [
            'v' => self::VERSION,
            'on' => 1,
            'provider' => $cfg['provider'],
            'fallback' => $cfg['fallback'],
            'minDwell' => (int)$cfg['minDwell'],
            'honeypot' => $cfg['honeypot'] === '1',
            'honeypotClass' => self::HONEYPOT_CLASS,
            'ali' => [
                'scene' => (string)$cfg['aliSceneId'],
                'prefix' => (string)$cfg['aliPrefix'],
                'mode' => $cfg['aliMode']
            ],
            'tc' => ['appId' => (string)$cfg['tcAppId']],
            'cf' => ['siteKey' => (string)$cfg['cfSiteKey']],
            'url' => [
                'prepare' => $url . $delimiter . 'do=prepare'
            ],
            'text' => [
                'title' => '安全验证',
                'powRunning' => '正在验证，请稍候…',
                'powSlow' => '这台设备的验证比较慢，再等几秒…',
                'mathTip' => '算一算图中的结果，填到下面',
                'mathWrong' => '算错了，请看新的图片重新填写（还可以试 %d 次）',
                'mathRefresh' => '换一张',
                'mathSubmit' => '确定',
                'mathSwitch' => '看不清？改用自动验证',
                'mathExpired' => '这道题已经失效，已换了一道，请重新填写',
                'loading' => '正在加载验证组件…',
                'thirdParty' => '请完成人机验证',
                'cancel' => '取消',
                'retry' => '重试',
                'useFallback' => '改用备用验证',
                'fallbackNotice' => '验证组件暂时不可用，已改用备用验证。',
                'sdkFail' => '验证组件加载失败。请刷新页面重试，或检查网络（有些验证服务在中国大陆可能打不开）。',
                'netFail' => '网络出了点问题，请重试。',
                'serverFail' => '验证服务出了点问题，请稍后重试。',
                'configFail' => '这个站点的验证码还没有配置好，请联系站长。',
                'submitAnyway' => '仍然提交（不验证）',
                'powTimeout' => '验证超时了：这台设备计算得比较慢。请重试；如果一直超时，请联系站长把工作量证明的难度调低。',
                'ratelimit' => '获取验证的次数太多，请 10 分钟后再试。',
                'locked' => '验证答错的次数太多，请 30 分钟后再试。'
            ]
        ];
    }
}

Typecho_Plugin::factory('Widget_Feedback')->comment_1 = array('CommentGuard_Plugin', 'onComment');
Typecho_Plugin::factory('Widget_Feedback')->trackback_1 = array('CommentGuard_Plugin', 'onTrackback');
Typecho_Plugin::factory('Widget_XmlRpc')->pingback_1 = array('CommentGuard_Plugin', 'onTrackback');
Typecho_Plugin::factory('Widget_Archive')->footer = array('CommentGuard_Plugin', 'footer');
