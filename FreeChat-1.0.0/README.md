# FreeChat 1.0.0

FreeChat 是一个适合 Windows + Nginx + PHP 的轻量私有聊天站点。它使用原生 PHP、SQLite 和移动优先的前端，不依赖 Composer，项目目录可以整体移动。

## 已包含功能

- 用户注册、登录和退出
- 按用户名搜索用户、发送好友申请、同意或拒绝申请
- 好友之间发送文本、图片和常见文件
- 图片预览，手机端可直接选择相册图片或文件
- WeChatExpotter 导出数据导入
- 导入前扫描会话，可只选一个联系人
- 可设置开始日期和结束日期
- 历史图片、视频、语音默认只保存相对引用，不复制原始媒体。取消勾选后不保存历史媒体引用
- 导入联系人可以直接作为独立历史会话，也可以迁移到已经添加的平台好友会话
- 历史记录和实时消息分页读取，导入按天、按事务写入，避免一次性加载全部消息

## 服务器要求

- PHP 8.1 或更新版本
- PHP 扩展 `pdo_sqlite`、`sqlite3`、`fileinfo`
- `ZipArchive` 可选。启用后可以上传 ZIP 导出包。大于 PHP 上传限制或很大的导出数据建议直接复制目录
- Nginx 能执行 PHP，PHP 进程对 `storage/` 有读写权限

项目没有写死任何本机绝对路径。首次访问会自动创建 `storage/freechat.sqlite`、`storage/imports/` 和 `storage/uploads/`。

## 部署

1. 将 `FreeChat-1.0.0` 整个文件夹复制到站点目录。
2. 确认 PHP-FPM 或 PHP-CGI 的工作用户可以写入 `storage/`。
3. Nginx 将 `index.php` 作为入口，示例配置见 `nginx.conf.example`。
4. 打开站点，注册账号即可使用。

示例 Nginx 片段中的 `root` 只是示例占位符，请替换成服务器上的站点目录。应用代码本身不会依赖这个路径。

## 导入 WeChatExpotter

整包 `many-2` 约 33GB，不建议通过浏览器上传。推荐以下方式

1. 在服务器上将导出目录复制到 `storage/imports/many-2/`。
2. 登录后点击“导入聊天记录”，填写 `many-2`，点击“扫描可用会话”。
3. 选择一个联系人，或保留“全部会话”。可填写起止日期，例如只导入 `2025-01-01` 到 `2025-12-31`。
4. 媒体引用默认开启。取消勾选后，历史消息仍会导入，但不会保存图片、视频、语音和文件的引用。
5. 开始导入。页面会按日期读取 `days/*.js`，只解析 JSON 数据，不执行导出文件里的 JavaScript，也不会把原始 HTML 直接插入页面。

只想导入一个联系人时，建议先扫描并选择该联系人。导入后联系人会出现在“已导入联系人”区域。点击“迁移”可以把历史记录绑定到一个已经添加的好友会话。

## 上传限制

实时聊天附件单个最多 50MB。ZIP 导入上传最多 512MB，仍受 PHP 的 `upload_max_filesize` 和 `post_max_size` 影响。大文件、整包数据和长期历史数据建议使用服务器相对目录导入。

## 安全建议

- 不要把 `storage/freechat.sqlite`、导入目录或上传目录提交到 Git。
- 生产环境启用 HTTPS。
- 按 `nginx.conf.example` 拒绝在 `storage/` 下执行 PHP、PHTML 和 PHAR 文件。
- 如果站点使用现有 Nginx 规则，请确保 `storage/` 不被当作 PHP 脚本目录。

## 目录说明

```text
FreeChat-1.0.0/
  index.php              页面入口和 API 路由
  api.php                JSON API、导入器、附件处理
  bootstrap.php          SQLite 初始化和安全辅助函数
  assets/                移动优先界面
  storage/imports/       放置服务器上的导出目录
  storage/uploads/       实时聊天附件
  nginx.conf.example     Nginx 参考配置
```
