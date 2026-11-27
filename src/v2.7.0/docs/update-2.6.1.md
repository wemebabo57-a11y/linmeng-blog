# 商业版 2.6.1 升级说明

本次以 `me` 版 2.5.16 为功能参考，在商业版 2.6.0 上增量合并。工作目录为 `kslinmeng.cn-buiness`，未修改 `me` 和开源版，也未操作线上站点。

## 新增与同步

- 日记：Markdown 长文、图片、心情、天气、按月筛选、分页、单篇地址和后台管理。
- Live2D：本地或外链模型、模型切换、后台上传与设置、隔离画布、透明背景、加载重试、AI 流式连续对话。
- AI：文章总结模型选择、可用 Provider 自动回退、SSE 分块和多轮上下文修复。
- 友链：保存站长邮箱、驳回原因通知、移除通知、历史申请邮箱补全；通知联系方式读取商业版公开邮箱配置。
- 前台：统一导航、独立页脚、首页响应式布局、图片可见性队列、按需加载天气/日历/一言/看板娘、图库分页。
- 稳定性：OAuth 共用回调与升级入口、评论转义兼容、会话校验、版本化页面缓存、精确失效及备份恢复保护。

## 保留的商业功能

软件镜像及管理、在线工具、蓝奏云解析、音乐播放器、安装向导与 ZIP 恢复、GitHub 自动备份、站长身份/头像/邮箱/Telegram/备案自定义均继续提供。保留图库最高 100MB 和原上传频率；归档、服务列表、侧栏友链及标签不截断为 me 版新加入的数量上限。后台访问的到期备份、状态页的到期探测继续兜底执行，PHP-FPM 可先返回页面再运行。

## 覆盖升级

1. 备份现站数据库和目录。覆盖程序文件，保留现站 `.env`、`includes/config_installed.php`、`includes/articles/`、`assets/uploads/`、自定义 `assets/live2d/` 模型及站点自己的 `robots.txt` 地址。
2. 保留商业版 `app_` 表名、`APP_TRUST_PROXY`、`SECRET_KEY` 和数据库端口；无需转换成 me 的命名。
3. 首次数据库连接自动补齐 `app_admin.bio/website`、`app_link.email`、`app_diary` 和 `app_live2d_model`。升级只增加字段和表；成功后记录版本，重复请求不会重复修改结构。账号需有建表/补列权限，失败会写入错误日志并在后续请求重试。
4. 后台新增「日记管理」「看板娘」。AI 对话需配置并启用 AI Provider；SMTP 通知沿用现有邮件设置。可在看板娘页面关闭或调整移动端显示。
5. 静态资源和页面缓存随 2.6.1 版本更新。Nginx 部署可参考根目录和 `docs/` 中同步的 `nginx.example.conf`，按现站域名、目录和 PHP-FPM socket 调整。

全新安装仍访问 `/setup/`，完成后删除服务器上的 `setup/`。安装向导继续支持旧 `lm_` 备份转成 `app_`。

## 备份兼容

新备份对敏感 setting 值使用占位符。导回当前站点时先保存现站密钥，即使 SQL 重建设置表也会补回；未脱敏的旧备份仍按原值恢复。迁移到全新站点后，需要在后台重新填写被脱敏的 SMTP/API 等凭据。SQL 体积上限保留商业版 200MB。

## 本地验证

```text
php tests/extreme-test.php
php tests/live2d-chat-text.php
php tests/link-notifications.php
php tests/commercial-compatibility.php
php -d extension=zip tests/backup-schema.php
```

本地结果：80 项极端测试、6 项聊天文本测试、43 项友链通知测试、35 项商业兼容测试及备份/结构升级回归全部通过；106 个 PHP 与 33 个 JavaScript 文件语法通过；21 个页面实际 PHP 渲染无警告，13 个页面通过 Edge 浏览器检查，手机导航、友链/镜像搜索和工具 AJAX 均正常。

回归使用数据库替身或本地测试服务，不连接生产数据库；浏览器检查阻断外网。真实数据库、OAuth、SMTP、AI/GitHub 服务需在部署环境使用站点配置联调。
