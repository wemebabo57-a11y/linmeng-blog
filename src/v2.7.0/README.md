# Blog System v2.7.0

基于 PHP 8 与 MySQL 的完整功能博客系统。本目录可直接部署：把里面的全部内容上传到网站根目录，然后访问 `/setup/` 安装。

## 功能

文章、分类、标签、评论（Markdown 与代码高亮）、留言板、友链与友链健康检查、说说、旅行、图库、服务状态、AI 总结、OAuth 登录（含 LINUX DO）、代理控制台、后台管理、数据备份与恢复、软件镜像、在线工具、蓝奏云解析与音乐播放器。

登录验证码、PV 上报、错误处理、文章存储锁和页面缓存用于提升稳定性。

## 环境要求

- PHP 8.0+，启用 `pdo_mysql`、`gd`、`curl`、`fileinfo`、`openssl`、`mbstring` 和 `zip`。
- MySQL 5.7+ 或 MariaDB 10.3+。
- 可写目录：`assets/uploads/`、`includes/articles/`、`includes/cache/`、`cache/`。

## 安装

1. 上传本目录全部内容到网站根目录。
2. 访问 `/setup/`，填写数据库、站点和管理员信息；可选导入旧站备份 ZIP，旧 `lm_` 表前缀会自动转换为 `app_`。
3. 安装完成后删除服务器上的 `setup/` 目录，访问 `/admin/` 登录。
4. 在后台「网站设置」中填写站点名称、域名、联系方式等资料。

站点身份、域名与密钥由部署者设置。不要提交 `.env` 与 `includes/config_installed.php`；配置模板见 `.env.example`。

## 升级

覆盖上传时保留 `.env`、`includes/config_installed.php`、`includes/articles/`、`assets/uploads/` 与自定义 Live2D 模型。首次请求会通过 `includes/SchemaUpgrade.php` 幂等补齐新表新字段；升级说明见 `docs/update-2.7.0.md`。

## 许可证

MIT，见本目录 `LICENSE`。
