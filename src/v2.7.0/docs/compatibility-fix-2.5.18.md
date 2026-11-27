# 2.5.18 修复记录

日期：2026-11-07。修改已保存于本地工作目录，尚未发布到服务器。

## 连接故障的结论

用户反馈普通浏览器可以访问，但电脑隐私窗口和 iPhone Edge 曾显示浏览器连接错误页；随后用户确认恢复正常。此次没有取得具体错误码，且本地诊断环境无法直接完成公网 TLS 检查，因此未确认根因，也不把后面的前端修复作为这一故障已解决的证据。

若再次出现，应保留完整网址、错误码、发生时间及网络环境，再核对线上证书链、DNS A/AAAA、IPv6 可达性和 WAF 日志。完整证书链缺失确实可能导致不同浏览器表现不同，见 [Nginx 官方说明](https://nginx.org/en/docs/http/configuring_https_servers.html#chains)，但目前没有证据确认本站存在该问题。

## 已实施的修改

- 登录使用独立脚本显式加载 Turnstile，移除登录页不需要的通用组件请求。SDK 加载 15 秒后提示超时；验证长时间未结束时提示并提供重试。明确显示网络、密钥、域名授权和验证过期错误；刷新或从浏览器历史恢复时不复用过期 token。
- 密码编码改在 `formdata` 事件中处理提交数据，不再禁用密码框，避免取消提交后无法继续登录。旧浏览器保持原始字段提交。
- 注册极验增加 SDK/初始化超时、失败重试和有界的结果提交，等待组件就绪后才能打开验证。
- 服务端仍强制校验验证码。Turnstile 校验限制输入类型和长度，拒绝非成功 HTTP 响应及异常上游数据，保持 TLS 验证和 3 秒连接、5 秒总请求上限。实现依据 [Cloudflare 服务端验证文档](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/) 和 [错误处理文档](https://developers.cloudflare.com/turnstile/troubleshooting/client-side-errors/)。
- 存储被禁止时，主题切换保留当前页面内状态；兼容旧媒体查询监听 API；缺少 IntersectionObserver 时直接显示计数；修复微信二维码触发未定义函数的问题。
- Prism 高亮资源按依赖顺序动态加载，保留完整性校验。CDN 故障不再拖住正文、导航和主题初始化；非关键组件设置加载超时并隔离失败。
- 公共函数库不再加载即连接数据库。数据库连接设置 5 秒等待上限，同一请求连接失败后不反复重试；异常交给现有错误处理及业务降级逻辑。故障响应使用 503/no-store，缺数据页不写入页面缓存。
- Nginx 示例修复 `/assets/` 的 `^~` 跳过安全正则的问题，保留静态资源缓存并使敏感文件与脚本拒绝规则生效。补充完整证书链、根域/www 证书覆盖和 IPv6 配置说明。
- `APP_VERSION` 升为 `2.5.18`，让发布后的静态资源和源站页面缓存更新。

## 发布文件

PHP：`login.php`、`register.php`、`includes/config.php`、`includes/Security.php`、`includes/Database.php`、`includes/functions.php`、`includes/PageCache.php`、`template/header.php`、`template/footer.php`。

JavaScript：`assets/js/main.js`、`assets/js/component-loader.js`、`assets/js/code-highlight.js`（新增）、`assets/js/login-captcha.js`（新增）、`assets/js/geetest-register.js`。

上传 PHP 和 JavaScript 文件时保留服务器自身配置值；本次没有更改 `.env` 或数据库结构。`nginx.example.conf` 是配置参考，修改实际站点配置后需在服务器运行 `nginx -t`，通过后再重载。

## 验证方式与限制

已运行现有认证、会话、缓存、API、存储、备份、友链、Markdown 等隔离回归，并新增浏览器兼容、验证码和数据库故障测试。测试使用替身、临时文件或本机 HTTP 服务，不连接生产数据库，也不提交真实登录。

本地 PHP/JavaScript 语法检查通过。没有真实 iPhone Edge、隐私窗口及线上登录的端到端测试；没有在实际服务器运行 `nginx -t`。发布后仍需在这些真实环境确认页面访问、验证码加载、失败重试和登录。
