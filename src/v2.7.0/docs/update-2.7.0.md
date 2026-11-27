# 2.7.0 升级说明

## 版本来源

2.7.0 以商业版 2.6.1 为基线，与 `me` 版 2.5.25 做三方合并：保留商业版全部独有功能，同时吸收 2.5.17–2.5.25 的新功能与修复。

## 新增数据表

首次请求会自动创建，也可由 `includes/SchemaUpgrade.php` 幂等补齐：

- `app_agent`：代理账号、权限、令牌摘要与心跳。
- `app_agent_log`：代理执行日志。
- `app_agent_report`：代理运行报告。
- `app_link_health`：友链健康检查状态。

## 新增字段

- `app_admin.linuxdo_id`、`app_admin.linuxdo_username`（LINUX DO OAuth）。
- `app_comment.city`、`app_comment.browser`（评论来源信息）。
- `app_link_apply.site_avatar`（友链申请头像）。

`setup/schema.sql` 已同步全部新表新字段，新安装无需额外升级。

## 升级步骤

1. 备份数据库、`.env`、`includes/config_installed.php`、`includes/articles/` 与 `assets/uploads/`。
2. 覆盖上传 2.7.0 文件，保留上述运行文件与自定义 Live2D 模型。
3. 访问任意页面触发一次增量升级；确认站点正常后删除 `setup/`。
4. 如需友链健康检查，按后台「友链健康」页说明配置定时任务。
5. 如需代理功能，在后台「代理」页创建令牌并分配权限。

## 兼容性

- 表前缀统一为 `app_`；旧备份中的 `lm_` 前缀在安装向导恢复时会自动转换。
- 文章正文引用同时兼容新的 `app-markdown` 与旧的 `lm-markdown` 标记，历史文章可正常读取。
- 代理令牌前缀为 `appagent_`；旧 `lmagent_` 令牌需要重新签发。
