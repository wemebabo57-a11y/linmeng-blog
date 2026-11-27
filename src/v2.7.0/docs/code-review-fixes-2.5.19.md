# 2.5.19 代码审查修复记录

日期：2026-11-08。基于本地工作副本的代码审查结果一次性修复，未连接生产数据库。

## 安全

- 修复统计代码白名单的 `iframe srcdoc` 绕过：实体编码的 `<script>` 会在浏览器解析 `srcdoc` 后执行，且 CSP 放行的 jsDelivr 可作为脚本源。现在 `isValidAnalyticsCode()` 明确拒绝 `srcdoc`，并新增 `tests/analytics-validation.php` 回归。
- 登录 Turnstile / 注册极验的验证请求增加 IP 限流，避免无效 token 放大外部请求、耗尽 PHP worker。
- SAML 之外的配置链接：`github_url`、`bilibili_url` 入库前校验 http/https，输出时统一 `Security::sanitizeUrl()`。
- `Security::redirect()` 归一化反斜杠，防止 `/\evil.com` 被浏览器解析为协议相对跳转。
- `service-probe` 同时校验 A/AAAA 记录并用 `CURLOPT_RESOLVE` 固定解析结果，封堵“只有 AAAA 记录”绕过私网检测和 DNS 重绑定。
- 备份脱敏规则改为按完整语义段匹配：补齐 `_key` 类凭据（`geetest_captcha_key`、`service_probe_key`、`auto_backup_web_key`），同时不再误伤 `smtp_host`/`smtp_username` 等非敏感项。

## 正确性

- 统一处理历史转义数据：链接、分类、赞助商、捐赠者、游戏、仓库、服务、日记、说说、评论等输出改用 `e_decoded()`；`getExcerpt()`、`parseShuoshuoImages()`、RSS/SEO 摘要先解码再输出，避免 `&amp;amp;` 和编辑累积转义。
- 分类名、友链申请 URL、评论去重同时比对原文与转义值，修复含 `&`/`<`/引号时重复检测失效。
- 注册成功改为 303 回到 `register.php?applied=1`，并把成功提示移到极验门禁分支之上，修复“提交成功却看不到提示”。
- 个人资料保存改为 PRG 重定向，修复 `currentUser()` 请求级 memo 导致页面显示旧昵称/头像。
- 管理员审核通过待审回复后补发邮件通知，修复“评论需要审核”时回复通知永不发送。
- 修复 `article_comment_enable`、`guestbook_enable`、`site_theme` 三个设置生效；移除无效的 `site_cdn` 设置项。
- 补齐 Gitee OAuth 后台配置入口（Client ID / Secret / 启用开关）。
- 登录成功路径改为数据库写操作全部完成后再写 Session，避免提示失败但已登录。
- `setSetting()` 失败会记录日志并设置请求级标记；设置页/自动备份保存会显示失败而不是假成功。

## 性能与缓存

- Live2D 表、友链测活表改用 `app_schema_fresh()/app_schema_touch()`，避免每个前台/后台请求执行 `CREATE TABLE IF NOT EXISTS`。
- RSS / Sitemap 在数据库故障时不再把空内容写入缓存；文章发布/编辑/删除同步清理 RSS/Sitemap，并补上 `/about.php` 失效。
- PageCache 增加 `app_data_degraded` 检查：查询失败（不仅是连接失败）时不再缓存缺数据页面。
- `app_no_cache_headers()` 同时禁用 PageCache，空标签结果不会落盘。
- 管理员回复评论后清理评论相关页面缓存。
- GitHub 图库上传、评论回复、服务探测在完成鉴权后释放 Session 锁，避免长时间网络操作阻塞同一用户其它请求。
- `CommentMeta` 单请求外部解析上限从 6 降到 2，降低旧评论首屏延迟。

## 前端 / 运维

- 移除 `admin/backup.php` 的内联 `onsubmit`，改用已有的 `data-confirm`；背景遮罩滑块的 `oninput` 移到 `admin-settings.js`，符合 CSP。
- 仪表盘不再懒触发自动备份；备份只走 CLI/cron 或后台手动执行。
- Nginx 示例 `fastcgi_read_timeout` 从 60 提到 300，并增加 `www` → 根域 301，避免 OAuth/AI 同源校验在 www 上失败。
- `APP_VERSION` 升为 `2.5.19`，刷新静态资源与页面缓存版本。

## 验证

```bash
php -l  # 全部 PHP 文件通过
php tests/analytics-validation.php
php tests/markdown-tables.php
php tests/review-storage.php
php tests/review-resilience.php
php tests/review-auth.php
php tests/review-api.php
php tests/review-cache.php
php tests/link-health.php
php tests/link-notifications.php
php tests/backup-snapshot.php
php tests/ai-summary-session.php
php tests/diary-fix-test.php
php tests/security-fix-test.php
php tests/register-rate-limit.php
php tests/extreme-test.php
```

所有现有隔离回归通过。未进行真实数据库、SMTP、GitHub API、Gitee OAuth 和线上 Nginx 的端到端验证；部署前仍需在服务器执行 `nginx -t` 并按实际 PHP-FPM socket、证书路径调整配置。
