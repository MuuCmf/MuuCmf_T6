# 更新日志

## 2.2.8.202601123_release

> 更新范围：2.2.7.202601118_release → 2.2.8.202601123_release（2026-11-18 ~ 2026-11-23）
> 本版本以后台行为审计与封禁体系、平台限流与同源校验组件、支付 / 下单安全修复、菜单 hide 修正与文章模块菜单重整为主。

1.【新增】新增行为管理后台：行为规则、行为限制、行为日志（支持筛选、详情、删除、清空与导出）
2.【新增】新增后台写操作审计中间件，写操作统一记入行为日志
3.【新增】新增封 IP 处罚与全局 `CheckBanIp` 拦截中间件
4.【新增】新增行为管理封禁表与归档表
5.【新增】新增行为日志归档命令
6.【新增】新增限流 `Throttle` / `RateLimiter` 与同源校验 `OriginGuard`（默认 dry-run / 关闭）
7.【新增】新增接口身份参数生成（签名或 `auth_code`）
8.【新增】新增「应用 → 云端 → 域名授权」菜单与操作权限
9.【优化】云端授权校验增加强制验签复核，手动校验支持 `force=1`
10.【优化】控制台统计改为聚合查询并增加缓存
11.【优化】Module 调用跳过云端来源纠正，安装态改为直查 `is_setup`
12.【优化】会员信息接口返回 `permissions` 按钮权限列表
13.【优化】后台按钮权限项统一 `hide=1`，不再作为页面菜单下发
14.【优化】文章模块后台菜单重整，新增「文章审核」权限
15.【优化】文章列表不再返回正文，评论列表支持 `rows` 分页
16.【优化】文章分类删除前校验子分类
17.【优化】注册行为限制改为按 IP 统计并重新启用
18.【优化】MCP Server 表单 JSON 字段兼容数组与字符串
19.【优化】移除入口文件升级维护页拦截，升级期间不再返回 503
20.【修复】修复支付渠道未实现时静默成功、回调失败仍回 SUCCESS 的问题
21.【修复】修复跨应用下单漏洞，`app` / `order_info_type` 增加格式校验
22.【修复】修复免费订单 `step()` 金额单位错误，积分订单单价不再换算
23.【修复】「已购买」判定排除已取消 / 已删除订单
24.【修复】修复行为限制处罚不生效、`action_list` 数据污染、初始 `title` / `name` 颠倒及日志模板注入
25.【修复】修复权限 `condition` 条件被忽略、角色组状态跳转 `HTTP_REFERER`

> 升级说明：需执行 `data/upgrade.sql` 第 14 节起本轮追加的全部段落，包含：菜单 `hide` 修正（按钮权限项置 1，可重复执行）、`muucmf_action_log` 补充 `create_time_ix` / `status_create_time_ix` 索引、新增 `admin_operation` 行为定义与 `muucmf_action_log_archive` 归档表、`muucmf_action_limit` 历史数据修复（`action_list` 文案转行为名、`punish` 中文转英文键、初始 `title` / `name` 颠倒）、行为管理 11 个菜单与权限节点、`muucmf_action_ban_ip` 封禁表、「域名授权」菜单及子权限，以及 articles 模块菜单整体替换。上述语句均可重复执行；其中 articles 段落会先 `DELETE FROM muucmf_menu WHERE module='articles'` 再重建，若曾自定义过文章菜单或角色授权，请先备份 `muucmf_menu` 及相关权限表。**执行前请备份 `muucmf_action_limit` 与 `muucmf_menu`**。全新安装库已同步（`data/install.sql`）。本版本无新增定时任务，但后台写操作审计会持续写入 `muucmf_action_log`，建议在计划任务中增加每日 `php think action:archive`（归档表需先由上述 SQL 创建），否则日志表会持续膨胀。新增 `config/throttle.php`：默认 `THROTTLE_DRY_RUN=true`（只记录不拦截）、`ORIGIN_GUARD_ENABLED=false`，确认与业务一致后再开启；多节点部署计数需设置 `THROTTLE_STORE=redis`，反向代理改写 Host 时需配置 `THROTTLE_TRUSTED_PROXIES`。`config/cloud.php` 已精简为 `api` / `frame`，原 `record_download`、`auth_observe`、`grace_hours`、`sig_window`、`secret_rotate_days` 已下沉到 cloud 模块 `app/cloud/config/policy.php`，`.env` 中对应项不再被框架读取（`CLOUD_FRAME` 仍有效）。支付回调处理失败现在会抛异常让渠道重试，升级后请关注日志中的「支付回调业务处理未成功」；调用通用下单接口的第三方模块必须传纯字母、数字、下划线的 `app` / `order_info_type`，否则返回「应用标识不合法」；已移除无调用的 `ScoreType::setUserScore()` / `getAllScore()`，外部模块如直接调用需改为自行更新 `member` 积分字段并写入积分日志。后台静态资源已重建，升级后需强刷浏览器 / 清 CDN 缓存。执行后刷新缓存（`php think clear`）。版本号更新为 `2.2.8.202601123_release`。

