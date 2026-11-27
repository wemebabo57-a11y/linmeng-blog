# v2.7.0 发行说明

## 概述

v2.7.0 在 v2.5.9 的基础上整合上游 2.5.17–2.5.25 的全部功能与修复，保留安装向导、ZIP 恢复、软件镜像、在线工具、蓝奏云解析、音乐播放器和自动备份等既有能力。

## 新增功能

- 代理控制台：`agent-console.php`、`api/agent.php`、`includes/Agent.php` 与后台代理管理，支持令牌、权限、心跳和运行报告。
- 友链健康检查：`includes/LinkHealth.php`、`api/link-health.php` 与后台面板。
- LINUX DO OAuth 登录与账号绑定。
- 评论 Markdown、表格、代码高亮与安全渲染。
- 登录验证码、PV 上报、错误处理、文章存储锁和页面缓存改进。

## 数据库变更

新增 `app_agent`、`app_agent_log`、`app_agent_report`、`app_link_health` 四张表；`app_admin` 增加 `linuxdo_id`、`linuxdo_username`，`app_comment` 增加 `city`、`browser`，`app_link_apply` 增加 `site_avatar`。

`setup/schema.sql` 已包含上述结构；覆盖升级时由 `includes/SchemaUpgrade.php` 自动补齐，重复执行安全。

## 升级步骤

1. 备份数据库、`.env`、`includes/config_installed.php`、`includes/articles/` 与 `assets/uploads/`。
2. 覆盖上传新版本文件，保留运行配置、上传内容与自定义 Live2D 模型。
3. 访问任意页面触发增量升级；确认站点正常后删除 `setup/`。

## 兼容性

- 旧备份中的 `lm_` 表前缀会在安装向导恢复时转换为 `app_`。
- 文章正文引用同时兼容 `app-markdown` 与旧的 `lm-markdown` 标记。
- 代理令牌前缀为 `appagent_`，旧令牌需要重新签发。

## 验证

- 全部 PHP 文件通过 `php -l`。
- 合并后的测试套件通过；`tests/agent-api-case.php` 是子进程夹具，需由 `tests/agent-api.php` 设置环境变量后执行。
