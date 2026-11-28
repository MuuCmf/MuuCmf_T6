<?php

namespace app\common\service\logistics\Contract;

/**
 * 快递查询服务商契约
 *
 * 服务层只依赖该接口，新增快递服务商时实现此接口即可，
 * 不需要改动订单逻辑与缓存/限流代码。
 */
interface ExpressProviderInterface
{
    /**
     * 服务商标识，用于缓存键与日志
     */
    public function name(): string;

    /**
     * 账号维度的缓存/限流标识（避免明文商户ID进入缓存键）
     */
    public function accountKey(array $credentials): string;

    /**
     * 快递公司编码对应的名称
     */
    public function shipperName(string $shipperCode): string;

    /**
     * 快递公司编码是否可提交查询（格式校验；目录外编码由服务商判定）
     */
    public function supportsShipper(string $shipperCode): bool;

    /**
     * 查询物流轨迹
     *
     * @param array $credentials 账号配置：ebusiness_id/api_key/request_type/api_url
     * @param array $package     运单信息：shipper_code/logistic_code
     * @param array $context     业务上下文：shopid/order_no/phone
     * @return array{success:bool,state:mixed,traces:array,reason:string,error_type:string}
     */
    public function query(array $credentials, array $package, array $context = []): array;
}