## 2.2.7.202601118_release

> 更新范围：2.2.6.202601115_release → 2.2.7.202601118_release（2026-11-15 ~ 2026-11-18）
> 本版本以域名授权激活与云端签名、云端应用来源统一判定、运行时授权门禁、升级链路安全加固与后台资源重建为主。

1.【新增】新增 `/admin/license` 域名授权激活与状态校验
2.【新增】新增授权码自动获取，验证文件用完即删
3.【新增】新增 `CloudSignature` 域名签名，兼容未激活旧通道
4.【新增】新增 `CloudAppSource` 统一云端应用来源判定
5.【新增】云端商业应用未授权或失效时拦截访问，到期仅拦截安装升级
6.【新增】应用安装 / 升级记录上报云端
7.【新增】新增 `UpgradeIgnore` 统一框架包忽略名单
8.【优化】框架标识改为 `cloud.frame` 配置，不再写死 `t6`
9.【优化】新增云端协同配置，授权缓存按激活指纹隔离
10.【优化】模块刷新支持 `auth_code` 与签名双通道，失败不再静默
11.【优化】升级期间前台返回 503，僵死锁 30 分钟自动释放
12.【优化】升级完成写队列重启信号并清理云端缓存
13.【修复】修复 PHP 8 下正常版本号被误判为位数过大
14.【修复】升级改用云端目标版本，强化 MD5 / SSL / 路径校验
15.【修复】修复空菜单分组导致的未初始化变量错误
16.【构建】重建后台静态资源

> 升级说明：本次 `data/upgrade.sql` / `data/install.sql` 无新增段落，无需执行 SQL，也无新增菜单、权限节点与定时任务。升级前请确认 `data/`、`public/` 可写：授权密钥写入 `data/license/domain.secret`（0640），断网宽限状态写入 `data/cloud_auth_state.json`，自动获取授权码会在 `public/` 短暂创建验证文件；多节点部署需将授权状态文件放到共享卷（或改用 Redis），否则各节点宽限计数不一致。升级后访问 `/admin/license` 完成激活（自助授权码 / 导入 64 位十六进制密钥 / 自动获取授权码），`check` 可校验云端是否仍接受当前密钥；未激活的云端商业应用将跳转授权页，框架内置应用不受影响。自动获取授权码要求云端可回连本站，内网 / 断网站点请手动粘贴授权码。后台静态资源已重建，升级后需强刷浏览器 / 清 CDN 缓存。升级完成会写入队列重启信号，若常驻队列未自动重载请执行 `php think queue:restart`；无新增定时任务，无需 `crontab restart`。请在 `.env` 中设置 `CLOUD_FRAME=t8`（仅 t8 站点；默认 t6），其余新增配置一般保持默认。执行后刷新缓存（`php think clear`）。版本号更新为 `2.2.7.202601118_release`。

## 2.2.6.202601115_release

> 更新范围：2.2.5.202601112_release → 2.2.6.202601115_release（2026-11-12 ~ 2026-11-15）
> 本版本以用户关注体系合并（创作者关注与用户关注统一到 `follow` 表）、投稿能力框架、消息中心「全部消息」筛选与升级执行修复为主。

