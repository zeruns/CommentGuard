<?php
/**
 * 后台“评论防护”页面：运行状态、环境检查、第三方密钥自检、防护记录。
 *
 * @package CommentGuard
 */

if (!defined('__TYPECHO_ROOT_DIR__')) exit;
if (!defined('__TYPECHO_ADMIN__')) {
    define('__TYPECHO_ADMIN__', true);
}

require_once dirname(__DIR__) . '/../../admin/common.php';

$user->pass('administrator');

$cfg = CommentGuard_Config::load();
$stats = CommentGuard_Log::stats();
$checks = CommentGuard_Health::checks($cfg);
$actionUrl = CommentGuard_Plugin::actionUrl();
$token = $security->getToken($request->getRequestUrl());
$settingsUrl = \Typecho\Common::url('options-plugin.php?config=CommentGuard', $options->adminUrl);

$pageNo = max(1, (int)($request->get('page') ?? 1));
$filter = [
    'result' => (string)($request->get('result') ?? ''),
    'provider' => (string)($request->get('provider') ?? ''),
    'ip' => (string)($request->get('ip') ?? ''),
    'q' => (string)($request->get('q') ?? '')
];
if (!in_array($filter['result'], ['pass', 'reject', 'pending'], true)) {
    $filter['result'] = '';
}
if (!in_array($filter['provider'], CommentGuard_Config::PROVIDERS, true)) {
    $filter['provider'] = '';
}
$records = CommentGuard_Log::page($pageNo, 20, $filter);

$e = static function ($text) {
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
};
$selfUrl = $options->adminUrl . 'extending.php?panel=' . urlencode('CommentGuard/records.php');
$pageUrl = static function (int $n) use ($selfUrl, $filter, $e) {
    $query = array_filter(array_merge($filter, ['page' => $n]), static function ($v) {
        return $v !== '' && $v !== null;
    });
    return $e($selfUrl . ($query ? '?' . http_build_query($query) : ''));
};
$thirdParty = [
    'aliyun' => '阿里云验证码',
    'tencent' => '腾讯云验证码',
    'turnstile' => 'Cloudflare Turnstile'
];

$modeText = $cfg['mode'] === 'enforce' ? '拦截中' : '只记录';
$providerText = CommentGuard_Config::$providerNames[$cfg['provider']] ?? (string)$cfg['provider'];
$providerLabel = '验证方式' . ($cfg['fallback'] !== ''
    ? '（备用：' . (CommentGuard_Config::$providerNames[$cfg['fallback']] ?? $cfg['fallback']) . '）'
    : '');

