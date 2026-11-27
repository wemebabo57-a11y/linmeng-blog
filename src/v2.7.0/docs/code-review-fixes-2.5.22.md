# 2.5.22 代码审查修复记录

日期：2026-11-10。修复已保存于本地工作目录，未连接生产数据库或部署到服务器。

## 修复内容

- `profile.php`：区分密码状态未知和明确未设置密码。查询失败、账号缺失或查询结果异常时拒绝改密；真正无密码的账号仍可设置密码，已有密码的账号仍须验证当前密码。
- `includes/Backup.php`：仅导入 Markdown 时，在首次覆盖源文件前创建还原前快照。已有数据库快照直接复用；快照失败时中止恢复，快照完成后才获取恢复用的独占锁。
- `assets/js/main.js`：PV 去重键包含各页面的有效查询参数，区分文章、标签、分类和分页；忽略跟踪参数，并归一化等价 URL。
- `includes/AiProvider.php`：统一 Gemini 基础地址和完整动作地址的处理，按普通或流式请求转换端点，保留其他查询参数和密钥，正确设置 `alt=sse`。
- `admin/link-apply.php`：只在批准、驳回时检查待处理状态，允许删除已通过和已拒绝的申请，同时继续阻止重复审核。
- `includes/config.php`：版本号更新为 `2.5.22`，刷新静态资源与页面缓存。

## 验证

- 全部 28 个 PHP、3 个 JavaScript 回归测试脚本通过。
- 全部 130 个 PHP、36 个 JavaScript 文件语法检查通过。
- 启用本机 ZIP 扩展后，真实 ZIP 快照回归 45 项、导入快照回归 95 项通过。
- 测试使用临时目录、数据库替身、模拟 AI 传输或本机 HTTP/SMTP 服务；未访问生产服务。

新增回归：

```text
php tests/profile-password.php
php tests/backup-import-snapshot.php
php tests/gemini-endpoints.php
node tests/pv-reporting.js
```

另扩展 `tests/link-notifications.php`，验证三种状态下的申请删除、禁止重复审核，以及删除申请不会删除现有友链或发送通知。

未验证真实 AI 上游、生产数据库和线上浏览器的端到端行为。
