<?php

/**
 * 租户端授权快照配置
 *
 * 只放公钥，绝不能放云端私钥。
 * 公钥直接写在 public_keys 内，本文件随版本包发布、可被升级覆盖，不依赖 .env。
 * 未配置公钥时快照无法验签，observe 模式仍保持当前可用性，enforce 模式会拒绝。
 */
return [
    'snapshot' => [
        // off：完全不使用快照；observe：有快照则用，缺失时放行；enforce：缺失或验签失败即拒绝
        'mode' => (string) env('license.snapshot_mode', 'observe'),

        // 快照刷新间隔（秒）
        'refresh_ttl' => (int) env('license.snapshot_refresh_ttl', 86400),

        // 快照最大年龄（秒），0 表示不限制；开启后拒绝过旧快照，防止长期回放
        // 例：604800 = 7 天。默认关闭，避免长期离线站点被硬切断
        'max_age' => (int) env('license.snapshot_max_age', 0),

        // 快照存储路径，非 docroot
        'path' => root_path() . 'data/license/entitlement.snapshot',

        // 已接受快照签发时间的记录文件（单调校验，防单文件回滚）
        'seen_path' => root_path() . 'data/license/entitlement.seen',
    ],

    // kid => PEM 公钥；轮换期可保留多把
    // 直接写在下方数组：本文件随版本包发布，升级即可覆盖，不依赖 .env
    'public_keys' => [
        'rsa-2026-01' => <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEA6bkydLXtV1bBeIAgM3y7
LzaIa/XCdfbv1CCEVqhBPflK/TKiVT0yu9Wo70EotbZnH5xdEf6rUEQ6QuF9Qayx
84Ftl57WDmT1inNdi8v5fwQvA4njfeHcvvSPwU0/hWiDcc7dblHnp24JUJGAZ9z1
mc0VgJMtxE2U5QHR08hU5lO9ybOOaAiR4u7daW8qWf5BPYJuL9HoVub9RidlFzxf
kmV0MB9Dn5IvjbHntV4IrcCXcCkD8p/FKiHZ0t4AEajd9z4LgRet6N4U3zY+F8L/
pkQPWhU7jD/KRAT4HiFbAmMzvYCXbV3MJ3zxa8nClAlmGq30U/VnTA3ktyTOeK+3
lWUuOWN/8BvGVGq7j1gbQTXTFhSU7xZlGu+Wxh7FrvGu6Nc2qHUgvf/ucAZ5efnV
cXXxwyGLGcRpHDfi1R/wtv6Nh9eMPqKZWidie9qyu0w6TNAhQoQv7WQFAT6toZbm
YLgIzDSKhMMP/BAJ3kDcz9a1lQPVAORIASfFruO4G6ELAgMBAAE=
-----END PUBLIC KEY-----
PEM,
    ],
];