require_once dirname(__DIR__) . '/../../admin/header.php';
require_once dirname(__DIR__) . '/../../admin/menu.php';
?>
<style>
/* CommentGuard 评论防护后台页。使用核心后台的 main > .container 布局（与插件管理、控制台等页面同宽），这里只补充本页自己的卡片、面板和表格细节。 */
.cg-admin { padding-bottom: 24px; color: #333; }
.cg-body { width: 100%; min-width: 0; }
.cg-admin .typecho-page-title { margin: 18px 0 12px; }
.cg-admin .typecho-page-title h2 { font-weight: 600; }
.cg-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin: 0 0 16px; }
.cg-card { min-width: 0; padding: 14px 16px; border: 1px solid #E4E4E0; border-radius: 8px; background: #FFF; }
.cg-card-value { display: block; margin: 0 0 2px; font-size: 22px; font-weight: 600; line-height: 1.3; color: #222; overflow-wrap: anywhere; }
.cg-card-value.cg-card-num { font-size: 26px; line-height: 1.2; font-variant-numeric: tabular-nums; }
.cg-card-value.cg-card-text { font-size: 18px; }
.cg-card-label { display: block; color: #666; font-size: 12px; line-height: 1.5; }
.cg-panel { margin: 0 0 16px; padding: 16px 18px; border: 1px solid #E4E4E0; border-radius: 8px; background: #FFF; }
.cg-panel-title { margin: 0 0 10px; font-size: 15px; font-weight: 600; line-height: 1.4; color: #222; }
.cg-panel-note { margin: -2px 0 10px; color: #666; font-size: 12px; line-height: 1.7; }
.cg-checks, .cg-tests { margin: 0; padding: 0; }
.cg-checks { list-style: none; }
.cg-checks li { display: grid; grid-template-columns: 200px minmax(0, 1fr); gap: 12px; align-items: baseline; padding: 8px 0; border-top: 1px solid #F0F0EC; font-size: 13px; line-height: 1.6; }
.cg-checks li:first-child { border-top: 0; padding-top: 2px; }
.cg-check-label { color: #555; font-weight: 500; }
.cg-check-note { min-width: 0; overflow-wrap: anywhere; }
.cg-ok { color: #0B6E32; }
.cg-bad { color: #A32822; }
.cg-warn { color: #7A4E00; }
.cg-ok::before { content: "✓"; margin-right: 6px; font-weight: 700; }
.cg-warn::before { content: "!"; margin-right: 6px; font-weight: 700; }
.cg-bad::before { content: "×"; margin-right: 6px; font-weight: 700; }
.cg-test { display: grid; grid-template-columns: 200px auto minmax(0, 1fr); gap: 12px; align-items: center; padding: 8px 0; border-top: 1px solid #F0F0EC; font-size: 13px; line-height: 1.6; }
.cg-test:first-child { border-top: 0; padding-top: 2px; }
.cg-test-label { color: #555; font-weight: 500; }
.cg-result { min-width: 0; color: #555; font-size: 13px; line-height: 1.6; overflow-wrap: anywhere; }
.cg-meta { margin: 8px 0 0; color: #555; font-size: 13px; line-height: 1.6; overflow-wrap: anywhere; }
.cg-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0 0 12px; }
.cg-filters select, .cg-filters input[type="text"] { height: 30px; padding: 0 8px; border: 1px solid #CCC; border-radius: 2px; background: #FFF; color: #333; box-sizing: border-box; font-size: 13px; }
.cg-filters select:focus, .cg-filters input[type="text"]:focus, .cg-admin .btn:focus-visible { outline: 2px solid #467B96; outline-offset: 1px; }
.cg-table-scroll { overflow-x: auto; }
.cg-records-table.typecho-list-table { border: 0; min-width: 820px; margin: 0; }
.cg-records-table.typecho-list-table th, .cg-records-table.typecho-list-table td { padding-left: 8px; padding-right: 8px; }
.cg-records-table.typecho-list-table th:first-child, .cg-records-table.typecho-list-table td:first-child { padding-left: 0; }
.cg-records-table.typecho-list-table th:last-child, .cg-records-table.typecho-list-table td:last-child { padding-right: 0; }
.cg-records-table.typecho-list-table td { word-break: break-word; overflow-wrap: anywhere; }
.cg-records-table.typecho-list-table td:first-child { white-space: nowrap; }
.cg-ip { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; overflow-wrap: anywhere; }
.cg-detail { color: #666; font-size: 12px; line-height: 1.5; }
.cg-badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; line-height: 1.6; background: #EEF1F5; color: #444; white-space: nowrap; }
.cg-badge-pass { background: #E3F5E9; color: #0B6E32; }
.cg-badge-reject { background: #FDE8E6; color: #A32822; }
.cg-badge-pending { background: #FEF3D6; color: #7A4E00; }
.cg-pager { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: flex-end; margin: 12px 0 0; color: #555; font-size: 13px; }
.cg-pager a { color: #467B96; }
.cg-pager a:hover { text-decoration: underline; }
.cg-admin .btn-warn { color: #FFF; }
.cg-admin .btn-warn:hover { background-color: #A4403F; }
@media (max-width: 767px) {
    .cg-cards { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
    .cg-checks li, .cg-test { grid-template-columns: 1fr; gap: 2px; }
    .cg-test .btn { justify-self: start; margin: 4px 0; }
}
</style>

<main class="main">
    <div class="body container cg-admin">
        <div class="typecho-page-title">
            <h2>评论防护</h2>
            <span><a href="<?php echo $e($settingsUrl); ?>">插件设置</a></span>
        </div>

        <div class="cg-body">

                <div class="cg-cards" role="list" aria-label="当前运行状态">
                    <div class="cg-card" role="listitem">
                        <b class="cg-card-value"><?php echo $e($modeText); ?></b>
                        <span class="cg-card-label">运行模式</span>
                    </div>
                    <div class="cg-card" role="listitem">
                        <b class="cg-card-value cg-card-text"><?php echo $e($providerText); ?></b>
                        <span class="cg-card-label"><?php echo $e($providerLabel); ?></span>
                    </div>
                    <div class="cg-card" role="listitem">
                        <b class="cg-card-value cg-card-num"><?php echo (int)$stats['today']['pass']; ?></b>
                        <span class="cg-card-label">今天验证通过</span>
                    </div>
                    <div class="cg-card" role="listitem">
                        <b class="cg-card-value cg-card-num"><?php echo (int)$stats['today']['reject']; ?></b>
                        <span class="cg-card-label">今天拦截</span>
                    </div>
                    <div class="cg-card" role="listitem">
                        <b class="cg-card-value cg-card-num"><?php echo (int)$stats['today']['pending']; ?></b>
                        <span class="cg-card-label">今天转待审核</span>
                    </div>
                </div>

                <section class="cg-panel">
                    <h3 class="cg-panel-title">环境检查</h3>
                    <ul class="cg-checks">
                        <?php foreach ($checks as $item): ?>
                        <li>
                            <span class="cg-check-label"><?php echo $e($item['label']); ?></span>
                            <span class="cg-check-note <?php echo $item['ok'] ? ($item['warn'] ? 'cg-warn' : 'cg-ok') : 'cg-bad'; ?>"><?php echo $e($item['note']); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </section>

                <section class="cg-panel">
                    <h3 class="cg-panel-title">第三方密钥自检</h3>
                    <p class="cg-panel-note">每个测试都会用<b>无效的凭证</b>真的调一次接口：接口把它判为不通过，就说明密钥和签名是对的。</p>
                    <div class="cg-tests">
                        <?php foreach ($thirdParty as $name => $title): ?>
                        <div class="cg-test">
                            <span class="cg-test-label"><?php echo $e($title); ?></span>
                            <button type="button" class="btn btn-s" data-cg-test="<?php echo $e($name); ?>">测试</button>
                            <span class="cg-result" role="status" aria-live="polite" data-cg-result="<?php echo $e($name); ?>"></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="cg-panel">
                    <h3 class="cg-panel-title">近 7 天</h3>
                    <div class="cg-cards">
                        <div class="cg-card">
                            <b class="cg-card-value cg-card-num"><?php echo (int)$stats['week']['pass']; ?></b>
                            <span class="cg-card-label">验证通过</span>
                        </div>
                        <div class="cg-card">
                            <b class="cg-card-value cg-card-num"><?php echo (int)$stats['week']['reject']; ?></b>
                            <span class="cg-card-label">拦截</span>
                        </div>
                        <div class="cg-card">
                            <b class="cg-card-value cg-card-num"><?php echo (int)$stats['week']['pending']; ?></b>
                            <span class="cg-card-label">转待审核</span>
                        </div>
                    </div>
                    <?php $parts = []; ?>
                    <?php foreach ($stats['reasons'] as $reason => $n): ?>
                        <?php $parts[] = $e(CommentGuard_Log::$reasonNames[$reason] ?? $reason) . ' ' . (int)$n; ?>
                    <?php endforeach; ?>
                    <p class="cg-meta">拦截原因：<?php echo $parts ? implode(' · ', $parts) : '近 7 天没有拦截'; ?></p>
                    <?php $parts = []; ?>
                    <?php foreach ($stats['providers'] as $name => $n): ?>
                        <?php $parts[] = $e(CommentGuard_Config::$providerNames[$name] ?? ($name === '' ? '未验证' : $name)) . ' ' . (int)$n; ?>
                    <?php endforeach; ?>
                    <p class="cg-meta">通过的验证方式：<?php echo $parts ? implode(' · ', $parts) : '近 7 天没有通过记录'; ?></p>
                </section>

                <section class="cg-panel">
                    <h3 class="cg-panel-title">防护记录</h3>
                    <form class="cg-filters" method="get" action="<?php echo $e($selfUrl); ?>">
                        <input type="hidden" name="panel" value="CommentGuard/records.php">
                        <select name="result" aria-label="按结果筛选">
                            <option value="">全部结果</option>
                            <?php foreach (['pass' => '验证通过', 'reject' => '拦截', 'pending' => '转待审核'] as $v => $t): ?>
                            <option value="<?php echo $e($v); ?>"<?php echo $filter['result'] === $v ? ' selected' : ''; ?>><?php echo $e($t); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="provider" aria-label="按验证方式筛选">
                            <option value="">全部方式</option>
                            <?php foreach (CommentGuard_Config::$providerNames as $v => $t): ?>
                            <option value="<?php echo $e($v); ?>"<?php echo $filter['provider'] === $v ? ' selected' : ''; ?>><?php echo $e($t); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="ip" aria-label="按 IP 筛选" placeholder="按 IP 筛选" value="<?php echo $e($filter['ip']); ?>" size="14">
                        <input type="text" name="q" aria-label="按昵称或说明筛选" placeholder="昵称或说明" value="<?php echo $e($filter['q']); ?>" size="14">
                        <button type="submit" class="btn btn-s">筛选</button>
                        <button type="button" class="btn btn-s btn-warn" id="cg-clear">清空记录</button>
                        <span id="cg-clear-result" class="cg-result" role="status" aria-live="polite"></span>
                    </form>

                    <div class="cg-table-scroll">
                        <table class="typecho-list-table cg-records-table">
                            <colgroup>
                                <col style="width:100px">
                                <col style="width:130px">
                                <col style="width:136px">
                                <col style="width:72px">
                                <col style="width:120px">
                                <col style="width:88px">
                                <col>
                            </colgroup>
                            <thead><tr>
                                <th>时间</th><th>IP</th><th>验证方式</th><th>结果</th><th>原因</th><th>评论者</th><th>说明</th>
                            </tr></thead>
                            <tbody>
                            <?php if (!$records['rows']): ?>
                                <tr><td colspan="7" class="none">没有记录。</td></tr>
                            <?php else: ?>
                                <?php foreach ($records['rows'] as $r): ?>
                                <tr>
                                    <td><?php echo $e(date('m-d H:i:s', (int)$r['created'])); ?></td>
                                    <td class="cg-ip"><?php echo $e($r['ip']); ?></td>
                                    <td><?php echo $e($r['provider'] === '' ? '-' : (CommentGuard_Config::$providerNames[$r['provider']] ?? $r['provider'])); ?></td>
                                    <td><span class="cg-badge cg-badge-<?php echo $e($r['result']); ?>"><?php
                                        echo $e($r['result'] === 'pass' ? '通过' : ($r['result'] === 'reject' ? '拦截' : '转待审核'));
                                    ?></span></td>
                                    <td><?php echo $e(CommentGuard_Log::$reasonNames[$r['reason']] ?? $r['reason']); ?></td>
                                    <td><?php echo $e($r['author']); ?><?php echo $r['cid'] ? ' <span class="cg-detail">#' . (int)$r['cid'] . '</span>' : ''; ?></td>
                                    <td class="cg-detail"><?php echo $e($r['detail']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($records['pages'] > 1): ?>
                    <p class="cg-pager">
                        <?php if ($pageNo > 1): ?><a href="<?php echo $pageUrl($pageNo - 1); ?>">« 上一页</a><?php endif; ?>
                        <span>第 <?php echo $pageNo; ?> / <?php echo (int)$records['pages']; ?> 页，共 <?php echo (int)$records['total']; ?> 条</span>
                        <?php if ($pageNo < $records['pages']): ?><a href="<?php echo $pageUrl($pageNo + 1); ?>">下一页 »</a><?php endif; ?>
                    </p>
                    <?php endif; ?>
                </section>

        </div>
    </div>
</main>

<script>
(function () {
    var actionUrl = <?php echo json_encode($actionUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?>;
    var token = <?php echo json_encode($token, JSON_HEX_TAG); ?>;
    function call(query, done) {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', actionUrl + (actionUrl.indexOf('?') < 0 ? '?' : '&') + query, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
        xhr.timeout = 20000;
        xhr.onload = function () {
            var data = null;
            try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
            done(data || {ok: false, message: '返回内容不是预期的格式（可能登录已过期，请刷新页面）'});
        };
        xhr.onerror = function () { done({ok: false, message: '请求失败，请刷新页面重试'}); };
        xhr.ontimeout = function () { done({ok: false, message: '请求超时'}); };
        xhr.send('_=' + encodeURIComponent(token));
    }
    function paint(node, data) {
        node.textContent = (data.ok ? '✓ ' : '✕ ') + (data.message || '') + (data.detail ? '（' + data.detail + '）' : '');
        node.style.color = data.ok ? '#0B6E32' : '#A32822';
    }
    var buttons = document.querySelectorAll('[data-cg-test]');
    for (var i = 0; i < buttons.length; i++) {
        buttons[i].onclick = function () {
            var name = this.getAttribute('data-cg-test');
            var node = document.querySelector('[data-cg-result="' + name + '"]');
            this.disabled = true;
            node.style.color = '';
            node.textContent = '测试中…';
            call('do=selftest&provider=' + encodeURIComponent(name), function (data) {
                this.disabled = false;
                paint(node, data);
            }.bind(this));
        };
    }
    var clear = document.getElementById('cg-clear');
    if (clear) {
        clear.onclick = function () {
            if (!window.confirm('确定清空全部防护记录吗？此操作不可恢复。')) { return; }
            call('do=clearlog', function (data) {
                paint(document.getElementById('cg-clear-result'), data);
            });
        };
    }
})();
</script>

<?php
require_once dirname(__DIR__) . '/../../admin/copyright.php';
require_once dirname(__DIR__) . '/../../admin/footer.php';
