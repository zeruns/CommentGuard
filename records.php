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

require_once dirname(__DIR__) . '/../../admin/header.php';
require_once dirname(__DIR__) . '/../../admin/menu.php';
?>
<div class="typecho-page-title">
    <h2>评论防护</h2>
    <span><a href="<?php echo $e($settingsUrl); ?>">插件设置</a></span>
</div>

<style>
.cg-admin { margin: 0 0 20px; }
.cg-admin-cards { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 20px; }
.cg-admin-card { flex: 1 1 180px; padding: 14px 16px; border: 1px solid #e5e7eb; border-radius: 8px; background: #fff; }
.cg-admin-card b { display: block; font-size: 24px; font-weight: 600; line-height: 1.2; }
.cg-admin-card span { color: #6b7280; font-size: 13px; }
.cg-admin-checks { list-style: none; margin: 0; padding: 0; }
.cg-admin-checks li { display: flex; gap: 12px; padding: 6px 0; border-top: 1px dashed #eceef1; }
.cg-admin-checks li:first-child { border-top: 0; }
.cg-admin-checks .cg-label { flex: 0 0 130px; font-weight: 600; }
.cg-admin-checks .cg-ok { color: #138a36; }
.cg-admin-checks .cg-bad { color: #b42318; }
.cg-admin-checks .cg-warn { color: #9a5b00; }
.cg-admin-test { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 8px 0; border-top: 1px dashed #eceef1; }
.cg-admin-test:first-child { border-top: 0; }
.cg-admin-test .cg-result { flex: 1 1 55%; min-width: 0; color: #4b5563; font-size: 13px; line-height: 1.7; }
.cg-admin-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0 0 12px; }
.cg-admin-filters select, .cg-admin-filters input { height: 30px; padding: 0 8px; border: 1px solid #d5d9e0; border-radius: 4px; background: #fff; }
.cg-ip { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; }
.cg-detail { color: #6b7280; font-size: 12px; }
.cg-badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; background: #eef1f5; }
.cg-badge-pass { background: #e3f5e9; color: #138a36; }
.cg-badge-reject { background: #fdecea; color: #b42318; }
.cg-badge-pending { background: #fff4d6; color: #8a5a00; }
.cg-actions { margin: 16px 0 0; }
.cg-admin button { height: 30px; padding: 0 12px; border: 1px solid #c9ced6; border-radius: 4px; background: #fff; cursor: pointer; }
.cg-admin button:hover { background: #f5f6f8; }
</style>

<div class="typecho-dashboard cg-admin">

    <div class="cg-admin-cards">
        <div class="cg-admin-card"><b><?php echo $e($cfg['mode'] === 'enforce' ? '拦截中' : '只记录'); ?></b><span>运行模式</span></div>
        <div class="cg-admin-card"><b><?php echo $e(CommentGuard_Config::$providerNames[$cfg['provider']]); ?></b><span>验证方式<?php echo $cfg['fallback'] !== '' ? '，备用：' . $e(CommentGuard_Config::$providerNames[$cfg['fallback']]) : ''; ?></span></div>
        <div class="cg-admin-card"><b><?php echo (int)$stats['today']['pass']; ?></b><span>今天验证通过</span></div>
        <div class="cg-admin-card"><b><?php echo (int)$stats['today']['reject']; ?></b><span>今天拦截</span></div>
        <div class="cg-admin-card"><b><?php echo (int)$stats['today']['pending']; ?></b><span>今天转待审核</span></div>
    </div>

    <div class="typecho-dashboard-panel">
        <div class="typecho-dashboard-panel-title">环境检查</div>
        <ul class="cg-admin-checks">
            <?php foreach ($checks as $item): ?>
            <li>
                <span class="cg-label"><?php echo $e($item['label']); ?></span>
                <span class="<?php echo $item['ok'] ? ($item['warn'] ? 'cg-warn' : 'cg-ok') : 'cg-bad'; ?>"><?php echo $e($item['note']); ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="typecho-dashboard-panel">
        <div class="typecho-dashboard-panel-title">第三方密钥自检</div>
        <p class="cg-detail">每个测试都会用<b>无效的凭证</b>真的调一次接口：接口把它判为不通过，就说明密钥和签名是对的。</p>
        <?php foreach ($thirdParty as $name => $title): ?>
        <div class="cg-admin-test">
            <span class="cg-label"><?php echo $e($title); ?></span>
            <button type="button" data-cg-test="<?php echo $e($name); ?>">测试</button>
            <span class="cg-result" data-cg-result="<?php echo $e($name); ?>"></span>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="typecho-dashboard-panel">
        <div class="typecho-dashboard-panel-title">近 7 天</div>
        <div class="cg-admin-cards">
            <div class="cg-admin-card"><b><?php echo (int)$stats['week']['pass']; ?></b><span>验证通过</span></div>
            <div class="cg-admin-card"><b><?php echo (int)$stats['week']['reject']; ?></b><span>拦截</span></div>
            <div class="cg-admin-card"><b><?php echo (int)$stats['week']['pending']; ?></b><span>转待审核</span></div>
        </div>
        <div>
            <?php $parts = []; ?>
            <?php foreach ($stats['reasons'] as $reason => $n): ?>
                <?php $parts[] = $e(CommentGuard_Log::$reasonNames[$reason] ?? $reason) . ' ' . (int)$n; ?>
            <?php endforeach; ?>
            <span class="cg-detail">拦截原因：<?php echo $parts ? implode(' · ', $parts) : '近 7 天没有拦截'; ?></span>
        </div>
        <div>
            <?php $parts = []; ?>
            <?php foreach ($stats['providers'] as $name => $n): ?>
                <?php $parts[] = $e(CommentGuard_Config::$providerNames[$name] ?? ($name === '' ? '未验证' : $name)) . ' ' . (int)$n; ?>
            <?php endforeach; ?>
            <span class="cg-detail">通过的验证方式：<?php echo $parts ? implode(' · ', $parts) : '近 7 天没有通过记录'; ?></span>
        </div>
    </div>

    <div class="typecho-dashboard-panel">
        <div class="typecho-dashboard-panel-title">防护记录</div>
        <form class="cg-admin-filters" method="get" action="<?php echo $e($selfUrl); ?>">
            <input type="hidden" name="panel" value="CommentGuard/records.php">
            <select name="result">
                <option value="">全部结果</option>
                <?php foreach (['pass' => '验证通过', 'reject' => '拦截', 'pending' => '转待审核'] as $v => $t): ?>
                <option value="<?php echo $e($v); ?>"<?php echo $filter['result'] === $v ? ' selected' : ''; ?>><?php echo $e($t); ?></option>
                <?php endforeach; ?>
            </select>
            <select name="provider">
                <option value="">全部方式</option>
                <?php foreach (CommentGuard_Config::$providerNames as $v => $t): ?>
                <option value="<?php echo $e($v); ?>"<?php echo $filter['provider'] === $v ? ' selected' : ''; ?>><?php echo $e($t); ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="ip" placeholder="按 IP 筛选" value="<?php echo $e($filter['ip']); ?>" size="14">
            <input type="text" name="q" placeholder="昵称或说明" value="<?php echo $e($filter['q']); ?>" size="14">
            <button type="submit">筛选</button>
            <button type="button" id="cg-clear">清空记录</button>
            <span id="cg-clear-result" class="cg-detail"></span>
        </form>

        <table class="typecho-list-table">
            <thead><tr>
                <th>时间</th><th>IP</th><th>验证方式</th><th>结果</th><th>原因</th><th>评论者</th><th>说明</th>
            </tr></thead>
            <tbody>
            <?php if (!$records['rows']): ?>
                <tr><td colspan="7">没有记录。</td></tr>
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
        <?php if ($records['pages'] > 1): ?>
        <p class="cg-admin-pager">
            <?php if ($pageNo > 1): ?><a href="<?php echo $pageUrl($pageNo - 1); ?>">« 上一页</a><?php endif; ?>
            <span>第 <?php echo $pageNo; ?> / <?php echo (int)$records['pages']; ?> 页，共 <?php echo (int)$records['total']; ?> 条</span>
            <?php if ($pageNo < $records['pages']): ?><a href="<?php echo $pageUrl($pageNo + 1); ?>">下一页 »</a><?php endif; ?>
        </p>
        <?php endif; ?>
    </div>

</div>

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
        node.textContent = (data.ok ? '✔ ' : '✘ ') + (data.message || '') + (data.detail ? '（' + data.detail + '）' : '');
        node.style.color = data.ok ? '#138a36' : '#b42318';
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
