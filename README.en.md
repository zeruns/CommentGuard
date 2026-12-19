# CommentGuard - Anti-Spam Plugin for Typecho (Human Verification)

A Typecho plugin that asks visitors to pass a human check before their comment is accepted. It ships with two zero-dependency built-in methods and also supports [Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) Captcha, [Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) Captcha and Cloudflare Turnstile, switchable from the admin panel at any time.

Five verification methods, switchable in the admin panel · Comments without a verification token are rejected · No third-party PHP dependencies · Automatic fallback when the primary method fails

> The design and code of this project were generated with AI assistance.

**English** | [简体中文](README.md)

[Overview](#overview) · [Screenshots](#screenshots) · [Installation](#installation) · [Settings](#settings) · [How it works](#how-it-works) · [FAQ](#faq)

## Overview

By default Typecho's comment endpoint has no human verification at all, so spam can only be dealt with after the fact (moderation queues, keyword filters). CommentGuard adds a verification step before a comment is stored:

- Bot scripts that POST directly to the comment endpoint **without a verification token are rejected outright** (configurable: mark as pending instead), and later plugins such as AI moderation or notification hooks are never triggered
- Real visitors see a verification prompt when they click "Submit"; once it passes, the form is submitted automatically with everything they typed still in place
- Every comment is logged with "would it have been blocked, and why", so you can watch for false positives
- When a third-party captcha has an outage (API unreachable, key revoked, account in arrears) the plugin can fall back to a built-in method, so commenting keeps working

### Use cases

- Blogs whose moderation queue fills up with generic AI-generated praise that keyword or link filters cannot catch
- Sites that do not want Google reCAPTCHA (unreachable in mainland China)
- Site owners who want to keep bot scripts out without paying for a captcha service yet: the built-in methods need no keys at all

## Screenshots

| Built-in · Arithmetic image | Cloudflare Turnstile |
| --- | --- |
| ![Arithmetic captcha](screenshots/math.png) | ![Turnstile](screenshots/turnstile.png) |
| **[Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) Captcha 2.0** | **[Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) Captcha** |
| ![Aliyun Captcha](screenshots/aliyun.png) | ![Tencent Cloud Captcha](screenshots/tencent.png) |

Proof of work is invisible: the visitor only sees a short "Verifying…" toast, usually gone within a second on a desktop browser.

## Features

### Five verification methods

| Method | What the visitor does | What you need | Notes |
| --- | --- | --- | --- |
| Built-in · Proof of work | Nothing (invisible) | Nothing | The browser solves a SHA-256 puzzle; the server verifies it with a single hash |
| Built-in · Arithmetic image | Type the result of a simple sum | PHP GD extension | Each puzzle is valid for 5 minutes, at most 3 attempts, rate-limited per IP |
| [Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) Captcha 2.0 | Slider or invisible | SceneId, prefix, a RAM user's AccessKey | Pay-as-you-go |
| [Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) Captcha | Slider or icon selection | CaptchaAppId, AppSecretKey, SecretId/SecretKey | Requires a package (or postpaid enabled) |
| Cloudflare Turnstile | Checkbox or invisible | Site Key, Secret Key | The free tier does not cover mainland China |

The default is **built-in proof of work**, and comments **without a token are rejected** by default.

### More

- **Single-use tokens**: each puzzle can be used once; replays are rejected and logged
- **Honeypot + minimum dwell time**: a hidden input that only bots fill in, and a minimum time between page load and submit
- **Fallback method**: pair a third-party captcha with a built-in one; it takes over automatically when the widget fails to load or the server API errors out
- **Observe before enforcing**: in "log only" mode the front end still runs verification but comments are never blocked; it only records what would have been blocked
- **Logs**: view IP, method, result and reason for every entry in the admin panel, with 7-day statistics, filters and a "clear" button
- **Key self-test**: one click in the admin panel calls the real API with an invalid token and tells you whether the keys are right and what is missing
- **Scoped rollout**: limit the plugin to specific posts or paths
- Optional **skip verification for logged-in users** and **block trackback / pingback**

## Installation

### Requirements

| Item | Requirement |
| --- | --- |
| Typecho | 1.2 / 1.3 (developed and tested on 1.3.0) |
| PHP | 7.2 or later (tested on PHP 8.3) |
| PHP extensions | GD for the arithmetic image (FreeType recommended); curl recommended for third-party API calls |
| Database | MySQL (tested); the installer is adapter-aware, SQLite / PostgreSQL should work but are untested |
| Other | No Composer, no third-party PHP dependencies |

### Steps

1. Download a package from [Releases](https://github.com/zeruns/CommentGuard/releases), or `git clone git@github.com:zeruns/CommentGuard.git`
2. Put the whole `CommentGuard` directory under your site's `usr/plugins/`, so the layout is `usr/plugins/CommentGuard/Plugin.php` (you can also upload the zip on the admin "Plugins" page)
3. Admin → Console → Plugins → find **CommentGuard** → Activate. Activation creates three tables (`<prefix>cg_used`, `<prefix>cg_math`, `<prefix>cg_log`) and generates the plugin secret
4. Go to **Settings → Plugins → CommentGuard** and pick a method. Third-party captchas need keys; after entering them, click "Test" under **Manage → Comment Protection**
5. If your site uses full-page caching (BT panel "Site Acceleration", TpCache, a CDN, …), **purge the cache once**

File permissions: the same as any other plugin (directories 755, files 644, owned by the PHP user).

When going live, consider running in "log only" mode for a day or two first and switch to "enforce" once the log shows no false positives.

### Upgrading

Copy the new version over `usr/plugins/CommentGuard` (do not delete the old directory first, so visitors never get a missing script during the copy), then purge the full-page cache. If the changelog mentions database changes, deactivate and activate the plugin once more. Settings and logs are kept.

## Settings

| Setting | Default | Description |
| --- | --- | --- |
| Mode | Enforce | In "log only" mode verification still runs but comments are never blocked; it only writes log entries |
| Verification method | Built-in · proof of work | One of the five |
| Fallback method | None | Proof of work or arithmetic image; only used when the primary method fails |
| Comments without a token | Reject | Scripts that submit without JavaScript carry no token |
| When the third-party API fails | Mark as pending | Used when the API is unreachable, keys are wrong or the account is in arrears |
| Apply only to | Empty (everything) | Post cids or paths, comma-separated; handy for a limited trial |
| Minimum dwell time | 2 seconds | Submitting sooner than this after page load counts as a bot; 0 disables |
| Honeypot | On | A hidden input that only bots fill in |
| Skip logged-in users | On | The site owner can reply without verification |
| Trackbacks | Don't block | When enabled, all trackback / pingback requests are rejected |
| Log entries to keep | 2000 | Oldest entries are pruned automatically |
| Proof-of-work difficulty | Standard (4 hex zeros) | Low / Standard / High |
| Arithmetic difficulty | Standard | Easy (single-digit addition) / Standard (two-digit sums) / Hard (three-digit chains) |

### Where to get third-party keys

| Method | Fields | Where |
| --- | --- | --- |
| [Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) Captcha 2.0 | Scene ID, prefix, AccessKeyId, AccessKey Secret | Captcha console → scenario (SceneId, and the prefix inside the script URL); the AccessKey of a RAM user that has been granted captcha permissions (system policy `AliyunYundunAFSFullAccess`) |
| [Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) Captcha | CaptchaAppId, AppSecretKey, SecretId, SecretKey | Captcha console → captcha app (app ID and key); a SecretId / SecretKey pair for calling the cloud API, preferably a sub-account |
| Cloudflare Turnstile | Site Key, Secret Key | Cloudflare dashboard → Turnstile → add site |

[Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) Captcha sign-up: [https://www.aliyun.com/product/security/captcha?userCode=jdjc69nf](https://www.aliyun.com/product/security/captcha?userCode=jdjc69nf)

[Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) Captcha sign-up: [https://cloud.tencent.com/act/cps/redirect?redirect=10717&cps_key=69aab81d20a9e10e5ad56107d5303535](https://cloud.tencent.com/act/cps/redirect?redirect=10717&cps_key=69aab81d20a9e10e5ad56107d5303535)

- **[Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) Captcha billing**: billed per client-side verification. New users can claim a free trial package in the console (20,000 verifications, 7 days). Postpaid pay-as-you-go (CNY 0.005 per verification, settled daily) cannot be enabled on its own: purchasing a package with a positive account balance enables postpaid automatically (it keeps working after the package runs out or expires), or you can open a ticket to enable postpaid. Without a valid package or postpaid the API reports "no valid package / account in arrears" and verification does not actually take effect
- Use keys from a **sub-account limited to captcha permissions**, never the root account

After entering the keys, click "Test" under **Manage → Comment Protection → key self-test**: it calls the real API once with an **invalid token**. If the provider rejects the invalid token, the keys and the signature are correct, and this step costs nothing.

## How it works

1. There is a single interception point before a comment is stored: `Widget\Feedback->comment`. The plugin registers with a high priority so it runs before other default plugins, and a blocked comment never reaches AI moderation, notifications and the like
2. The front end fetches a puzzle only when the visitor submits, from `/action/comment-guard?do=prepare`, so it keeps working after PJAX navigation
3. After verification the front end puts the token into a hidden field `cg_token`; the server verifies it inside the comment hook
4. Token verification:
   - Proof of work: puzzles are signed with the plugin secret and verified with one hash; used puzzles are recorded in `cg_used` and cannot be reused
   - Arithmetic: the expression is derived from the puzzle id and the plugin secret, and only an HMAC of the answer is stored; expired puzzles, 3 wrong attempts or a used puzzle are all rejected
   - Third-party captchas: the ticket is verified with the provider's server API ([Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) `VerifyIntelligentCaptcha`, [Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) `DescribeCaptchaResult`, Cloudflare `siteverify`)
5. The outcome is written to `cg_log`, and the comment is accepted, rejected or marked as pending according to the settings

Only the public comment form is affected; admin replies, imports and other entry points are untouched.

## Compatibility

- Tested end to end in a browser with Handsome 10.1.0 (AJAX comments + PJAX + private comments)
- Other themes work as long as the form is a standard `<form>` (`id="comment_form"`, `id="comment-form"`, or an action ending in `/comment`). If the theme has its own submit interception that prevents the prompt, add a `data-commentguard` attribute to the form
- Visitors without JavaScript are treated as "no token" (rejected by default)

## Security notes

- Keys are stored in plain text in the `options` table (the usual Typecho convention); keep database access to those who need it
- With the built-in methods the plugin sends nothing to any third party. With a third-party captcha the visitor's browser loads that provider's script, and the server hands the ticket and the visitor's IP to the provider for verification
- The log stores the commenter's IP and name; entries beyond "log entries to keep" are deleted automatically
- Outbound requests from the plugin only go to three fixed https endpoints and never follow redirects

## FAQ

| Symptom | What to do |
| --- | --- |
| Visitors say they cannot post comments | Check the recent entries under Manage → Comment Protection; make sure the keys for the selected method are complete; switching to "log only" mode restores commenting immediately |
| The page keeps spinning after clicking Submit and nothing can be clicked | Version 1.0.2 and earlier: after the fallback method was removed in the admin panel, a page cached before that change kept switching verification over and over. Upgrade to 1.0.3 and purge the full-page cache |
| Comments rejected right after activating, deactivating or changing settings | The full-page cache still serves the old page (without the script). Purge it: with BT panel "Site Acceleration" you must restart nginx (reload is not enough); clear memcached for TpCache; refresh the CDN in its console; visitors press Ctrl+F5 |
| "The verification component is unavailable, switching to the fallback method" | The primary widget failed to load or reported an error (no [Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) package, network blocked, app ID or domain mismatch, …). Click "Test" under Manage → Comment Protection and follow the hint |
| Key self-test fails | Follow the hint: [Tencent Cloud](https://cloud.tencent.com/act/cps/redirect?redirect=2446&cps_key=69aab81d20a9e10e5ad56107d5303535) "no package" → claim the trial, buy a package (postpaid is enabled automatically when the account has a positive balance) or open a ticket for postpaid; [Aliyun](https://www.aliyun.com/minisite/goods?userCode=jdjc69nf) "no permission" → grant `AliyunYundunAFSFullAccess` to the RAM user; Turnstile may be unreachable from servers in mainland China, retry later |
| With Turnstile some visitors land in the fallback method | Mainland China routes to Cloudflare are unreliable; this is expected. If your audience is mainly in China, use a built-in or domestic method |
| Arithmetic image shows boxes | PHP has no GD or the font file is unreadable; switch to proof of work, or install GD / FreeType |
| Verification is slow on phones | Lower the proof-of-work difficulty to "Low", or use the arithmetic image |
| "Too many verification requests" while testing | Arithmetic puzzles are rate-limited per IP (at most 6 puzzles per 10 minutes, 5 wrong answers in 30 minutes pauses issuing); wait a while |
| After deactivating, visitors see "Network error" | They still have the old page from before deactivation. The dialog has a "Submit anyway (unverified)" button; purge the full-page cache to clear it |

For debugging, set the mode to "log only": visitors still complete verification and comments are still posted; the log just records what would have been blocked.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Project structure

```
CommentGuard/
├── Plugin.php            Entry point: activate/deactivate, settings form, comment and trackback hooks, front-end output
├── Action.php            /action/comment-guard: issue puzzle, arithmetic image, answer, self-test, clear log
├── records.php           Admin "Comment Protection" page
├── Config.php            Settings and plugin secret
├── Guard.php             Decision flow for one comment submission
├── Installer.php         Table creation and cleanup
├── Log.php               Protection log and statistics
├── Health.php            Environment checks for the admin page
├── Http.php              HTTP client restricted to fixed https endpoints
├── Util.php              Encoding, randomness and other helpers
├── Sign/
│   ├── Acs3.php          Aliyun OpenAPI 3.0 signature
│   └── Tc3.php           Tencent Cloud API 3.0 signature
├── Provider/
│   ├── Pow.php           Built-in proof of work
│   ├── Math.php          Built-in arithmetic image (including rendering)
│   ├── Aliyun.php        Aliyun VerifyIntelligentCaptcha
│   ├── Tencent.php       Tencent Cloud DescribeCaptchaResult
│   └── Turnstile.php     Cloudflare siteverify
├── assets/
│   ├── guard.js          Front-end script (no dependencies, fetches the puzzle on submit)
│   ├── guard.css         Panel styles (dark mode included)
│   ├── LiberationSans-Bold.ttf   Font used to draw the arithmetic image
│   └── FONT-LICENSE.txt  Font license
└── screenshots/          Screenshots used by the README
```

## Author

- Blog: [Zeruns's Blog](https://blog.zeruns.com/)
- The plugin was developed on, and runs in production on, the author's own blog. Issues are welcome

## Community

Webmaster group (QQ): [767557452](https://jq.qq.com/?_wv=1027&k=wgSx4AYc) (Chinese)

## Further reading

- [VPS / cloud server recommendations](https://blog.zeruns.com/archives/383.html) (Chinese)
- [Aliyun ESA (CDN) review](https://blog.zeruns.com/archives/920.html) (Chinese)
- [How to set up a Discourse forum](https://blog.zeruns.com/archives/919.html) (Chinese)

## License

[GNU General Public License v2.0](LICENSE)

`assets/LiberationSans-Bold.ttf` comes from [Liberation Fonts](https://pagure.io/liberation-fonts/) (Red Hat, Inc.) and is distributed under GPL v2 with the font exception; see `assets/FONT-LICENSE.txt`.
