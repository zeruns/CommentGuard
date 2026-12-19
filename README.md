# CommentGuard - Typecho 评论防垃圾插件（人机验证）

访客发表评论前先完成一次人机验证，通过才放行的 Typecho 插件。内置两种零依赖的自建验证，也支持[阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf)验证码、[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)验证码和 Cloudflare Turnstile，后台随时切换。

五种验证方式后台可切换 · 没带验证凭证的评论直接拒绝 · 零第三方依赖 · 主方式失效时备用方式自动顶上

> 本项目的设计与代码由 AI 辅助生成。

**[English](README.en.md) \| 简体中文**

[项目简介](#项目简介) · [效果预览](#效果预览) · [安装](#安装) · [设置说明](#设置说明) · [工作原理](#工作原理) · [常见问题](#常见问题)

## 项目简介

Typecho 的评论入口默认没有任何人机验证，垃圾评论只能靠事后审核或者关键词拦截。CommentGuard 在评论入库之前加一道验证：

- 机器人脚本直接向评论接口 POST 数据、不带验证凭证的，**直接拒绝**（可以改成转待审核），不会触发后面的 AI 审核、邮件微信通知等插件
- 真人访客点“发表评论”时弹出一道验证，通过后自动提交，已经填好的内容不会丢
- 每条评论“本来会不会被拦、因为什么”都记在后台，方便观察有没有误拦
- 第三方验证码出问题时（接口不通、密钥失效、欠费），可以自动切到自建验证，整站不会因此不能评论

### 适用场景

- 待审核里每天一堆 AI 生成的泛泛夸奖，关键词、链接类插件拦不住的博客
- 不想用 Google reCAPTCHA（国内加载不出来）的站点
- 想先把机器人脚本挡在门外，又暂时不想买验证码服务的站长：自建方式不需要任何密钥

## 效果预览

| 自建 · 算术图片 | Cloudflare Turnstile |
| --- | --- |
| ![算术图片验证](screenshots/math.png) | ![Turnstile](screenshots/turnstile.png) |
| **[阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf)验证码 2.0** | **[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)验证码** |
| ![阿里云验证码](screenshots/aliyun.png) | ![腾讯云验证码](screenshots/tencent.png) |

工作量证明是“无感”的：访客只会看到一条“正在验证”的提示，桌面浏览器一般 1 秒内完成。

## 功能特性

### 五种验证方式

| 验证方式 | 访客要做什么 | 需要准备什么 | 说明 |
| --- | --- | --- | --- |
| 自建 · 工作量证明 | 无感，等一下即可 | 不需要 | 浏览器算一道 SHA-256 的题，服务端一次哈希就能核对 |
| 自建 · 算术图片 | 填一道加减算式的结果 | PHP 的 GD 扩展 | 每题 5 分钟有效、最多答 3 次、同一 IP 限次 |
| [阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf)验证码 2.0 | 滑块或无痕 | SceneId、prefix、RAM 子账号 AccessKey | 官方按量计费 |
| [腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)验证码 | 滑块或点选 | CaptchaAppId、AppSecretKey、SecretId/SecretKey | 需要有套餐包（或已开通后付费） |
| Cloudflare Turnstile | 勾选或无感 | Site Key、Secret Key | 官方说明免费版不包含中国大陆境内使用 |

默认使用**自建工作量证明**；没带验证凭证的评论默认**直接拒绝**。

### 其它

- **凭证一次性**：同一道题只能用一次，重放会被拒绝并记一条记录
- **蜜罐 + 最短停留时间**：表单里放一个对人隐藏的输入框；页面打开不到设定秒数就提交的视为机器人
- **备用方式**：第三方验证码可以配一个自建方式作备用，组件加载不出来或服务端接口出错时自动顶上
- **可先观察后拦截**：运行模式设为“只记录不拦截”时前台照常验证、评论不拦，只把“本来会不会被拦”记下来
- **防护记录**：后台查看每条记录的 IP、验证方式、结果、原因，有近 7 天统计，可筛选、清空
- **密钥自检**：后台点一下“测试”，用无效凭证真的调一次接口，告诉你密钥对不对、还差什么
- **小范围试用**：可以只对指定文章或路径生效
- **已登录用户免验证**、**拦截引用通知（trackback / pingback）** 可选

## 安装

### 环境要求

| 项目 | 要求 |
| --- | --- |
| Typecho | 1.2 / 1.3（在 1.3.0 上开发和测试） |
| PHP | 7.2 及以上（在 PHP 8.3 上测试） |
| PHP 扩展 | 算术图片需要 GD（最好带 FreeType）；调第三方接口建议有 curl |
| 数据库 | MySQL（已测试）；建表语句做了兼容，SQLite / PostgreSQL 理论可用但未测试 |
| 其它 | 不需要 Composer，没有任何第三方 PHP 依赖 |

### 安装步骤

1. 在 [Releases](https://github.com/zeruns/CommentGuard/releases) 下载压缩包，或者 `git clone git@github.com:zeruns/CommentGuard.git`
2. 把整个 `CommentGuard` 目录放到站点的 `usr/plugins/` 下，最终结构是 `usr/plugins/CommentGuard/Plugin.php`（也可以在后台“插件”页直接上传 zip）
3. 后台 → 控制台 → 插件 → 找到 **CommentGuard** → 启用。启用时会自动建三张表（`<前缀>cg_used`、`<前缀>cg_math`、`<前缀>cg_log`）并生成插件密钥
4. 到 **设置 → 插件 → CommentGuard** 选择验证方式。第三方验证码要填密钥，填完到 **管理 → 评论防护** 点“测试”确认
5. 如果站点开了整页缓存（宝塔“网站加速”、TpCache、CDN 等），**清一次缓存**

文件权限和其它插件一致即可：目录 755、文件 644，属主为运行 PHP 的用户。

刚上线建议先把“运行模式”设为**只记录不拦截**观察一两天，确认没有误拦再切回“拦截”。

### 升级

用新版本覆盖 `usr/plugins/CommentGuard` 目录（不要先删旧目录，避免覆盖过程中访客取不到脚本），然后清一次整页缓存。如果新版本的更新说明里提到有数据库变更，再停用、启用一次插件。设置和记录都保留。

## 设置说明

| 设置 | 默认 | 说明 |
| --- | --- | --- |
| 运行模式 | 拦截 | “只记录不拦截”时照常验证但不拦评论，只写记录 |
| 验证方式 | 自建 · 工作量证明 | 五种任选 |
| 备用验证方式 | 不用 | 可选工作量证明或算术图片，只在主方式失效时使用 |
| 没带验证凭证的评论 | 直接拒绝 | 不开 JavaScript 的程序提交的评论没有凭证 |
| 第三方验证接口出错时 | 转待审核 | 接口连不上、密钥不对、欠费时的兜底 |
| 仅对以下内容生效 | 空（全部） | 填文章 cid 或路径，逗号分隔，可以先用小范围试用 |
| 最短停留时间 | 2 秒 | 页面打开后不到这个时间就提交，视为机器人；0 表示不检查 |
| 蜜罐 | 开启 | 表单里放一个对人隐藏的输入框，被填了就是机器人 |
| 已登录用户免验证 | 开启 | 站长回复评论不需要验证 |
| 引用通知 | 不拦截 | 打开后 trackback / pingback 全部拒绝 |
| 保留记录条数 | 2000 | 超过后自动删最早的 |
| 工作量证明难度 | 标准（4 个十六进制 0） | 低 / 标准 / 高 |
| 算术图片难度 | 标准 | 简单（10 以内加法）/ 标准（两位数加减）/ 较难（三位数连加减） |

### 第三方密钥从哪里拿

| 方式 | 需要填写 | 获取位置 |
| --- | --- | --- |
| [阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf)验证码 2.0 | Scene ID、prefix、AccessKeyId、AccessKey Secret | 验证码控制台 → 场景（SceneId 和接入脚本地址里的 prefix）；RAM 子账号的 AccessKey，需要给这个用户授予验证码服务权限（系统策略 `AliyunYundunAFSFullAccess`） |
| [腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)验证码 | CaptchaAppId、AppSecretKey、SecretId、SecretKey | 验证码控制台 → 验证码应用（应用 ID 和密钥）；调用云 API 用的一对 SecretId / SecretKey，建议用子账号 |
| Cloudflare Turnstile | Site Key、Secret Key | Cloudflare 控制台 → Turnstile → 添加站点 |

[阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf)验证码产品开通地址：[https://www.aliyun.com/product/security/captcha?userCode=jdjc69nf](https://www.aliyun.com/product/security/captcha?userCode=jdjc69nf)

[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)验证码产品开通地址：[https://cloud.tencent.com/act/cps/redirect?redirect=10717&cps_key=69aab81d20a9e10e5ad56107d5303535](https://cloud.tencent.com/act/cps/redirect?redirect=10717&cps_key=69aab81d20a9e10e5ad56107d5303535)

- **[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)验证码的计费**：按客户端验证次数计费。新用户可在控制台领免费体验包（2 万次、7 天）；按量付费（后付费，0.005 元/次、按日结算）不能单独开通，购买套餐包时账户有余额会自动开通后付费（套餐包超量或过期后继续服务），也可以提交工单让客服开通后付费。没有可用套餐且未开通后付费时，接口会报“无有效套餐包/账户已欠费”，此时验证不会真正生效
- 云账号建议用**只有验证码权限的子账号**密钥，不要用主账号

填完到 **管理 → 评论防护 → 第三方密钥自检** 点“测试”：它会用**无效凭证**真的调一次接口，对方把无效凭证判为不通过，就说明密钥和签名是对的，这一步不产生验证费用。

## 工作原理

1. 评论入库前只有一个拦截点：`Widget\Feedback->comment`。本插件用高优先级注册，排在其它默认插件之前，被拦的评论不会触发后面的 AI 审核、通知等插件
2. 访客点提交时，前端才向 `/action/comment-guard?do=prepare` 取题，所以 PJAX 翻页后依然有效
3. 验证通过后，前端把凭证放进隐藏字段 `cg_token`，服务端在评论钩子里核对
4. 凭证核对规则：
   - 工作量证明：题目由插件密钥签名，服务端重算一次哈希即可；用过的题目记在 `cg_used` 表里，不能重复使用
   - 算术题：算式由题目编号和插件密钥确定，数据库里只存答案的 HMAC；题目过期、答错 3 次或被用过都不能再用
   - 第三方验证码：把票据交给对应平台的服务端接口核对（[阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) `VerifyIntelligentCaptcha`、[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) `DescribeCaptchaResult`、Cloudflare `siteverify`）
5. 记录结果到 `cg_log`，按设置决定放行、拒绝还是转待审核

只拦截评论表单提交，不影响后台回复、导入评论等其它入口。

## 兼容性

- 在 Handsome 10.1.0（AJAX 评论 + PJAX 翻页 + 私密评论）上做过浏览器端到端测试
- 其它主题只要是标准的 `<form>` 提交（`id="comment_form"`、`id="comment-form"`，或者 action 以 `/comment` 结尾）都能识别；主题有自己的提交拦截导致验证面板不出现的，给表单加 `data-commentguard` 属性
- 不开 JavaScript 的访客按“没带验证凭证”处理（默认拒绝）

## 安全说明

- 密钥以明文存在 `options` 表里（Typecho 插件的通用做法），请只给数据库必要的人访问权限
- 使用自建方式时，插件不会向任何第三方发送数据；使用第三方验证码时，访客的浏览器会加载对应平台的脚本，服务端会把验证票据和访客 IP 交给该平台核对
- 防护记录里会保存评论者的 IP 和昵称，超过“保留记录条数”后自动删除最早的
- 插件的服务端出站请求只访问固定的三个 https 接口地址，不跟随跳转

## 常见问题

| 现象 | 处理 |
| --- | --- |
| 访客说评论发不出去 | 管理 → 评论防护 看最近记录的原因；确认所选验证方式要的密钥填全了；临时把运行模式改成“只记录”可以立刻恢复评论 |
| 点发表评论后页面一直转圈、什么都点不了 | 1.0.2 及更早版本：在后台去掉备用方式之后，访客手里改设置之前缓存的页面会反复切换验证。升级到 1.0.3 并清一次整页缓存 |
| 刚启用、停用或改过设置后，访客提交被拒 | 站点整页缓存里还是旧页面（没有验证脚本）。清整页缓存：宝塔“网站加速”要重启 nginx 才会清（reload 不清），TpCache 清 memcached，CDN 在控制台刷新；访客 Ctrl+F5 |
| 点发表评论后提示“验证组件暂时不可用，已改用备用验证” | 主方式的组件没加载出来，或者它自己报了错（[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)没有套餐包、网络不通、AppId 或域名不匹配等）。到 管理 → 评论防护 的“第三方密钥自检”点“测试”，按提示处理 |
| 后台自检失败 | 按提示处理：[腾讯云](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535)“没有套餐包”去控制台领体验包、购买套餐（购买时账户有余额会自动开通后付费）或提交工单开通后付费；[阿里云](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf)“没有权限”给 RAM 用户加 `AliyunYundunAFSFullAccess`；Turnstile 国内服务器可能连不上，稍后重试 |
| 用 Turnstile，部分访客直接进了备用验证 | 国内网络到 Cloudflare 不稳定，这是预期行为；受众主要在国内建议换自建或国内验证码 |
| 算术图片是方块 | PHP 没有 GD 或字体文件不可读；换成工作量证明，或者安装 GD / FreeType |
| 手机验证很慢 | 把工作量证明难度调成“低”，或者改用算术图片 |
| 反复测试时提示“获取验证的次数太多” | 算术题对同一 IP 有限次（10 分钟内最多取 6 道题，半小时内答错 5 次会暂时禁止），等一会儿再试 |
| 停用后访客看到“网络出了点问题” | 访客拿到的是停用前的旧页面。对话框里有“仍然提交（不验证）”可以直接提交；清一次整页缓存即可恢复 |

调试时把“运行模式”设为“只记录不拦截”：访客照常完成验证、评论照常提交，只会在记录里标出“本来会不会被拦”。

## 更新记录

见 [CHANGELOG.md](CHANGELOG.md)。

## 项目结构

```
CommentGuard/
├── Plugin.php            插件入口：启用/停用、设置表单、评论与引用通知钩子、前台输出
├── Action.php            /action/comment-guard 接口：发题、算术图、作答、自检、清空记录
├── records.php           后台“评论防护”页面
├── Config.php            设置读取/保存、插件密钥
├── Guard.php             一次评论提交的判定流程
├── Installer.php         建表与清理
├── Log.php               防护记录与统计
├── Health.php            后台环境检查
├── Http.php              只访问固定 https 地址的 HTTP 客户端
├── Util.php              编码、随机数等小工具
├── Sign/
│   ├── Acs3.php          阿里云 OpenAPI 3.0 签名
│   └── Tc3.php           腾讯云 API 3.0 签名
├── Provider/
│   ├── Pow.php           自建工作量证明
│   ├── Math.php          自建算术图片（含画图）
│   ├── Aliyun.php        阿里云 VerifyIntelligentCaptcha
│   ├── Tencent.php       腾讯云 DescribeCaptchaResult
│   └── Turnstile.php     Cloudflare siteverify
├── assets/
│   ├── guard.js          前台脚本（无依赖，提交时才取题）
│   ├── guard.css         面板样式（含深色模式）
│   ├── LiberationSans-Bold.ttf   画算术题用的字体
│   └── FONT-LICENSE.txt  字体许可证
└── screenshots/          README 用截图
```

## 作者

- 博客：[Zeruns's Blog](https://blog.zeruns.com/)
- 本项目是在作者的博客上开发并实际运行的，有问题欢迎提 Issue

## 交流群

站长交流群：[767557452](https://jq.qq.com/?_wv=1027&k=wgSx4AYc)

## 推荐阅读

- [高性价比和便宜的VPS/云服务器推荐](https://blog.zeruns.com/archives/383.html)
- [阿里云ESA（CDN）测评](https://blog.zeruns.com/archives/920.html)
- [Discourse论坛搭建教程](https://blog.zeruns.com/archives/919.html)

## 许可证

[GNU General Public License v2.0](LICENSE)

`assets/LiberationSans-Bold.ttf` 来自 [Liberation Fonts](https://pagure.io/liberation-fonts/)（Red Hat, Inc.），按 GPL v2 加字体例外条款分发，条款见 `assets/FONT-LICENSE.txt`。
