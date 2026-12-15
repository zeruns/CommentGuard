<?php
/**
 * /action/comment-guard 的接口：
 *   do=prepare  发题（或告知该用哪种验证）
 *   do=image    算术题图片
 *   do=answer   核对用户在算术面板里填的答案
 *   do=selftest 后台自检（仅管理员）
 *   do=clearlog 清空防护记录（仅管理员）
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class CommentGuard_Action extends Typecho_Widget implements Widget_Interface_Do
{
    private $cfg;

    public function __construct($request, $response, $params = NULL)
    {
        parent::__construct($request, $response, $params);
        $this->cfg = CommentGuard_Config::load();
    }

    public function action()
    {
        $do = (string)$this->request->get('do');
        switch ($do) {
            case 'prepare':
                $this->prepare();
                break;
            case 'image':
                $this->image();
                break;
            case 'answer':
                $this->answer();
                break;
            case 'selftest':
                $this->requireAdmin();
                $this->selftest();
                break;
            case 'clearlog':
                $this->requireAdmin();
                CommentGuard_Log::clear();
                $this->json(['ok' => true, 'message' => '防护记录已清空']);
                break;
            default:
                $this->json(['ok' => false, 'code' => 'unknown', 'message' => '未知操作'], 404);
        }
    }

    private function json(array $data, int $status = 200)
    {
        if ($status !== 200) {
            $this->response->setStatus($status);
        }
        $this->response->throwJson($data);
    }

    /** 发题：告诉前端这次该怎么做 */
    private function prepare()
    {
        $ip = CommentGuard_Util::clientIp();
        if ($this->cfg['mode'] !== 'enforce') {
            $this->json(['ok' => true, 'skip' => true]);
        }
        $url = (string)$this->request->get('action', '');
        $host = (string)parse_url($url, PHP_URL_HOST);
        if ($host !== '' && !CommentGuard_Util::isOwnHost($host)) {
            $this->json(['ok' => false, 'code' => 'badrequest', 'message' => '请求的地址不属于本站'], 400);
        }
        if (!CommentGuard_Guard::pathInScope($this->cfg, CommentGuard_Util::pathFromUrl($url))) {
            $this->json(['ok' => true, 'skip' => true]);
        }

        $prefer = (string)$this->request->get('prefer', '');
        $name = ($prefer === 'fallback' && $this->cfg['fallback'] !== '')
            ? $this->cfg['fallback'] : $this->cfg['provider'];
        // 把“当前有没有备用方式”告诉前端：访客手里的页面可能是改设置之前缓存的
        $extra = ['fallback' => (string)$this->cfg['fallback']];

        try {
            switch ($name) {
                case 'pow':
                    $this->json([
                        'ok' => true, 'provider' => 'pow',
                        'challenge' => CommentGuard_Provider_Pow::issue($this->cfg, CommentGuard_Config::key('pow'))
                    ] + $extra);
                    break;

                case 'math':
                    $issued = CommentGuard_Provider_Math::issue($this->cfg, CommentGuard_Config::key('math'), $ip);
                    if (!$issued['ok']) {
                        $this->issueFailed($issued['reason']);
                    }
                    $base = CommentGuard_Plugin::actionUrl();
                    $this->json([
                        'ok' => true, 'provider' => 'math',
                        'challenge' => [
                            'id' => $issued['id'],
                            'image' => $base . (strpos($base, '?') === false ? '?' : '&') . 'do=image&id=' . $issued['id'],
                            'expires' => time() + CommentGuard_Provider_Math::TTL
                        ]
                    ] + $extra);
                    break;

                case 'aliyun':
                    if (!CommentGuard_Config::hasKeys($this->cfg, 'aliyun')) {
                        $this->issueFailed('config_error', 'aliyun');
                    }
                    $this->json(['ok' => true, 'provider' => 'aliyun'] + $extra);
                    break;

                case 'tencent':
                    if (!CommentGuard_Config::hasKeys($this->cfg, 'tencent')) {
                        $this->issueFailed('config_error', 'tencent');
                    }
                    $this->json(['ok' => true, 'provider' => 'tencent'] + $extra);
                    break;

                case 'turnstile':
                    if (!CommentGuard_Config::hasKeys($this->cfg, 'turnstile')) {
                        $this->issueFailed('config_error', 'turnstile');
                    }
                    $this->json(['ok' => true, 'provider' => 'turnstile'] + $extra);
                    break;
            }
        } catch (Throwable $e) {
            $this->json(['ok' => false, 'code' => 'server_error', 'message' => '发题失败'], 500);
        }
        $this->json(['ok' => false, 'code' => 'server_error', 'message' => '未知的验证方式'], 500);
    }

    private function issueFailed(string $reason, string $provider = '')
    {
        $this->json([
            'ok' => false,
            'code' => $reason,
            'provider' => $provider,
            'message' => (string)(CommentGuard_Guard::$messages[$reason] ?? CommentGuard_Guard::$messages['failed'])
        ], $reason === 'config_error' || $reason === 'unsupported' ? 503 : 429);
    }

    /** 算术题图片 */
    private function image()
    {
        $id = strtolower(trim((string)$this->request->get('id', '')));
        if (!CommentGuard_Provider_Math::isLive($id)) {
            // 题目不存在或已过期：直接 404，不输出任何内容
            $this->response->setStatus(404);
            $this->response->throwJson(['ok' => false, 'code' => 'expired']);
        }
        $this->response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $this->response->setHeader('Pragma', 'no-cache');
        $this->response->setHeader('X-Robots-Tag', 'noindex, noimageindex');
        $this->response->setHeader('X-Content-Type-Options', 'nosniff');
        $this->response->setContentType('image/png');
        if (!CommentGuard_Provider_Math::render(CommentGuard_Config::key('math'), $id, (string)$this->cfg['mathLevel'])) {
            $this->response->setStatus(500);
        }
    }

    /** 核对用户在算术面板里填的答案 */
    private function answer()
    {
        $id = (string)$this->request->get('id', '');
        $value = (string)$this->request->get('answer', '');
        $result = CommentGuard_Provider_Math::check(
            $id, $value, CommentGuard_Config::key('math'), CommentGuard_Util::clientIp()
        );
        $this->json($result);
    }

    /** 后台自检：用一个无效凭证真的调一次接口 */
    private function selftest()
    {
        $provider = (string)$this->request->get('provider', '');
        $map = [
            'aliyun' => 'CommentGuard_Provider_Aliyun',
            'tencent' => 'CommentGuard_Provider_Tencent',
            'turnstile' => 'CommentGuard_Provider_Turnstile'
        ];
        if (!isset($map[$provider])) {
            $this->json(['ok' => false, 'message' => '未知的验证方式'], 400);
        }
        try {
            $result = call_user_func([$map[$provider], 'selftest'], $this->cfg);
        } catch (Throwable $e) {
            $result = ['ok' => false, 'message' => '自检过程出错：' . CommentGuard_Util::clip($e->getMessage(), 160), 'detail' => ''];
        }
        $this->json($result + ['detail' => '']);
    }

    /** 仅管理员可用，并核对后台的防跨站令牌 */
    private function requireAdmin()
    {
        try {
            $user = Typecho_Widget::widget('Widget_User');
            if (!$user->hasLogin() || !$user->pass('administrator', true)) {
                $this->json(['ok' => false, 'message' => '需要管理员权限'], 403);
            }
            $security = Typecho_Widget::widget('Widget_Security');
            $token = (string)$this->request->get('_');
            $expected = $security->getToken($this->request->getReferer());
            if ($token === '' || !hash_equals($expected, $token)) {
                $this->json(['ok' => false, 'message' => '页面已过期，请刷新后重试'], 403);
            }
        } catch (\Typecho\Widget\Exception $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->json(['ok' => false, 'message' => '需要管理员权限'], 403);
        }
    }
}
