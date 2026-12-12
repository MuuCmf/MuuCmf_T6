# ip2region 离线 IP 库（activity 同城活动 · PC 端判城）

本目录存放 activity 模块 PC 端"按 IP 判断城市"所用的 ip2region 离线库文件。

## 文件

| 文件 | 说明 |
|---|---|
| `ip2region_v4.xdb` | IPv4 库，约 10.6 MiB（11,123,858 字节，数据生成时间 2026-11-24，结构版本 3） |

## 来源与许可

- 仓库：<https://github.com/lionsoul2014/ip2region>（Apache-2.0）
- 下载：`https://raw.githubusercontent.com/lionsoul2014/ip2region/master/data/ip2region_v4.xdb`
- PHP 绑定：官方 `binding/php/xdb/Searcher.class.php`，已内置到
  `php_server/app/activity/service/ip2region/Searcher.class.php`（单文件、无 composer 依赖）

## 为什么不提交进仓库

xdb 是 10 MiB 级二进制，随发布包分发即可；进 git 会让仓库体积按季度膨胀。
部署时把本文件放到 `php_server/data/ip2region/ip2region_v4.xdb`，`IpCity` 只认这个路径。

## 更新节奏

约定**每季度替换一次**。替换后：

1. 覆盖 `ip2region_v4.xdb`；
2. 清 Redis 中 `activity_ipcity_*` 前缀的缓存键（缓存 TTL 7 天，不清也会自然过期）；
3. 抽查 3-5 个已知 IP，确认 `IpCity::lookup()` 返回的城市码没变。

库缺失或损坏时 `IpCity` 进程级熔断、只记一次日志，PC 列表照常出页（回退默认城市 → 全国）。

## 地域串格式（实测）

`国家|省份|城市|ISP|国家码`，例如：

```
中国|河北省|秦皇岛市|电信|CN
中国|浙江省|杭州市|阿里|CN
```

注意是 **5 段**，与部分文档里写的 6 段（含"区域"字段）不同；解析逻辑见
`activity/service/CityDict::resolve()`，不按下标取字段，而是"先认省、再认省后一位市"。