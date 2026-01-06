# WP Cloudflare Smart Auto Purge

**Cloudflare Smart Auto Purge** 是一款为 WordPress 深度定制的 Cloudflare 缓存自动化管理插件。它解决了传统清理插件在高并发或多层级页面下清理不彻底、响应慢的问题。

## ✨ 核心特性

* **⚡ 闪电模式 (Fire & Forget):** 采用非阻塞请求技术，PHP 不等待 Cloudflare API 返回结果即刻完成任务，消除后台发布文章时的卡顿感。
* **🔒 智能防抖锁:** 5秒内针对同一组 URL 的重复请求将被合并，有效防止短时间内多次保存导致的 API 调用超限。
* **🧩 智能联动清理:**
* **发布/更新文章:** 自动清理该文章页、首页及前 N 页分页。
* **分类与标签:** 自动识别并清理关联的分类法归档页面。
* **评论联动:** 评论通过审核时，即时刷新对应文章页面缓存。


* **📊 分批处理:** 严格遵循 Cloudflare API 限制，每批次精准清理 30 条 URL。
* **🛠 灵活配置:** 支持自定义清理分页深度、附加查询参数（针对 WebP 等多版本缓存）。

## 🚀 安装指南

1. 下载本项目代码，将文件夹上传至 WordPress 的 `/wp-content/plugins/` 目录。
2. 在 WordPress 后台激活 **Cloudflare Smart Auto Purge**。
3. 进入 **设置 -> Cloudflare 缓存** 进行配置：
* 输入您的 **Zone ID**。
* 输入您的 **Cloudflare API Token** (需具备 `Zone.Cache Purge` 权限)。

## ⚠️ Cloudflare 缓存规则配置参考

👉 https://huilang.me/wp-cloudflare-smart-auto-purge/


## 📸 插件界面预览

| 配置界面 | 手动清理 |
| --- | --- |
| 提供详细的 API 配置指导，新手也能快速上手。 | 支持每行一个 URL 手动快速清理指定路径。 |

## 🛠 技术实现细节

本项目代码逻辑清晰，采用面向对象编程（OOP）设计：

* `CF_Purge_Service`: 底层 API 通信类。
* `CF_URL_Generator`: 复杂的 URL 生成逻辑，支持多级分页与关联分类。
* `CF_Smart_Purge`: 核心控制器，负责挂载 WordPress Hook 与并发控制。

## 📄 开源协议

本项目基于 [MIT](https://www.google.com/search?q=LICENSE) 协议开源。