1.【新增】新增用户关注接口：关注 / 取消、是否关注、列表与计数
2.【新增】新增 `UserFollow` 逻辑层，关注互切并校验目标账号
3.【重构】关注关系合并至 `muucmf_follow`
4.【优化】创作者关注统一走新关注逻辑，关注对象为作者绑定用户
5.【优化】关注 / 粉丝列表兼容新旧数据
6.【新增】新增投稿能力框架：Provider 契约、默认实现与注册解析器
7.【新增】articles 投稿 Provider 声明工作台路由与「文章管理」菜单
8.【优化】投稿准入改为「模块已安装 + 平台支持应用」双门校验
9.【优化】售后回滚新增创作者分佣冲正，幂等且异常仅记日志
10.【修复】用户中心消息列表新增「全部消息」筛选与未读汇总
11.【修复】升级执行跳过空 SQL，修复 PHP 8 下异常捕获
12.【修复】单图上传转义图片路径

> 升级说明：需执行 `data/upgrade.sql` 末尾新增部分（关注数据迁移，接第 13 节）：为 `muucmf_follow` 补齐 `shopid` / `author_id` / `status` / `update_time` 列，按 `shopid + who_follow + follow_who` 去重后加唯一键 `uk_shop_who_follow` 与 `idx_shop_author_who`、`idx_shop_follow_who_status` 两个索引，再将 `muucmf_author_follow` 中 `status=1` 的记录关联 `muucmf_author.uid` 迁入新表（重复关注按 `ON DUPLICATE KEY UPDATE` 合并）。**执行前务必备份 `muucmf_follow` 与 `muucmf_author_follow`**；`muucmf_author_follow` 迁移后保留作备份，确认无误后再手工 DROP。存量 `muucmf_follow` 行的 `shopid` 默认为 0，按店铺查询的历史数据需按实际店铺回填 `shopid` 才会展示；未绑定用户的作者（`muucmf_author.uid=0`）不参与迁移。全新安装的库已不含 `muucmf_author_follow`（`data/install.sql` 已移除该表），迁移语句仅适用于存量库，表不存在时报错可跳过。投稿能力按约定路径 `app/{app}/service/contribution/Provider.php` 自动发现，无需登记，未迁移的应用走空实现。本版本无新增菜单、权限节点与定时任务，无静态资源重建，无需重启队列与定时任务。执行后刷新缓存（`php think clear`）。版本号更新为 `2.2.6.202601115_release`。

## 2.2.5.202601112_release

> 更新范围：2.2.4.202601111_release → 2.2.5.202601112_release（2026-11-11 ~ 2026-11-12）
> 本版本以私有读写 Bucket 音视频播放签名、售后进度与会员卡开通通知、对象存储域名归一化为主。

1.【新增】OSS / COS 新增「私有读写播放签名」配置（`OSS_ALIYUN_PRIVATE` / `COS_TENCENT_PRIVATE`），默认公共读
2.【新增】新增 `get_attachment_play_src()`，私有 Bucket 播放地址返回 2 小时时效签名
3.【新增】新增 `signPlayUrl()` 生成 GET 签名，配置缺失时回退公开地址
4.【新增】新增售后进度与新售后申请通知
5.【新增】新增会员卡开通 / 续费通知
6.【新增】消息中心新增售后、拼团、会员卡等 5 个系统模板
7.【优化】对象存储域名自动补协议、去尾部斜杠，修复附件 404
8.【优化】修正附件缩略图 / 裁剪的驱动判断
9.【修复】修复腾讯云点播防盗链签名，兼容带 query 与自定义域名
10.【修复】通知失败仅记录日志，不影响主流程

> 升级说明：需执行 `data/upgrade.sql` 第 13 节，补齐 `OSS_ALIYUN_PRIVATE` / `COS_TENCENT_PRIVATE` 两个扩展配置（按 `name` 幂等写入、不覆盖已改值，默认 0 表示公共读）。**Bucket 为私有读写时须到后台「扩展配置」把对应项改为 1**，否则播放器仍拿公开直链会 403；本次仅播放链路支持签名，图片 / 缩略图仍走公开地址，私有 Bucket 下的图片访问需另行处理。以上配置需刷新缓存后生效。消息中心新增模板按店铺首次访问 / 发送时自动补齐（幂等，不覆盖后台已自定义内容），无需手工导入。本版本无新增菜单、权限节点与定时任务，无静态资源重建，无需重启队列或定时任务。执行后刷新缓存（`php think clear`）。版本号更新为 `2.2.5.202601112_release`。
