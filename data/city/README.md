# 地区字典（4 位行政区划码 ↔ 省名 / 城市名）

框架级通用数据，**不止 activity 用**：同城活动、门店服务范围、可预约城市等所有需要
"城市码 ↔ 名称"互查的地方都应读这一份，保证各模块与前端地区树的编码完全一致。

## 文件

| 文件 | 说明 |
|---|---|
| `city.php` | 4 位行政区划码 → `province` / `city` / `name` / `group`，另含 `alias`（归一名称 → 码）。约 79 KiB，覆盖省级 34 / 城市 367 / 反查别名 1054 |

## 读取入口

```php
use app\common\service\RegionDict;

RegionDict::name('1303');              // 秦皇岛市（分组节点返回省名）
RegionDict::get('1303');               // ['province'=>'河北省','city'=>'秦皇岛市','name'=>'秦皇岛市','group'=>0]
RegionDict::codeOf('秦皇岛', '河北省'); // 1303
RegionDict::has('1303');               // true
RegionDict::isGroup('1101');           // true（直辖市的下级"市辖区"是分组节点）
RegionDict::meta();                    // version / count / alias / path，后台展示或排障用
```

activity 侧的 `app\activity\service\CityDict` 继承 `RegionDict`，额外提供 IP 地域串解析
（`resolve()`，针对 ip2region 的 5 段格式）。**IP/文本判城请走 `resolve()`，不要直接
`codeOf()`**：`codeOf('阿里')` 会命中阿里地区 `5425`，那是别名层的正常行为，语境判断在
`resolve()` 里做。

## 生成与更新

```bash
cd admin_front_end
node scripts/gen-region-city-dict.cjs
```

数据源是前端地区树 `admin_front_end/src/shared/data/region/{province,city}.ts`，
**不要手改 `city.php`**。地区树升级（行政区划调整）后重跑脚本即可，前端 `shared/utils/city.ts`
与后端会自动对齐。

## 为什么不放模块目录

城市编码是跨模块的基础数据。放 `app/activity/data/` 会有两个问题：activity 模块整目录升级时
文件被带走；其它模块要么复制一份、要么跨模块引用 activity，久而久之口径跑偏。
系统级 `data/` 的定位是"运行时数据资产"，与 `data/ip2region/`、`extend/ssl/cacert.pem`
同一口径，随代码分发、可入库。

`RegionDict::path()` 仍保留对旧位置 `app/activity/data/city.php` 的回退，仅用于老部署过渡；
新环境只有 `data/city/city.php`。