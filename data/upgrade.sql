
-- keywords 增加 ip 字段（幂等：重复执行不会因字段已存在而中断升级）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_keywords' AND COLUMN_NAME = 'ip');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_keywords` ADD COLUMN `ip` varchar(255) NOT NULL DEFAULT '''' COMMENT ''ip'' AFTER `recommend`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
UPDATE `muucmf_menu` SET `url` = 'admin/Action/list' WHERE `muucmf_menu`.`id` = '4B50BE30-7560-B98B-EA20-7EDBD8E18806';
UPDATE `muucmf_action` SET `rule` = '[{\"table\":\"member\",\"field\":\"1\",\"rule\":\"10\",\"cycle\":\"24\",\"max\":\"1\"}]' WHERE `muucmf_action`.`id` = 3;

UPDATE `muucmf_extend_config` SET `type` = 'select', `value` = 'v3',  `extra` = 'v2:企业付款到零钱v2\r\nv3:商家转账到零钱v3' WHERE `muucmf_extend_config`.`id` = 50;

DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = 'D8BE4559-1E66-2C78-E87B-A707E8C1CF7E';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = 'D225B61F-B50D-97F4-B331-7259015713FC';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = 'B2B58A3F-7DE2-FFC1-C8CC-92667421754E';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = 'B0798577-F1CB-669D-6DE8-BD04145FFDE9';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = 'A996C9AD-FF89-E8C9-55FB-2F682AC473EA';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = '522792D6-A201-8A8A-ADA2-BCFC57263904';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = '4B50BE30-7560-B98B-EA20-7EDBD8E18806';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = '3AEDD7F6-0783-715A-9DBB-8C1E8758D616';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = '113D646E-6D67-CF09-8C2C-4B10D57A6902';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = '0F3D6CB1-0C7E-4292-CF19-6E32FC9D2F8D';
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = '05929499-FF7F-7615-C021-EDECADD02115';

UPDATE `muucmf_menu` SET `pid` = '8F5C83E0-3753-C731-4EEF-5D004137B11D', `sort` = '50' WHERE `muucmf_menu`.`id` = 'AABA580B-E97E-69C3-BA9B-34694408DDBA';
UPDATE `muucmf_menu` SET `pid` = '8F5C83E0-3753-C731-4EEF-5D004137B11D', `sort` = '51' WHERE `muucmf_menu`.`id` = 'A53BEFBB-17F7-56CD-ADF9-3D6754061E70';

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_member' AND COLUMN_NAME = 'authentication');
SET @sql := IF(@col > 0,
  'ALTER TABLE `muucmf_member` DROP COLUMN `authentication`',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
DELETE FROM muucmf_menu WHERE `muucmf_menu`.`id` = 'C51CEC8C-4E4C-B606-F397-3C0D3ED8C0E0';

UPDATE `muucmf_menu` SET `url` = 'admin/menu/list' WHERE `muucmf_menu`.`id` = '6E7257F5-44DA-009D-548F-47B895DDC1CB';
UPDATE `muucmf_menu` SET `url` = 'admin/Module/list' WHERE `muucmf_menu`.`id` = '7BE5FA0B-7009-AB46-FE7B-A9364ACAF687';
UPDATE `muucmf_menu` SET `url` = 'admin/Module/list' WHERE `muucmf_menu`.`id` = '20216DCF-1138-09A3-346A-C92E08E33677';
UPDATE `muucmf_menu` SET `url` = 'admin/member/list' WHERE `muucmf_menu`.`id` = 'DA4333DF-D814-819B-D657-401FE5153AB4';
UPDATE `muucmf_menu` SET `url` = 'admin/member/list' WHERE `muucmf_menu`.`id` = 'D18841ED-C034-2E7A-D0B2-92D0AC647179';

UPDATE `muucmf_extend_config` SET `sort` = '5' WHERE `muucmf_extend_config`.`id` = 51;

INSERT IGNORE INTO `muucmf_extend_config` (`id`, `name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`) VALUES
(59, 'WX_PAY_PLATFORM_MODE', 'radio', '支付验证模式', 'weixinpay', 'cert:平台证书\npublic_key:微信支付公钥', '商户接收APIv3的请求应答、回调时验签使用，以下两种方式只能使用一种', 1779748605, 1779749269, 1, 'cert', 0),
(60, 'WX_PAY_PLATFORM_PUBLIC_KEY', 'file', '微信支付公钥', 'weixinpay', '', '微信支付公钥用于验证微信支付身份', 1779748780, 1779749421, 1, '', 8),
(61, 'WX_PAY_PLATFORM_PUBLIC_KEY_SERIAL', 'string', '微信支付公钥ID', 'weixinpay', '', '微信支付公钥模式下需填写', 1779749202, 1779749911, 1, '', 10);

UPDATE `muucmf_extend_config` SET `value` = 'public:公共配置项\r\naliyun_oss:阿里云OSS\r\ntencent_cos:腾讯云COS\r\naliyun_sms:阿里云短信\r\ntencent_sms:腾讯云短信\r\nweixinpay:微信支付\r\nalipay:支付宝支付\r\ntencent_vod:腾讯云点播\r\nstore:存储配置\r\nsms:短信配置\r\nvod:点播配置\r\npay:支付配置\r\nwithdraw:提现配置\r\nmuuagent:MuuAgent' WHERE `muucmf_extend_config`.`id` = 1;

INSERT IGNORE INTO `muucmf_extend_config` (`id`, `name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`) VALUES
(62, 'MUUAGENT_BASE_URL', 'string', '接口路径', 'muuagent', '', '接口路径', 1780744852, 1780744852, 1, '', 0),
(63, 'MUUAGENT_API_KEY', 'string', 'ApiKey', 'muuagent', '', '请输入应用ApiKey', 1780744943, 1780744943, 1, '', 0),
(64, 'MUUAGENT_APP_CODE', 'string', '应用标识', 'muuagent', '', '请输入应用唯一标识', 1780744974, 1780744974, 1, '', 0),
(65, 'MUUAGENT_CLIENT_ID', 'string', '客户端ID', 'muuagent', '', '请输入客户端ID', 1780745009, 1780745009, 1, '', 0),
(66, 'MUUAGENT_CLIENT_SECRET', 'string', '客户端secret', 'muuagent', '', '请输入客户端secret', 1780745053, 1780745053, 1, '', 0);

UPDATE `muucmf_extend_config` SET `remark` = '平台证书模式下需填写' WHERE `muucmf_extend_config`.`id` = 51;

-- APP 端微信支付必须使用开放平台移动应用 AppID，不能复用公众号 AppID
INSERT INTO `muucmf_extend_config`
  (`name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`)
SELECT
  'WX_APP_APPID', 'string', '微信开放平台移动应用AppID', 'weixinpay', '',
  'APP端微信支付使用，需与微信支付商户号绑定；不配置则APP无法发起微信支付',
  UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 1, '', 11
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_extend_config` WHERE `name` = 'WX_APP_APPID');

INSERT IGNORE INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('30DC271B-AFF8-467F-5A1D-B54B7D0C52A3', 'MuuAgent', '167253B8-B360-E5C8-3F94-F0502E971DAF', 10, 'admin/extend/muuagent', 0, 0, 'MuuAgent配置项', '第三方扩展', 0, 'microchip', 'admin');

SET @tbl := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_articles_category');
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_articles_category' AND COLUMN_NAME = 'description');
SET @sql := IF(@tbl > 0 AND @col = 0,
  'ALTER TABLE `muucmf_articles_category` ADD COLUMN `description` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''简短描述'' AFTER `title`',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `muucmf_config` (`id`, `name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`) VALUES
(10157, 'WEB_SITE_URL', 'string', '站点域名', 1, '', '用于需要绝对地址的场景，需含 http:// 或 https://，如 https://www.example.com（定时任务下无请求域名时使用）', 1759104000, 1759104000, 1, '', 0);

INSERT IGNORE INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('E1F2A3B4-C5D6-4E7F-8A9B-0C1D2E3F4A5B', 'Sitemap生成', 'A4650B98-DAD4-8194-030C-1B2AB4F35CBA', 64, 'admin/sitemap/index', 0, 0, '', 'PC管理', 0, 'sitemap', 'admin'),
('F2A3B4C5-D6E7-4F8A-9B0C-1D2E3F4A5B6C', '手动生成Sitemap', 'E1F2A3B4-C5D6-4E7F-8A9B-0C1D2E3F4A5B', 0, 'admin/sitemap/generate', 1, 0, '', '', 0, '', 'admin');

INSERT IGNORE INTO `muucmf_crontab` (`id`, `shopid`, `title`, `description`, `execute`, `cycle`, `day`, `hour`, `minute`, `status`, `create_time`, `update_time`) VALUES
(6, 0, 'Sitemap自动生成', '汇总框架核心页面与已安装应用页面生成 public/sitemap.xml，并同步 robots.txt 的 Sitemap 声明', 'app\\common\\crontab\\Sitemap', 'day', 0, 3, 30, 1, 1759104000, 1759104000);

-- 1. 提现管理分组更名为资金管理分组（分组由 group 字段决定）
UPDATE `muucmf_menu`
SET `group` = '资金管理'
WHERE `url` = 'admin/withdraw/list'
  AND `module` = 'admin'
  AND `group` = '提现管理';

-- 2. 新增"资金流水管理"菜单（运营顶级菜单 8F5C83E0-3753-C731-4EEF-5D004137B11D 下）
INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('8FBEC7E3-0F92-4558-91D1-5B9071BE2015', '资金流水', '8F5C83E0-3753-C731-4EEF-5D004137B11D', 13, 'admin/capitalflow/list', 0, 0, '', '资金管理', 0, 'exchange-alt', 'admin')
ON DUPLICATE KEY UPDATE
  `title` = VALUES(`title`),
  `pid` = VALUES(`pid`),
  `sort` = VALUES(`sort`),
  `url` = VALUES(`url`),
  `group` = VALUES(`group`),
  `icon` = VALUES(`icon`),
  `module` = VALUES(`module`);

-- 3. 新增订单优惠券相关字段（幂等：字段已存在时跳过）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'coupon_id');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `coupon_id` INT(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''优惠券模板ID'' AFTER `discount_fee`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'coupon_user_id');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `coupon_user_id` INT(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''用户优惠券记录ID'' AFTER `coupon_id`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'coupon_fee');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `coupon_fee` INT(11) NOT NULL DEFAULT ''0'' COMMENT ''优惠券优惠金额（分）'' AFTER `coupon_user_id`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'coupon_title');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `coupon_title` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''优惠券标题快照'' AFTER `coupon_fee`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'coupon_rule');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `coupon_rule` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''优惠券规则快照'' AFTER `coupon_title`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 拼团：拼团团实例ID，0非拼团（幂等：字段已存在时跳过）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'group_id');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `group_id` INT(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''拼团团实例ID，0非拼团'' AFTER `coupon_rule`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'groupbuy_id');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `groupbuy_id` INT(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''拼团活动ID，0非拼团'' AFTER `group_id`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'group_fee');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `group_fee` INT(11) NOT NULL DEFAULT ''0'' COMMENT ''拼团优惠金额（分）'' AFTER `groupbuy_id`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'group_title');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `group_title` VARCHAR(100) NOT NULL DEFAULT '''' COMMENT ''拼团活动标题快照'' AFTER `group_fee`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- 统一售后中心 P1：退款单、状态流转日志、订单退款汇总字段
-- 注意：执行后必须刷新数据库字段缓存（php think clear 或强制 getSchemaInfo），
--       否则 fields_cache 会过滤掉 orders 新增的 refund_fee/refund_status。
-- ============================================================
CREATE TABLE IF NOT EXISTS `muucmf_refund` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `refund_no` varchar(64) NOT NULL DEFAULT '' COMMENT '业务退款单号（幂等键）',
  `order_no` varchar(128) NOT NULL DEFAULT '' COMMENT '订单号',
  `order_id` int(11) NOT NULL DEFAULT '0' COMMENT '订单ID',
  `app` varchar(50) NOT NULL DEFAULT '' COMMENT '应用标识',
  `shopid` int(11) NOT NULL DEFAULT '0' COMMENT '站点ID',
  `uid` int(11) NOT NULL DEFAULT '0' COMMENT '用户ID',
  `type` tinyint(2) NOT NULL DEFAULT '1' COMMENT '1整单退 2部分退',
  `status` tinyint(2) NOT NULL DEFAULT '0' COMMENT '0待审核 1已同意 2已拒绝 3打款中 4已完成 5已关闭 6退货中',
  `order_fee` int(11) NOT NULL DEFAULT '0' COMMENT '订单实付金额',
  `refund_fee` int(11) NOT NULL DEFAULT '0' COMMENT '本次退款金额',
  `include_delivery_fee` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否全额退款含运费：0否 1是',
  `refund_to` tinyint(2) NOT NULL DEFAULT '0' COMMENT '0退余额 1原路退回 2线下退款 3退积分',
  `reason` varchar(255) NOT NULL DEFAULT '' COMMENT '退款原因/备注',
  `source` tinyint(2) NOT NULL DEFAULT '2' COMMENT '1用户申请 2后台手动 3自动退款',
  `out_refund_no` varchar(64) DEFAULT NULL COMMENT '渠道退款单号（原路退款）',
  `gateway_result` text COMMENT '渠道返回结果JSON',
  `return_company` varchar(64) NOT NULL DEFAULT '' COMMENT '退货物流公司',
  `return_no` varchar(64) NOT NULL DEFAULT '' COMMENT '退货物流单号',
  `return_time` int(11) NOT NULL DEFAULT '0' COMMENT '退货物流填写时间',
  `complete_time` int(11) NOT NULL DEFAULT '0' COMMENT '完成时间',
  `create_time` int(11) NOT NULL DEFAULT '0',
  `update_time` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_refund_no` (`refund_no`),
  KEY `idx_order_no` (`order_no`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='售后退款单';

CREATE TABLE IF NOT EXISTS `muucmf_refund_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `refund_no` varchar(64) NOT NULL DEFAULT '' COMMENT '业务退款单号',
  `order_no` varchar(128) NOT NULL DEFAULT '' COMMENT '订单号',
  `from_status` tinyint(2) NOT NULL DEFAULT '0' COMMENT '原状态',
  `to_status` tinyint(2) NOT NULL DEFAULT '0' COMMENT '新状态',
  `action` varchar(64) NOT NULL DEFAULT '' COMMENT '动作说明',
  `operator_type` tinyint(2) NOT NULL DEFAULT '0' COMMENT '0系统 1用户 2管理员',
  `operator_id` int(11) NOT NULL DEFAULT '0' COMMENT '操作人ID',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注/失败原因',
  `create_time` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_refund_no` (`refund_no`),
  KEY `idx_order_no` (`order_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='售后退款状态流转日志';

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'refund_fee');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `refund_fee` int(11) NOT NULL DEFAULT ''0'' COMMENT ''已退金额'' AFTER `refund_result`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND COLUMN_NAME = 'refund_status');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_orders` ADD COLUMN `refund_status` tinyint(2) NOT NULL DEFAULT ''0'' COMMENT ''退款状态 0未退 1部分退 2退款中 3已全退'' AFTER `refund_fee`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- 统一售后中心：退货物流回填字段（用户端售后详情/退货使用）
-- ============================================================
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_refund' AND COLUMN_NAME = 'return_company');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_refund` ADD COLUMN `return_company` varchar(64) NOT NULL DEFAULT '''' COMMENT ''退货物流公司'' AFTER `gateway_result`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_refund' AND COLUMN_NAME = 'return_no');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_refund` ADD COLUMN `return_no` varchar(64) NOT NULL DEFAULT '''' COMMENT ''退货物流单号'' AFTER `return_company`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_refund' AND COLUMN_NAME = 'return_time');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_refund` ADD COLUMN `return_time` int(11) NOT NULL DEFAULT ''0'' COMMENT ''退货物流填写时间'' AFTER `return_no`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- 售后单持久化「全额退款含运费」决策，避免对账重试时按默认口径重算
-- ============================================================
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_refund' AND COLUMN_NAME = 'include_delivery_fee');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_refund` ADD COLUMN `include_delivery_fee` tinyint(1) NOT NULL DEFAULT ''0'' COMMENT ''是否全额退款含运费：0否 1是'' AFTER `refund_fee`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- 售后单持久化「已收到退回商品」决策，避免原路退款异步到账/对账重试时
-- 按「货未退回」口径跳过库存回补
-- ============================================================
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_refund' AND COLUMN_NAME = 'goods_received');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_refund` ADD COLUMN `goods_received` tinyint(1) NOT NULL DEFAULT ''0'' COMMENT ''是否已收到买家退回商品：0否 1是'' AFTER `include_delivery_fee`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- 统一售后中心 P4/P5：用户申请售后、超时自动关闭（默认 12 小时）、打款滞留对账（30 分钟）、
-- 退货超时关闭（7 天），以及遗留订单只读巡检（dry-run 对账，不自动补建、不触发打款）
-- 说明：巡检只覆盖 id 升序单批 200 单；全量对账用 php think refund:reconcile 按 --after-id 续跑
-- ============================================================
INSERT INTO `muucmf_crontab` (`id`, `shopid`, `title`, `description`, `execute`, `cycle`, `day`, `hour`, `minute`, `status`, `create_time`, `update_time`) VALUES
(7, 0, '售后退款超时关闭、滞留对账与遗留巡检', '申请售后超过 12 小时未审核自动关闭退款单；打款滞留超过 30 分钟回置为已同意待重试；退货超时 7 天未收到商品自动关闭；遗留订单只读巡检（dry-run 对账 orders.refund 与 muucmf_refund，不一致只告警，不自动补建、不触发打款，补建需人工确认后执行 php think refund:reconcile --apply）', 'app\\common\\crontab\\Refund', 'hour-n', 1, 1, 1, 1, 1793880000, 1793880000)
ON DUPLICATE KEY UPDATE
  `title` = VALUES(`title`),
  `description` = VALUES(`description`),
  `execute` = VALUES(`execute`),
  `cycle` = VALUES(`cycle`),
  `status` = VALUES(`status`);


-- ========================================================
-- A4 统一消息推送中心（v1.4 首版范围）
-- 说明：本段所有结构变更为守卫式执行，重复升级不会产生致命错误
-- ========================================================

-- ---------- 1. 队列失败任务表（failed.type=database 前置） ----------
CREATE TABLE IF NOT EXISTS `muucmf_failed_jobs` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `connection` varchar(255) NOT NULL DEFAULT '' COMMENT '队列连接',
  `queue` varchar(100) NOT NULL DEFAULT '' COMMENT '队列名',
  `payload` longtext NULL COMMENT '原始任务载荷',
  `exception` longtext NULL COMMENT '异常堆栈',
  `fail_time` datetime DEFAULT NULL COMMENT '失败时间',
  PRIMARY KEY (`id`),
  KEY `idx_queue_time` (`queue`,`fail_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='队列失败任务表';

-- ---------- 2. 消息中心 6 张新表 ----------
CREATE TABLE IF NOT EXISTS `muucmf_message_template` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID，0为平台模板',
  `code` varchar(64) NOT NULL DEFAULT '' COMMENT '模板编码 app.scene',
  `app` varchar(32) NOT NULL DEFAULT 'common' COMMENT '归属应用',
  `scene` varchar(64) NOT NULL DEFAULT '' COMMENT '业务场景',
  `name` varchar(64) NOT NULL DEFAULT '' COMMENT '模板名称',
  `description` varchar(255) NOT NULL DEFAULT '' COMMENT '模板说明',
  `level` varchar(16) NOT NULL DEFAULT 'marketing' COMMENT 'transaction事务 marketing营销 security安全',
  `variables` text NULL COMMENT '变量声明JSON',
  `default_vars` text NULL COMMENT '默认变量JSON',
  `fallback` varchar(255) NOT NULL DEFAULT 'inbox' COMMENT '兜底渠道链JSON，系统强制追加inbox',
  `always_inbox` tinyint(2) NOT NULL DEFAULT '0' COMMENT '1站内信必发（链首额外发送）',
  `frequency_rule` text NULL COMMENT '频控规则JSON对象 max_times/window_hours',
  `is_system` tinyint(2) NOT NULL DEFAULT '0' COMMENT '1系统预置',
  `version` int(11) UNSIGNED NOT NULL DEFAULT '1' COMMENT '模板版本',
  `status` tinyint(2) NOT NULL DEFAULT '1' COMMENT '1启用 0停用',
  `sort` smallint(5) UNSIGNED NOT NULL DEFAULT '0' COMMENT '排序',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_code` (`shopid`,`code`),
  KEY `idx_shop_app_status` (`shopid`,`app`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='消息模板表';

CREATE TABLE IF NOT EXISTS `muucmf_message_template_channel` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `template_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '模板ID',
  `template_code` varchar(64) NOT NULL DEFAULT '' COMMENT '模板编码冗余',
  `channel` varchar(16) NOT NULL DEFAULT '' COMMENT 'inbox/email/sms（P1：wechat_oa/wechat_mp）',
  `title` varchar(255) NULL COMMENT '标题/主题；NULL=未配置',
  `content` text NULL COMMENT '正文内容，含{{变量}}；NULL=未配置',
  `extra` text NULL COMMENT '渠道扩展JSON：服务商模板ID/字段映射/跳转/签名等',
  `third_template_id` varchar(64) NOT NULL DEFAULT '' COMMENT '单服务商兼容模板ID',
  `var_map` text NULL COMMENT '渠道变量映射JSON',
  `status` tinyint(2) NOT NULL DEFAULT '1' COMMENT '1启用 0停用',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tpl_channel` (`template_id`,`channel`),
  KEY `idx_shop_code_channel` (`shopid`,`template_code`,`channel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='消息模板渠道内容表';

CREATE TABLE IF NOT EXISTS `muucmf_message_task` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `template_code` varchar(64) NOT NULL DEFAULT '' COMMENT '模板编码',
  `template_version` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '模板版本',
  `title` varchar(128) NOT NULL DEFAULT '' COMMENT '任务标题',
  `level` varchar(16) NOT NULL DEFAULT '' COMMENT '消息级别',
  `channels` varchar(128) NOT NULL DEFAULT '' COMMENT '渠道集合JSON',
  `target_type` varchar(16) NOT NULL DEFAULT 'uids' COMMENT 'uids/groups',
  `target_payload` mediumtext NULL COMMENT '目标定义JSON（可序列化，含批次游标）',
  `target_hash` char(32) NOT NULL DEFAULT '' COMMENT '目标摘要MD5',
  `user_total` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '目标用户数（去重）',
  `user_done` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '已处理用户数',
  `user_success` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '成功用户数',
  `user_failed` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '失败用户数',
  `user_blocked` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '策略拦截用户数',
  `record_total` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '渠道记录总数',
  `record_success` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '渠道记录成功数',
  `record_failed` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '渠道记录失败数',
  `record_blocked` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '渠道记录拦截数',
  `status` varchar(16) NOT NULL DEFAULT 'pending' COMMENT '任务状态',
  `send_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '计划发送时间，0立即',
  `start_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '开始时间',
  `finish_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '结束时间',
  `operator_uid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '操作人UID',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_shop_status` (`shopid`,`status`),
  KEY `idx_shop_code_time` (`shopid`,`template_code`,`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='消息发送任务表';

-- 存量库的 target_payload 仍是 TEXT（64KB），万级 uid 的批量任务会写入失败，升级为 MEDIUMTEXT
SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_task' AND COLUMN_NAME = 'target_payload' AND DATA_TYPE <> 'mediumtext');
SET @sql := IF(@exist > 0, 'ALTER TABLE `muucmf_message_task` MODIFY COLUMN `target_payload` MEDIUMTEXT NULL COMMENT "目标定义JSON（可序列化，含批次游标）"', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `muucmf_message_record` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `task_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '任务ID',
  `template_code` varchar(64) NOT NULL DEFAULT '' COMMENT '模板编码',
  `template_version` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '模板版本',
  `channel` varchar(16) NOT NULL DEFAULT '' COMMENT '渠道',
  `channel_index` tinyint(2) UNSIGNED NOT NULL DEFAULT '0' COMMENT '渠道链序号',
  `from_channel` varchar(16) NOT NULL DEFAULT '' COMMENT '由哪个渠道降级而来',
  `scheduled_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '顺延/定时发送时间',
  `uid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '接收用户UID',
  `inbox_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '站内信ID',
  `biz_key` varchar(64) NOT NULL DEFAULT '' COMMENT '业务幂等键',
  `title` varchar(255) NOT NULL DEFAULT '' COMMENT '渲染后标题',
  `content_digest` varchar(255) NOT NULL DEFAULT '' COMMENT '渲染内容摘要',
  `third_msg_id` varchar(128) NOT NULL DEFAULT '' COMMENT '第三方消息ID',
  `status` varchar(16) NOT NULL DEFAULT 'pending' COMMENT '记录状态',
  `block_reason` varchar(32) NOT NULL DEFAULT '' COMMENT '拦截/顺延原因',
  `delay_to` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '顺延目标时间',
  `error_code` varchar(64) NOT NULL DEFAULT '' COMMENT '错误码',
  `error_msg` varchar(500) NOT NULL DEFAULT '' COMMENT '错误信息',
  `attempts` tinyint(2) UNSIGNED NOT NULL DEFAULT '0' COMMENT '尝试次数',
  `is_test` tinyint(2) NOT NULL DEFAULT '0' COMMENT '是否测试发送',
  `send_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '发送时间',
  `receipt_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '回执时间',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_code_uid_biz_channel` (`shopid`,`template_code`,`uid`,`biz_key`,`channel`),
  KEY `idx_shop_task` (`shopid`,`task_id`),
  KEY `idx_shop_uid_time` (`shopid`,`uid`,`create_time`),
  KEY `idx_shop_status_time` (`shopid`,`status`,`create_time`),
  KEY `idx_status_scheduled` (`status`,`scheduled_time`),
  KEY `idx_shop_channel_time` (`shopid`,`channel`,`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='消息发送记录表';

CREATE TABLE IF NOT EXISTS `muucmf_message_subscription` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `uid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '用户UID',
  `template_code` varchar(64) NOT NULL DEFAULT '' COMMENT '模板编码，*表示整店',
  `app` varchar(32) NOT NULL DEFAULT '' COMMENT '应用',
  `channel` varchar(16) NOT NULL DEFAULT '' COMMENT '渠道，*表示全部',
  `subscribed` tinyint(2) NOT NULL DEFAULT '1' COMMENT '1订阅 0退订',
  `unsubscribe_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '退订时间',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_app_uid_code_channel` (`shopid`,`app`,`uid`,`template_code`,`channel`),
  KEY `idx_shop_uid` (`shopid`,`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户消息订阅偏好表';

CREATE TABLE IF NOT EXISTS `muucmf_message_suppression` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `uid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '用户UID',
  `type` varchar(16) NOT NULL DEFAULT 'manual' COMMENT 'manual/refund/complaint',
  `reason` varchar(255) NOT NULL DEFAULT '' COMMENT '原因',
  `operator_uid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '操作人',
  `status` tinyint(2) NOT NULL DEFAULT '1' COMMENT '1生效 0已解黑',
  `expire_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '失效时间，0永久',
  `release_uid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '解黑人UID',
  `release_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '解黑时间',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_uid` (`shopid`,`uid`),
  KEY `idx_shop_status_expire` (`shopid`,`status`,`expire_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='消息黑名单表';

-- ---------- 3. 老表改造：message_content 增加跳转/模板/变量 ----------
SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_content' AND COLUMN_NAME = 'link');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_content` ADD COLUMN `link` VARCHAR(500) NOT NULL DEFAULT "" COMMENT "跳转链接"', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_content' AND COLUMN_NAME = 'template_code');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_content` ADD COLUMN `template_code` VARCHAR(64) NOT NULL DEFAULT "" COMMENT "模板编码"', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_content' AND COLUMN_NAME = 'variables');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_content` ADD COLUMN `variables` TEXT NULL COMMENT "渲染变量JSON"', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------- 4. 老表改造：message_type 增加 code/sort 并回填 code ----------
SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_type' AND COLUMN_NAME = 'code');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_type` ADD COLUMN `code` VARCHAR(32) NOT NULL DEFAULT "" COMMENT "类型编码"', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_type' AND COLUMN_NAME = 'sort');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_type` ADD COLUMN `sort` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0 COMMENT "排序"', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 回填 code：每个店铺每类只保留一条，其余用 type_{id} 保证唯一
UPDATE `muucmf_message_type` t SET t.`code` = 'system'
WHERE t.`code` = '' AND t.`title` LIKE '%系统%'
AND t.`id` = (SELECT MIN(x.`id`) FROM (SELECT `id`,`shopid`,`title` FROM `muucmf_message_type` WHERE `code` = '' AND `title` LIKE '%系统%') x WHERE x.`shopid` = t.`shopid`);

UPDATE `muucmf_message_type` t SET t.`code` = 'order'
WHERE t.`code` = '' AND (t.`title` LIKE '%订单%' OR t.`title` LIKE '%交易%')
AND t.`id` = (SELECT MIN(x.`id`) FROM (SELECT `id`,`shopid`,`title` FROM `muucmf_message_type` WHERE `code` = '' AND (`title` LIKE '%订单%' OR `title` LIKE '%交易%')) x WHERE x.`shopid` = t.`shopid`);

UPDATE `muucmf_message_type` t SET t.`code` = 'marketing'
WHERE t.`code` = '' AND (t.`title` LIKE '%营销%' OR t.`title` LIKE '%活动%')
AND t.`id` = (SELECT MIN(x.`id`) FROM (SELECT `id`,`shopid`,`title` FROM `muucmf_message_type` WHERE `code` = '' AND (`title` LIKE '%营销%' OR `title` LIKE '%活动%')) x WHERE x.`shopid` = t.`shopid`);

UPDATE `muucmf_message_type` SET `code` = CONCAT('type_', `id`) WHERE `code` = '';

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_type' AND INDEX_NAME = 'uk_shop_code');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_type` ADD UNIQUE KEY `uk_shop_code` (`shopid`,`code`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------- 4.1 初始数据：平台消息类型/模板/渠道（shopid=0，幂等） ----------
-- 店铺级数据仍由 MessageSeed 按 shopid 补齐；此处仅保证平台默认数据随升级落库
INSERT INTO `muucmf_message_type` (`shopid`, `title`, `description`, `icon`, `code`, `sort`, `status`, `create_time`, `update_time`)
SELECT 0, '系统通知', '系统公告与账号相关通知', '', 'system', 1, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_type` WHERE `shopid` = 0 AND `code` = 'system') `t1`);

INSERT INTO `muucmf_message_type` (`shopid`, `title`, `description`, `icon`, `code`, `sort`, `status`, `create_time`, `update_time`)
SELECT 0, '订单通知', '订单、支付、退款等交易通知', '', 'order', 2, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_type` WHERE `shopid` = 0 AND `code` = 'order') `t2`);

INSERT INTO `muucmf_message_type` (`shopid`, `title`, `description`, `icon`, `code`, `sort`, `status`, `create_time`, `update_time`)
SELECT 0, '营销活动', '活动、优惠券与会员提醒', '', 'marketing', 3, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_type` WHERE `shopid` = 0 AND `code` = 'marketing') `t3`);

INSERT INTO `muucmf_message_template` (`shopid`, `code`, `app`, `scene`, `name`, `description`, `level`, `variables`, `default_vars`, `fallback`, `always_inbox`, `frequency_rule`, `is_system`, `version`, `status`, `sort`, `create_time`, `update_time`)
SELECT 0, 'common.custom_message', 'common', 'custom_message', '自定义消息', '后台自由编辑标题与正文的通用消息，供旧入口复用', 'transaction', '["title","description","content"]', '[]', '["inbox"]', 1, NULL, 1, 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_template` WHERE `shopid` = 0 AND `code` = 'common.custom_message') `t4`);

INSERT INTO `muucmf_message_template` (`shopid`, `code`, `app`, `scene`, `name`, `description`, `level`, `variables`, `default_vars`, `fallback`, `always_inbox`, `frequency_rule`, `is_system`, `version`, `status`, `sort`, `create_time`, `update_time`)
SELECT 0, 'common.verify_code', 'common', 'verify_code', '验证码', '登录、注册、改密、绑定手机号/邮箱验证码，安全级别，不参与免打扰与频控', 'security', '["code","site_name","expire_minutes"]', '{"expire_minutes":"15"}', '["sms"]', 0, NULL, 1, 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_template` WHERE `shopid` = 0 AND `code` = 'common.verify_code') `t5`);

INSERT INTO `muucmf_message_template` (`shopid`, `code`, `app`, `scene`, `name`, `description`, `level`, `variables`, `default_vars`, `fallback`, `always_inbox`, `frequency_rule`, `is_system`, `version`, `status`, `sort`, `create_time`, `update_time`)
SELECT 0, 'order.pay_success', 'order', 'pay_success', '支付成功通知', '订单支付成功站内信', 'transaction', '["order_no","amount","product_name","paid_time"]', '[]', '["inbox"]', 1, NULL, 1, 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_template` WHERE `shopid` = 0 AND `code` = 'order.pay_success') `t6`);

INSERT INTO `muucmf_message_template` (`shopid`, `code`, `app`, `scene`, `name`, `description`, `level`, `variables`, `default_vars`, `fallback`, `always_inbox`, `frequency_rule`, `is_system`, `version`, `status`, `sort`, `create_time`, `update_time`)
SELECT 0, 'order.pay_success_admin', 'order', 'pay_success_admin', '支付成功运营通知', '支付成功后通知店铺运营', 'transaction', '["order_no","amount","paid_time"]', '[]', '["inbox"]', 1, NULL, 1, 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_template` WHERE `shopid` = 0 AND `code` = 'order.pay_success_admin') `t7`);

INSERT INTO `muucmf_message_template` (`shopid`, `code`, `app`, `scene`, `name`, `description`, `level`, `variables`, `default_vars`, `fallback`, `always_inbox`, `frequency_rule`, `is_system`, `version`, `status`, `sort`, `create_time`, `update_time`)
SELECT 0, 'order.refund_success', 'order', 'refund_success', '退款到账通知', '售后退款成功后通知用户', 'transaction', '["order_no","amount"]', '[]', '["inbox"]', 1, NULL, 1, 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_template` WHERE `shopid` = 0 AND `code` = 'order.refund_success') `t8`);

INSERT INTO `muucmf_message_template` (`shopid`, `code`, `app`, `scene`, `name`, `description`, `level`, `variables`, `default_vars`, `fallback`, `always_inbox`, `frequency_rule`, `is_system`, `version`, `status`, `sort`, `create_time`, `update_time`)
SELECT 0, 'svip.expire_remind', 'svip', 'expire_remind', '会员到期提醒', '会员到期前 7/3/1 天提醒', 'marketing', '["nickname","expire_time"]', '[]', '["inbox"]', 1, '{"max_times":3,"window_hours":168}', 1, 1, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `muucmf_message_template` WHERE `shopid` = 0 AND `code` = 'svip.expire_remind') `t9`);

-- ---------- 4.1 会员到期提醒频控默认值对齐 7/3/1 三节点 ----------
-- 7/3/1 三个节点都落在 168 小时窗口内，默认配额由 2 调到 3。
-- 只更新「仍保持旧默认值」的行，后台管理员自定义过的频控规则一律不覆盖；
-- 覆盖全部 shopid：店铺级模板副本由 MessageSeed 补齐，不随 shopid=0 的种子 INSERT 更新。
-- upgrade.sql 逐条执行且吞异常，本语句重复执行时无匹配行，天然幂等。
UPDATE `muucmf_message_template`
SET `frequency_rule` = '{"max_times":3,"window_hours":168}', `update_time` = UNIX_TIMESTAMP()
WHERE `code` = 'svip.expire_remind'
  AND TRIM(COALESCE(`frequency_rule`, '')) IN ('{"max_times":2,"window_hours":168}', '{"max_times": 2, "window_hours": 168}');

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'inbox', '{{title}}', '{{content}}', '{"type_code":"system"}', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'inbox') `c1` ON `c1`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'common.custom_message' AND `c1`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'email', '{{title}}', '{{content}}', '[]', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'email') `c2` ON `c2`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'common.custom_message' AND `c2`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'sms', '', '{{content}}', '[]', '', '{"content":"content"}', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'sms') `c3` ON `c3`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'common.custom_message' AND `c3`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'sms', '', '验证码：{{code}}', '{"provider_template_id":{"aliyun":"","tencent":""},"sign_name":""}', '', '{"code":"code"}', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'sms') `c4` ON `c4`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'common.verify_code' AND `c4`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'email', '【{{site_name}}】验证码', '<p>{{site_name}} 验证码：<strong>{{code}}</strong></p><p>该验证码 {{expire_minutes}} 分钟内有效，请勿泄露给他人。如非本人操作，请忽略本邮件。</p>', '[]', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'email') `c5` ON `c5`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'common.verify_code' AND `c5`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'inbox', '支付成功', '<p>您的订单 {{order_no}} 已支付成功。</p><p>商品：{{product_name}}</p><p>金额：{{amount}} 元</p><p>支付时间：{{paid_time}}</p>', '{"type_code":"order","description":"订单 {{order_no}} 支付成功"}', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'inbox') `c6` ON `c6`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'order.pay_success' AND `c6`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'inbox', '有新的支付订单', '<p>订单 {{order_no}} 支付成功，金额 {{amount}} 元，时间 {{paid_time}}。</p>', '{"type_code":"order"}', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'inbox') `c7` ON `c7`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'order.pay_success_admin' AND `c7`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'inbox', '退款到账', '<p>订单 {{order_no}} 的退款 {{amount}} 元已到账，请注意查收。</p>', '{"type_code":"order"}', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'inbox') `c8` ON `c8`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'order.refund_success' AND `c8`.`template_id` IS NULL;

INSERT INTO `muucmf_message_template_channel` (`shopid`, `template_id`, `template_code`, `channel`, `title`, `content`, `extra`, `third_template_id`, `var_map`, `status`, `create_time`, `update_time`)
SELECT t.`shopid`, t.`id`, t.`code`, 'inbox', '会员即将到期', '<p>{{nickname}}，您的会员将于 {{expire_time}} 到期，续费可继续享受会员权益。</p>', '{"type_code":"marketing"}', '', NULL, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `muucmf_message_template` t
LEFT JOIN (SELECT `template_id` FROM `muucmf_message_template_channel` WHERE `channel` = 'inbox') `c9` ON `c9`.`template_id` = t.`id`
WHERE t.`shopid` = 0 AND t.`code` = 'svip.expire_remind' AND `c9`.`template_id` IS NULL;

-- ---------- 4.2 模板默认接收人：targets 字段与存量回填 ----------
SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_template' AND COLUMN_NAME = 'targets');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message_template` ADD COLUMN `targets` TEXT NULL COMMENT "模板默认接收人JSON" AFTER `frequency_rule`', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------- 5. 老表改造：message 索引 ----------
SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message' AND INDEX_NAME = 'idx_shop_to_uid');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message` ADD KEY `idx_shop_to_uid` (`shopid`,`to_uid`,`status`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message' AND INDEX_NAME = 'idx_shop_type');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message` ADD KEY `idx_shop_type` (`shopid`,`type_id`,`status`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message' AND INDEX_NAME = 'idx_shop_uid_read');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message` ADD KEY `idx_shop_uid_read` (`shopid`,`to_uid`,`is_read`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message' AND INDEX_NAME = 'idx_content_id');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_message` ADD KEY `idx_content_id` (`content_id`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------- 6. 扩展配置项（幂等） ----------
INSERT IGNORE INTO `muucmf_extend_config` (`name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`) VALUES
('MESSAGE_QUIET_ENABLED', 'radio', '免打扰开关', 'message', '0:关闭\r\n1:开启', '开启后营销消息在免打扰时段顺延发送', 0, 0, 1, '0', 20),
('MESSAGE_QUIET_START', 'string', '免打扰开始时间', 'message', '', '格式 HH:MM，支持跨天（如 21:00）', 0, 0, 1, '21:00', 21),
('MESSAGE_QUIET_END', 'string', '免打扰结束时间', 'message', '', '格式 HH:MM，起止相同视为关闭', 0, 0, 1, '09:00', 22),
('MESSAGE_BATCH_SIZE', 'num', '消息批次大小', 'message', '', '单批处理用户数，默认 500', 0, 0, 1, '500', 23),
('MESSAGE_RETRY_MAX', 'num', '消息重试次数', 'message', '', '渠道发送失败后的最大重试次数，默认 3', 0, 0, 1, '3', 24);

-- ---------- 7. 菜单（DELETE + INSERT，保证多次执行一致） ----------
DELETE FROM `muucmf_menu` WHERE `id` IN (
 'A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023','B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134',
 'C6E3F405-1627-4C38-8D49-E5FA0B1C3245','F9162738-495A-4F6B-9A7C-182D3E4F6578',
 '0A273849-5A6B-4A7C-8B8D-293E4F5A7689','1B38495A-6B7C-4B8D-9C9E-3A4F5A6B879A',
 '2C495A6B-7C8D-4C9E-8DAF-4B5A6B7C98AB','3D5A6B7C-8D9E-4DAF-9EB0-5C6B7C8D9ABC',
 '4E6B7C8D-9EAF-4EB0-8FC1-6D7C8D9EABCD','FA273849-5A6B-4A7C-8B8D-293E4F5A7690',
 '5F7C8D9E-AFB0-4FC1-9AD2-7E8D9EAFBCDE','6A8D9EAF-B0C1-4AD2-8BE3-8F9EAFB0CDEF',
 '7B9EAFB0-C1D2-4BE3-9CF4-9A0FB0C1DEFA','8CAFB0C1-D2E3-4CF4-8A05-0B10C1D2EFAB',
 '0B38495A-6B7C-4B8D-9C9E-3A4F5A6B879B','AEB1C2D3-F405-4E16-8C27-2D32E3F4ABCD',
 'BFC2D3E4-0516-4F27-9D38-3E43F4A5BCDE','D2E3F4A5-2738-4C49-AF6B-7A1C2D3E4F50',
 'C1D2E3F4-1627-4B38-9E5A-6F0B1C2D3E4F','E3F4A5B6-3849-4D5A-B07C-8B2D3E4F5061',
 '9DAFB0C1-D2E3-4CF4-8A05-0B10C1D2EFAC'
);

INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023', '消息模板', '8F5C83E0-3753-C731-4EEF-5D004137B11D', 20, 'admin/messagecenter/template', 0, 0, '', '消息中心', 0, 'commenting', 'admin'),
('B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', '发送任务', '8F5C83E0-3753-C731-4EEF-5D004137B11D', 21, 'admin/messagecenter/task', 0, 0, '', '消息中心', 0, 'send', 'admin'),
('C6E3F405-1627-4C38-8D49-E5FA0B1C3245', '发送记录', '8F5C83E0-3753-C731-4EEF-5D004137B11D', 22, 'admin/messagecenter/record', 0, 0, '', '消息中心', 0, 'list-alt', 'admin'),
('F9162738-495A-4F6B-9A7C-182D3E4F6578', '触达设置', '8F5C83E0-3753-C731-4EEF-5D004137B11D', 23, 'admin/messagecenter/setting', 0, 0, '', '消息中心', 0, 'sliders', 'admin'),
('0A273849-5A6B-4A7C-8B8D-293E4F5A7689', '模板详情', 'A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023', 0, 'admin/messagecenter/templatedetail', 1, 0, '', '消息中心', 0, '', 'admin'),
('1B38495A-6B7C-4B8D-9C9E-3A4F5A6B879A', '模板保存', 'A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023', 1, 'admin/messagecenter/templatesave', 1, 0, '', '消息中心', 0, '', 'admin'),
('2C495A6B-7C8D-4C9E-8DAF-4B5A6B7C98AB', '模板启停', 'A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023', 2, 'admin/messagecenter/templatestatus', 1, 0, '', '消息中心', 0, '', 'admin'),
('3D5A6B7C-8D9E-4DAF-9EB0-5C6B7C8D9ABC', '模板复制', 'A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023', 3, 'admin/messagecenter/templatecopy', 1, 0, '', '消息中心', 0, '', 'admin'),
('4E6B7C8D-9EAF-4EB0-8FC1-6D7C8D9EABCD', '模板测试发送', 'A4C1D2E3-F405-4A16-8B27-C3D8E9FA1023', 4, 'admin/messagecenter/templatetest', 1, 0, '', '消息中心', 0, '', 'admin'),
('FA273849-5A6B-4A7C-8B8D-293E4F5A7690', '新建任务', 'B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', 5, 'admin/messagecenter/taskcreate', 1, 0, '', '消息中心', 0, '', 'admin'),
('5F7C8D9E-AFB0-4FC1-9AD2-7E8D9EAFBCDE', '任务详情', 'B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', 6, 'admin/messagecenter/taskdetail', 1, 0, '', '消息中心', 0, '', 'admin'),
('6A8D9EAF-B0C1-4AD2-8BE3-8F9EAFB0CDEF', '任务取消', 'B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', 7, 'admin/messagecenter/taskcancel', 1, 0, '', '消息中心', 0, '', 'admin'),
('7B9EAFB0-C1D2-4BE3-9CF4-9A0FB0C1DEFA', '任务重试', 'B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', 8, 'admin/messagecenter/taskretry', 1, 0, '', '消息中心', 0, '', 'admin'),
('8CAFB0C1-D2E3-4CF4-8A05-0B10C1D2EFAB', '单条重试', 'C6E3F405-1627-4C38-8D49-E5FA0B1C3245', 9, 'admin/messagecenter/recordretry', 1, 0, '', '消息中心', 0, '', 'admin'),
('0B38495A-6B7C-4B8D-9C9E-3A4F5A6B879B', '记录导出', 'C6E3F405-1627-4C38-8D49-E5FA0B1C3245', 10, 'admin/messagecenter/recordexport', 1, 0, '', '消息中心', 0, '', 'admin'),
('AEB1C2D3-F405-4E16-8C27-2D32E3F4ABCD', '设置保存', 'F9162738-495A-4F6B-9A7C-182D3E4F6578', 11, 'admin/messagecenter/settingsave', 1, 0, '', '消息中心', 0, '', 'admin'),
('BFC2D3E4-0516-4F27-9D38-3E43F4A5BCDE', '黑名单管理', 'F9162738-495A-4F6B-9A7C-182D3E4F6578', 12, 'admin/messagecenter/blacklist', 1, 0, '', '消息中心', 0, '', 'admin'),
('C1D2E3F4-1627-4B38-9E5A-6F0B1C2D3E4F', '消息类型', '8F5C83E0-3753-C731-4EEF-5D004137B11D', 24, 'admin/messagecenter/type', 0, 0, '', '消息中心', 0, 'tags', 'admin'),
('D2E3F4A5-2738-4C49-AF6B-7A1C2D3E4F50', '类型保存', 'C1D2E3F4-1627-4B38-9E5A-6F0B1C2D3E4F', 0, 'admin/messagecenter/typesave', 1, 0, '', '消息中心', 0, '', 'admin'),
('E3F4A5B6-3849-4D5A-B07C-8B2D3E4F5061', '类型启停', 'C1D2E3F4-1627-4B38-9E5A-6F0B1C2D3E4F', 1, 'admin/messagecenter/typestatus', 1, 0, '', '消息中心', 0, '', 'admin'),
('9DAFB0C1-D2E3-4CF4-8A05-0B10C1D2EFAC', '记录删除', 'C6E3F405-1627-4C38-8D49-E5FA0B1C3245', 11, 'admin/messagecenter/recorddelete', 1, 0, '', '消息中心', 0, '', 'admin');


-- ---------- 9. 定时任务（幂等） ----------
INSERT IGNORE INTO `muucmf_crontab` (`id`, `shopid`, `title`, `description`, `execute`, `cycle`, `day`, `hour`, `minute`, `status`, `create_time`, `update_time`) VALUES
(8, 0, '消息重试与补偿', '重试失败记录、投递到期顺延记录、重置超时未推进的任务', 'app\\common\\crontab\\MessageRetry', 'minute-n', 0, 0, 5, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(9, 0, '消息数据清理', '清理超过保留期的发送记录、失效黑名单与队列失败任务', 'app\\common\\crontab\\MessageClean', 'day', 0, 4, 0, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(10, 0, '会员到期提醒', '扫描到期前 7/3/1 天的有效会员，按店铺批量通过统一消息中心发送 svip.expire_remind；同一会员同一提醒周期仅触达一次', 'app\\common\\crontab\\VipExpireRemind', 'day', 0, 9, 0, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

-- 部署提示：crontab start 只在进程启动时注册 Timer，新增 id=10 的任务必须
-- 执行 php think crontab restart（Docker 环境重启 scheduler 容器）后才会生效。

-- A4 消息中心：触达设置补充配置项（幂等）
INSERT IGNORE INTO `muucmf_extend_config` (`name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`) VALUES
('MESSAGE_CHANNEL_EMAIL', 'radio', '启用邮件渠道', 'message', '0:关闭\r\n1:开启', '关闭后邮件渠道不再进入发送链路', 0, 0, 1, '1', 25),
('MESSAGE_CHANNEL_SMS', 'radio', '启用短信渠道', 'message', '0:关闭\r\n1:开启', '关闭后短信渠道不再进入发送链路', 0, 0, 1, '1', 26),
('MESSAGE_DEFAULT_CHAIN', 'string', '默认兜底链', 'message', '', '逗号分隔，如 sms,inbox；仅影响未单独配置兜底链的模板', 0, 0, 1, 'sms', 27),
('MESSAGE_FREQ_MAX', 'num', '默认频控次数', 'message', '', '营销消息在同一时间窗口内最多发送次数', 0, 0, 1, '3', 28),
('MESSAGE_FREQ_WINDOW', 'num', '默认频控窗口(小时)', 'message', '', '营销消息频控统计窗口', 0, 0, 1, '24', 29),
('MESSAGE_RECORD_RETAIN_DAYS', 'num', '发送记录保留天数', 'message', '', '默认 180 天，与幂等有效期一致', 0, 0, 1, '180', 30),
('MESSAGE_CHANNEL_WECHAT_OA', 'radio', '启用公众号模板消息渠道', 'message', '0:关闭\r\n1:开启', '需配置公众号 AppID/Secret；模板 ID 在「消息中心 → 消息模板」配置', 0, 0, 1, '0', 31),
('MESSAGE_CHANNEL_WECHAT_MP', 'radio', '启用小程序订阅消息渠道', 'message', '0:关闭\r\n1:开启', '需配置小程序 AppID/Secret 且用户已授权订阅；默认关闭', 0, 0, 1, '0', 32);

-- A4 消息中心：扩展配置新增「消息推送」分组，并把消息中心相关配置项迁入（幂等）
UPDATE `muucmf_extend_config`
SET `value` = CONCAT(`value`, '\r\nmessage:消息推送')
WHERE `name` = 'GROUP_LIST' AND `value` NOT LIKE '%message:消息推送%';

UPDATE `muucmf_extend_config` SET `group` = 'message'
WHERE `name` IN (
 'MESSAGE_QUIET_ENABLED','MESSAGE_QUIET_START','MESSAGE_QUIET_END','MESSAGE_BATCH_SIZE','MESSAGE_RETRY_MAX',
 'MESSAGE_CHANNEL_EMAIL','MESSAGE_CHANNEL_SMS','MESSAGE_DEFAULT_CHAIN','MESSAGE_FREQ_MAX','MESSAGE_FREQ_WINDOW',
 'MESSAGE_RECORD_RETAIN_DAYS','MESSAGE_CHANNEL_WECHAT_OA','MESSAGE_CHANNEL_WECHAT_MP'
);

-- A4 阶段一：下线旧站内信入口（幂等，可回滚）
-- 仅隐藏后台菜单，旧页面与历史数据保留；阶段二的「发送入口」部分已在下方实施。
-- admin/Message/* 的列表/内容等读接口与 message/message_content/message_type 三张表
-- 仍是新链路 InboxChannel 的落地依赖，不删除。
UPDATE `muucmf_menu` SET `hide` = 1
WHERE `module` = 'admin' AND `url` IN (
 'admin/Message/type','admin/Message/list','admin/Message/send','admin/Message/typeEdit',
 'admin/Message/typeStatus','admin/Message/contentEdit','admin/Message/messageStatus'
);

-- A4 阶段二：移除旧发送入口（幂等）
-- admin/controller/Message::send()、admin/message/send 路由、model/Message 兼容壳与
-- 前端 MessageSend.vue 均已删除；「会员列表 → 发消息」「消息列表 → 发送消息」改为跳转
-- admin/messagecenter/taskcreate（模板 common.custom_message），不再需要旧权限节点。
-- 部署提示：旧节点移除后，原本只授予 admin/Message/send 的角色需在「角色授权」页
--           补授「消息中心 → 新建任务」(admin/messagecenter/taskcreate)，否则会 401。
DELETE FROM `muucmf_menu` WHERE `module` = 'admin' AND `url` IN ('admin/Message/send', 'admin/message/send');
DELETE FROM `muucmf_auth_rule` WHERE `module` = 'admin' AND `name` IN ('admin/Message/send', 'admin/message/send');

-- A4 短信模板 ID 下线（阶段 Cv1：软下线，幂等）
-- 代码已不再读取全局「短信模板」，模板 ID 只认「消息中心 → 消息模板 → 短信渠道」里的配置；
-- 置 status=0 使配置项从后台「短信配置」页与 config('extend.*') 中消失，如需回滚改回 1 即可。
UPDATE `muucmf_extend_config` SET `status` = 0
WHERE `name` IN ('SMS_ALIYUN_TEMPLATEID', 'SMS_TENCENT_TEMPLATEID');

--
-- 附件表（muucmf_attachment）列表查询索引
-- 场景：admin/attachment/list —— WHERE shopid = 0 [AND driver = ?] [AND type = ?]
--       ORDER BY create_time DESC LIMIT ?，原表仅有 attachment/mime 索引，
--       导致 shopid 过滤与 create_time 排序均需全表扫描 + filesort。
-- 说明：MySQL 5.6/5.7 不支持 ADD INDEX IF NOT EXISTS，统一先查 information_schema.STATISTICS 再动态执行。
--
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_attachment' AND INDEX_NAME = 'idx_shopid_create');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_attachment` ADD INDEX `idx_shopid_create` (`shopid`, `create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_attachment' AND INDEX_NAME = 'idx_shopid_driver_create');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_attachment` ADD INDEX `idx_shopid_driver_create` (`shopid`, `driver`, `create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_attachment' AND INDEX_NAME = 'idx_shopid_type_create');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_attachment` ADD INDEX `idx_shopid_type_create` (`shopid`, `type`, `create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_attachment' AND INDEX_NAME = 'idx_uid');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_attachment` ADD INDEX `idx_uid` (`uid`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

--
-- 订单表（muucmf_orders）超时未支付自动取消查询索引
-- 场景：app\common\crontab\Orders —— WHERE status=1 AND paid=0 AND create_time <= ?
--       [AND shopid = ?] ORDER BY id ASC LIMIT ?；原表仅 PRIMARY + UNIQUE order_no，
--       四条件过滤需全表扫描，任务每小时执行一次会放大开销。
-- 说明：MySQL 5.6/5.7 不支持 ADD INDEX IF NOT EXISTS，统一先查 information_schema.STATISTICS 再动态执行。
--
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND INDEX_NAME = 'idx_status_paid_create');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_orders` ADD INDEX `idx_status_paid_create` (`status`, `paid`, `create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND INDEX_NAME = 'idx_shop_status_paid_create');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_orders` ADD INDEX `idx_shop_status_paid_create` (`shopid`, `status`, `paid`, `create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------- 10. 跳转小程序删除权限节点（幂等） ----------
-- 说明：列表删除接口 admin/Tominiprogram/del 原先未注册菜单/权限节点，非超管角色调用会被 CheckRule 拦截为 401。
--       菜单节点为隐藏项（hide=1），仅供「角色授权」页同步 muucmf_auth_rule 后分配权限。
DELETE FROM `muucmf_menu` WHERE `id` = 'D7E8F9A0-B1C2-4D3E-8F4A-5B6C7D8E9F01';
INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('D7E8F9A0-B1C2-4D3E-8F4A-5B6C7D8E9F01', '删除跳转小程序', '4B3DFCDA-258E-0CBC-66D5-BB95CE81B9D5', 1, 'admin/Tominiprogram/del', 1, 0, '', '跳转小程序', 0, '', 'admin');

-- ---------- 11. 历史微信模板消息配置列下线（独立脚本，不自动执行） ----------
-- wechat_config / wechat_mp_config / douyin_mp_config 的 tmplmsg 列已在代码中停止读写，
-- install.sql 也已移除列定义。历史模板 ID 不做回填；如个别店铺已建渠道行且希望保留，
-- 可用下方可选搬运脚本。模板 ID 以 message_template_channel 为唯一来源。
-- 【DROP 前置条件】node_server 的 generated 模型 / WechatConfigRepository /
-- WechatController / src/data/install.sql 仍声明并读写这三列，且 .env 使用同名 muucmf 库。
-- 执行 DROP 前必须确认该服务是否部署并指向同一库；若在用须先改造 Node 侧去掉字段依赖，
-- 否则 Sequelize 会报 Unknown column 'tmplmsg'。
-- 存量库的 DROP 不可逆，观察一个版本、备份后单独执行：
--   data/upgrade_drop_legacy_tmplmsg.sql          （幂等 DROP）
-- 可选：php tests/legacy_tmplmsg_migrate.php --apply（仅搬运已存在渠道行的历史模板 ID）
-- 未执行前保留列不影响功能；请勿把 DROP 语句并入本文件自动执行。

-- ---------- 12. 会员第三方授权记录唯一约束与 unionid 归因索引（幂等：结构变更先查 information_schema） ----------
-- 说明：
-- 1) 老库若缺 unionid 列，下方守卫式 ADD COLUMN 会自动补齐；
--    MySQL 5.6/5.7 不支持 ADD COLUMN IF NOT EXISTS，统一走动态 SQL。
-- 2) 建唯一索引前必须先执行去重 DELETE，执行前请备份 muucmf_member_sync。
-- 3) 索引同样按 information_schema.STATISTICS 判存在后动态创建，重复执行不报错。
-- 4) unionid 不加唯一索引：同一 uid 下公众号 / 小程序有多条记录且 unionid 相同。
-- 5) 历史 weixin_mp 与 weixin_app 并存，不改写历史 type，解析层按 type 分组兼容。

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_member_sync' AND COLUMN_NAME = 'unionid');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_member_sync` ADD COLUMN `unionid` varchar(64) NULL DEFAULT NULL COMMENT ''三方平台ID'' AFTER `openid`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

DELETE s1 FROM `muucmf_member_sync` s1
JOIN `muucmf_member_sync` s2
  ON s1.shopid = s2.shopid
 AND s1.type = s2.type
 AND s1.openid = s2.openid
 AND s1.id > s2.id;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_member_sync' AND INDEX_NAME = 'uk_shop_type_openid');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_member_sync` ADD UNIQUE KEY `uk_shop_type_openid` (`shopid`, `type`, `openid`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_member_sync' AND INDEX_NAME = 'idx_shop_unionid');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_member_sync` ADD INDEX `idx_shop_unionid` (`shopid`, `unionid`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 巡检：同一店铺、同一微信开放平台下 unionid 已分裂到多个 uid 的存量账号，
-- 不做自动合并（会丢订单 / 余额），由后台人工确认主账号后处理。
-- SELECT shopid, unionid, COUNT(DISTINCT uid) AS uid_cnt, GROUP_CONCAT(DISTINCT uid) AS uids
-- FROM muucmf_member_sync
-- WHERE unionid IS NOT NULL AND unionid <> ''
--   AND type IN ('weixin_h5', 'weixin_mp', 'weixin_app')
-- GROUP BY shopid, unionid HAVING uid_cnt > 1;

-- 提现配置：单次最大提现金额为 0 时表示不限制最大金额，同步字段说明
UPDATE `muucmf_extend_config` SET `remark` = '一次最大提现金额，填 0 表示不限制最大金额' WHERE `name` = 'WITHDRAW_MAX_PRICE';

-- ---------- 13. 私有读写 Bucket 音视频播放 GET 签名配置 ----------
-- 背景：OSS / COS Bucket 为私有读写时，播放器拿公开直链会 403；
--       get_attachment_play_src() 在这两项开启后会生成有时效的 GET 签名 URL。
-- 说明：install.sql 仅作用于全新安装，存量站点需执行本节补齐扩展配置。
-- 幂等：仅按 name 判断是否存在，不覆盖管理员已修改的 value；
--       不显式指定 id，避免与存量库自增 id 冲突（代码按 name 读取配置）。
-- 默认值 0 表示公共读；私有读写 Bucket 请到后台「扩展配置」把对应项改为 1。
INSERT INTO `muucmf_extend_config`
  (`name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`)
SELECT 'OSS_ALIYUN_PRIVATE', 'radio', '私有读写播放签名', 'aliyun_oss', '0:公共读\r\n1:私有读写',
       'Bucket 为私有读写时必须开启，音视频播放地址将生成有时效的 GET 签名 URL',
       0, 0, 1, '0', 0
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_extend_config` WHERE `name` = 'OSS_ALIYUN_PRIVATE');

INSERT INTO `muucmf_extend_config`
  (`name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`)
SELECT 'COS_TENCENT_PRIVATE', 'radio', '私有读写播放签名', 'tencent_cos', '0:公共读\r\n1:私有读写',
       'Bucket 为私有读写时必须开启，音视频播放地址将生成有时效的 GET 签名 URL',
       0, 0, 1, '0', 0
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_extend_config` WHERE `name` = 'COS_TENCENT_PRIVATE');

-- --------------------------------------------------------
-- 关注数据迁移：muucmf_author_follow -> muucmf_follow
-- 口径：关注对象为作者绑定用户（muucmf_author.uid），唯一键为店铺 + 关注者 + 被关注用户
-- 说明：旧表 muucmf_author_follow 已清理的站点不再执行数据迁移，仅当旧表存在时才导入
-- --------------------------------------------------------

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND COLUMN_NAME = 'shopid');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD `shopid` int(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''店铺ID'' AFTER `id`', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND COLUMN_NAME = 'author_id');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD `author_id` int(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''关注来源作者ID'' AFTER `follow_who`', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND COLUMN_NAME = 'status');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD `status` tinyint(2) NOT NULL DEFAULT ''1'' COMMENT ''状态 0取消 1关注'' AFTER `author_id`', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND COLUMN_NAME = 'update_time');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD `update_time` int(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''更新时间'' AFTER `create_time`', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

DELETE f1 FROM `muucmf_follow` f1
INNER JOIN `muucmf_follow` f2
  ON f1.`shopid` = f2.`shopid`
 AND f1.`who_follow` = f2.`who_follow`
 AND f1.`follow_who` = f2.`follow_who`
 AND f1.`id` < f2.`id`;

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND INDEX_NAME = 'uk_shop_who_follow');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD UNIQUE KEY `uk_shop_who_follow` (`shopid`,`who_follow`,`follow_who`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND INDEX_NAME = 'idx_shop_author_who');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD KEY `idx_shop_author_who` (`shopid`,`author_id`,`who_follow`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_follow' AND INDEX_NAME = 'idx_shop_follow_who_status');
SET @sql := IF(@exist = 0, 'ALTER TABLE `muucmf_follow` ADD KEY `idx_shop_follow_who_status` (`shopid`,`follow_who`,`status`)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exist := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_author_follow');
SET @sql := IF(@exist > 0, '
INSERT INTO `muucmf_follow`
  (`shopid`,`who_follow`,`follow_who`,`author_id`,`status`,`create_time`,`update_time`)
SELECT af.`shopid`, af.`uid`, a.`uid`, af.`author_id`, 1, af.`create_time`, af.`update_time`
FROM `muucmf_author_follow` af
INNER JOIN `muucmf_author` a ON a.`id` = af.`author_id`
WHERE af.`status` = 1
  AND af.`uid` > 0
  AND a.`uid` > 0
  AND af.`id` = (
      SELECT MAX(af2.`id`)
      FROM `muucmf_author_follow` af2
      INNER JOIN `muucmf_author` a2 ON a2.`id` = af2.`author_id`
      WHERE af2.`shopid` = af.`shopid`
        AND af2.`uid` = af.`uid`
        AND a2.`uid` = a.`uid`
        AND af2.`status` = 1
  )
ON DUPLICATE KEY UPDATE
  `author_id` = VALUES(`author_id`),
  `status` = 1,
  `update_time` = VALUES(`update_time`);
', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------- 14. 后台菜单 hide 修正：按钮权限项不再作为页面菜单下发（幂等） ----------
-- 背景：muucmf_menu 同时承载路由与按钮权限，新增/编辑/状态等操作项在历史种子里 hide=0，
--       admin/menu/tree 会把它们当页面菜单返回，前端只能注册成 404 兜底路由。
-- 处理：按 url 统一置 hide=1（LOWER 兼容历史驼峰写法，module 限定 admin；覆盖菜单被重建、id 变化的情况）。
-- 影响：仅影响菜单树展示与前端路由；权限树走 auth_rule 关联、不读 hide，角色权限不变。
-- 说明：install.sql 已同步为 hide=1；本段可重复执行，存量库也可单独执行 data/menu_hide_20261121.sql。
UPDATE `muucmf_menu` SET `hide` = 1
WHERE `module` = 'admin' AND LOWER(`url`) IN (
  'admin/announce/edit',
  'admin/announce/status',
  'admin/attachment/del',
  'admin/auth/access',
  'admin/auth/groupedit',
  'admin/auth/groupstatus',
  'admin/auth/removefromgroup',
  'admin/auth/user',
  'admin/authentication/verify',
  'admin/config/del',
  'admin/config/edit',
  'admin/config/save',
  'admin/extend/edit',
  'admin/favorites/status',
  'admin/feedback/status',
  'admin/field/editfield',
  'admin/field/editgroup',
  'admin/field/list',
  'admin/history/status',
  'admin/keywords/edit',
  'admin/keywords/status',
  'admin/member/avatar',
  'admin/member/chooseuser',
  'admin/member/detail',
  'admin/member/edit',
  'admin/member/status',
  'admin/menu/add',
  'admin/menu/edit',
  'admin/menu/import',
  'admin/module/install',
  'admin/module/menu',
  'admin/module/menuedit',
  'admin/module/uninstall',
  'admin/role/edit',
  'admin/role/groupedit',
  'admin/role/groupstatus',
  'admin/role/status',
  'admin/score/clear',
  'admin/score/typestatus',
  'admin/seo/edit',
  'admin/seo/status',
  'admin/tominiprogram/status',
  'admin/wechatofficial/editautoreply'
);

-- 行为日志表补充时间索引，优化时间筛选与控制台按天聚合（幂等：索引已存在时跳过）
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_action_log' AND INDEX_NAME = 'create_time_ix');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_action_log` ADD INDEX `create_time_ix` (`create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_action_log' AND INDEX_NAME = 'status_create_time_ix');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_action_log` ADD INDEX `status_create_time_ix` (`status`, `create_time`)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 新增后台操作行为定义，供写操作记录中间件使用
INSERT INTO `muucmf_action` (`name`, `title`, `remark`, `rule`, `log`, `type`, `status`, `create_time`, `update_time`, `module`)
SELECT 'admin_operation', '后台操作', '后台写操作统一记录', '', '', 1, 1, UNIX_TIMESTAMP(), 0, ''
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_action` WHERE `name` = 'admin_operation');

-- 行为日志归档表，供 php think action:archive 使用
CREATE TABLE IF NOT EXISTS `muucmf_action_log_archive` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `action_id` int(10) UNSIGNED NOT NULL DEFAULT '0' COMMENT '行为id',
  `uid` int(10) UNSIGNED NOT NULL DEFAULT '0' COMMENT '执行用户id',
  `action_ip` varchar(128) NOT NULL DEFAULT '' COMMENT '执行行为者ip',
  `model` varchar(50) NOT NULL DEFAULT '' COMMENT '触发行为的表',
  `record_id` varchar(64) NOT NULL DEFAULT '' COMMENT '触发行为的数据id',
  `remark` text NULL DEFAULT NULL COMMENT '日志备注',
  `status` tinyint(2) NOT NULL DEFAULT '1' COMMENT '状态',
  `create_time` int(10) UNSIGNED NOT NULL DEFAULT '0' COMMENT '执行行为的时间',
  PRIMARY KEY (`id`),
  KEY `user_id_ix` (`uid`),
  KEY `create_time_ix` (`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='行为日志归档表' ROW_FORMAT=COMPACT;

-- 修复行为限制编辑把展示文案回写为原始值造成的配置污染（可重复执行）
UPDATE `muucmf_action_limit` SET `action_list` = '' WHERE `action_list` = '[所有行为]';
UPDATE `muucmf_action_limit` SET `action_list` = '' WHERE `action_list` = '[]';
UPDATE `muucmf_action_limit` l
INNER JOIN `muucmf_action` a ON l.`action_list` = CONCAT('[', a.`title`, ']')
SET l.`action_list` = CONCAT('[', a.`name`, ']');
UPDATE `muucmf_action_limit` SET `punish` = 'warning' WHERE `punish` = '警告并禁止';
UPDATE `muucmf_action_limit` SET `punish` = 'logout_account' WHERE `punish` IN ('强制退出登陆', '强制退出登录');
UPDATE `muucmf_action_limit` SET `punish` = 'ban_account' WHERE `punish` = '封停账户';
UPDATE `muucmf_action_limit` SET `punish` = 'ban_ip' WHERE `punish` IN ('封IP', '封禁IP');

-- 修复初始数据 title/name 颠倒
UPDATE `muucmf_action_limit` SET `title` = '注册限制', `name` = 'reg' WHERE `id` = 1 AND `title` = 'reg' AND `name` = '注册限制';
UPDATE `muucmf_action_limit` SET `title` = '输密码', `name` = 'input_password' WHERE `id` = 2 AND `title` = 'input_password' AND `name` = '输密码';

-- 补全「用户」主菜单下的行为日志相关菜单与权限节点（可重复执行）
INSERT IGNORE INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('4B50BE30-7560-B98B-EA20-7EDBD8E18806', '行为&积分规则', 'D18841ED-C034-2E7A-D0B2-92D0AC647179', 40, 'admin/Action/list', 0, 0, '', '行为管理', 0, 'hand-pointer-o', 'admin'),
('05929499-FF7F-7615-C021-EDECADD02115', '行为限制列表', 'D18841ED-C034-2E7A-D0B2-92D0AC647179', 41, 'admin/action/limit', 0, 0, '', '行为管理', 0, 'ban', 'admin'),
('113D646E-6D67-CF09-8C2C-4B10D57A6902', '行为日志', 'D18841ED-C034-2E7A-D0B2-92D0AC647179', 42, 'admin/Action/log', 0, 0, '', '行为管理', 0, 'list-ul', 'admin'),
('522792D6-A201-8A8A-ADA2-BCFC57263904', '新增、编辑用户行为', '4B50BE30-7560-B98B-EA20-7EDBD8E18806', 0, 'admin/action/edit', 1, 0, '', '', 0, '', 'admin'),
('D8BE4559-1E66-2C78-E87B-A707E8C1CF7E', '变更行为状态', '4B50BE30-7560-B98B-EA20-7EDBD8E18806', 0, 'admin/action/setStatus', 1, 0, '', '', 0, '', 'admin'),
('0F3D6CB1-0C7E-4292-CF19-6E32FC9D2F8D', '查看行为日志', '113D646E-6D67-CF09-8C2C-4B10D57A6902', 0, 'admin/action/detail', 1, 0, '', '', 0, '', 'admin'),
('B2B58A3F-7DE2-FFC1-C8CC-92667421754E', '删除日志', '113D646E-6D67-CF09-8C2C-4B10D57A6902', 0, 'admin/action/remove', 1, 0, '', '', 0, '', 'admin'),
('A996C9AD-FF89-E8C9-55FB-2F682AC473EA', '清空日志', '113D646E-6D67-CF09-8C2C-4B10D57A6902', 0, 'admin/action/clear', 1, 0, '', '', 0, '', 'admin'),
('7E5C1A2B-3D4F-4A6B-8C9D-0E1F2A3B4C5D', '导出日志', '113D646E-6D67-CF09-8C2C-4B10D57A6902', 0, 'admin/action/csv', 1, 0, '', '', 0, '', 'admin'),
('3AEDD7F6-0783-715A-9DBB-8C1E8758D616', '新增/编辑行为限制', '05929499-FF7F-7615-C021-EDECADD02115', 0, 'admin/action/limitEdit', 1, 0, '', '', 0, '', 'admin'),
('B0798577-F1CB-669D-6DE8-BD04145FFDE9', '行为限制启用、禁用、删除', '05929499-FF7F-7615-C021-EDECADD02115', 0, 'admin/action/limitStatus', 1, 0, '', '', 0, '', 'admin');

-- 行为限制封IP处罚存储表（可重复执行）
CREATE TABLE IF NOT EXISTS `muucmf_action_ban_ip` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `ip` varchar(64) NOT NULL DEFAULT '' COMMENT 'IP地址',
  `expire_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '解封时间',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `ip` (`ip`)
) ENGINE=InnoDB  DEFAULT CHARSET=utf8mb4 COMMENT='行为限制-IP封禁表' ROW_FORMAT=COMPACT;

-- 基础框架「应用 → 云端」分组补充「域名授权」权限菜单（可重复执行，保留云端模块原菜单）
UPDATE `muucmf_menu`
SET `title` = '域名授权', `pid` = '7BE5FA0B-7009-AB46-FE7B-A9364ACAF687', `sort` = 1,
    `url` = 'admin/License/index', `hide` = 0, `type` = 0, `tip` = '',
    `group` = '云端', `is_dev` = 0, `icon` = 'key', `module` = 'admin'
WHERE `id` = 'C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D04';

INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`)
SELECT 'C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D04', '域名授权', '7BE5FA0B-7009-AB46-FE7B-A9364ACAF687', 1, 'admin/License/index', 0, 0, '', '云端', 0, 'key', 'admin'
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `muucmf_menu`
  WHERE `pid` = '7BE5FA0B-7009-AB46-FE7B-A9364ACAF687'
    AND `url` = 'admin/License/index'
);

INSERT IGNORE INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D11', '校验云端授权状态', 'C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D04', 0, 'admin/License/check', 1, 0, '', '云端', 0, '', 'admin'),
('C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D12', '激活域名授权', 'C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D04', 0, 'admin/License/activate', 1, 0, '', '云端', 0, '', 'admin'),
('C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D13', '获取授权码', 'C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D04', 0, 'admin/License/fetchCode', 1, 0, '', '云端', 0, '', 'admin'),
('C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D14', '导入激活信息', 'C0A17D3E-5F84-4B62-9E1D-3A7C5B2F8D04', 0, 'admin/License/import', 1, 0, '', '云端', 0, '', 'admin');

-- ============================================================
-- 文章模块（articles）后台菜单重新整理（可重复执行）
-- 1. 根菜单「文章」改为可见，落地页统一为 articles/index/index
-- 2. 页面归并为「系统设置 / 内容管理」两组，配置管理置顶，其余排序 10/20/30
-- 3. 操作权限统一 hide=1，避免出现在侧边栏并生成无效页面路由
-- 4. 新增「文章审核」权限，对应 articles/admin/articles/verify
-- 注意：本段会整体替换 module=articles 的菜单，重复执行为幂等操作
-- ============================================================
DELETE FROM `muucmf_menu` WHERE `module` = 'articles';

INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('1E82B5BE-3CCF-C30D-F604-728174A3281F', '文章', '0', 1, 'articles/admin.index/index', 0, 1, '', '', 0, 'newspaper-o', 'articles'),
('61DAFD9B-E944-AFC4-1B4D-0130E564D4CE', '文章列表', '1E82B5BE-3CCF-C30D-F604-728174A3281F', 10, 'articles/admin.articles/lists', 0, 1, '', '内容管理', 0, 'sticky-note-o', 'articles'),
('47827768-3E92-E083-032D-4CF9A630F1C3', '文章状态管理', '61DAFD9B-E944-AFC4-1B4D-0130E564D4CE', 0, 'articles/admin.articles/status', 1, 1, '', '', 0, '', 'articles'),
('C62E6C5E-778D-FC91-913C-A817EE4D3796', '新增、编辑文章', '61DAFD9B-E944-AFC4-1B4D-0130E564D4CE', 0, 'articles/admin.articles/edit', 1, 1, '', '', 0, '', 'articles'),
('A7C31E58-4B62-4D91-8F0A-2C5E9B7D1F63', '文章审核', '61DAFD9B-E944-AFC4-1B4D-0130E564D4CE', 0, 'articles/admin.articles/verify', 1, 1, '', '', 0, '', 'articles'),
('F29D6718-A1CB-861E-438C-62F9635FF98B', '分类列表', '1E82B5BE-3CCF-C30D-F604-728174A3281F', 20, 'articles/admin.category/lists', 0, 1, '', '内容管理', 0, 'th-list', 'articles'),
('28F002C8-4525-E354-C84D-B21BC9EB2485', '新增、编辑分类', 'F29D6718-A1CB-861E-438C-62F9635FF98B', 0, 'articles/admin.category/edit', 1, 1, '', '', 0, '', 'articles'),
('627F400F-B92D-741E-5E1A-13DBAA5A8A6D', '分类状态管理', 'F29D6718-A1CB-861E-438C-62F9635FF98B', 0, 'articles/admin.category/status', 1, 1, '', '', 0, '', 'articles'),
('25D57993-C02A-4588-0517-4836CA407079', '评论列表', '1E82B5BE-3CCF-C30D-F604-728174A3281F', 30, 'articles/admin.comment/lists', 0, 1, '', '内容管理', 0, 'comments-o', 'articles'),
('0710D9F4-189C-E983-32B5-866235B03B3C', '评论状态管理', '25D57993-C02A-4588-0517-4836CA407079', 0, 'articles/admin.comment/status', 1, 1, '', '', 0, '', 'articles'),
('4E72609A-8EBA-A6E3-A989-5AE47240D70A', '配置管理', '1E82B5BE-3CCF-C30D-F604-728174A3281F', 1, 'articles/admin.config/index', 0, 1, '', '系统设置', 0, 'cogs', 'articles');

-- ============================================================
-- 计划任务性能：高频任务所需索引（守卫式，重复执行安全）
-- 1) orders(refund,id)：售后遗留巡检按 refund 过滤并按主键续扫
-- 2) vip(status,end_time)：会员到期提醒按会员状态与到期时间区间筛选
-- 3) crontab_log(cid,create_time)：后台按任务查看执行日志、按时间轮转
-- ============================================================
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_orders' AND INDEX_NAME = 'idx_refund_id');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_orders` ADD INDEX `idx_refund_id` (`refund`, `id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_vip' AND INDEX_NAME = 'idx_status_end');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_vip` ADD INDEX `idx_status_end` (`status`, `end_time`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_crontab_log' AND INDEX_NAME = 'idx_cid_time');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_crontab_log` ADD INDEX `idx_cid_time` (`cid`, `create_time`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- 消息任务归档（软归档，不删任务和发送记录）
-- 1) is_archived/archive_time：终态任务归档标记
-- 2) idx_shop_archived_status：列表默认过滤未归档任务
-- ============================================================
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_task' AND COLUMN_NAME = 'is_archived');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_message_task` ADD COLUMN `is_archived` tinyint(1) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''是否归档 0否 1是'' AFTER `status`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_task' AND COLUMN_NAME = 'archive_time');
SET @sql := IF(@col = 0,
  'ALTER TABLE `muucmf_message_task` ADD COLUMN `archive_time` int(11) UNSIGNED NOT NULL DEFAULT ''0'' COMMENT ''归档时间'' AFTER `finish_time`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_message_task' AND INDEX_NAME = 'idx_shop_archived_status');
SET @sql := IF(@idx = 0,
  'ALTER TABLE `muucmf_message_task` ADD INDEX `idx_shop_archived_status` (`shopid`,`is_archived`,`status`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 执行后必须清理字段缓存，否则 fields_strict 会报"数据表字段不存在:[is_archived]"
-- 命令：php think clear --cache

-- ============================================================
-- 消息任务归档 / 恢复权限节点（隐藏菜单，供角色授权页同步 auth_rule）
-- ============================================================
DELETE FROM `muucmf_menu` WHERE `id` IN (
  'A1B2C3D4-E5F6-4A7B-8C9D-0E1F2A3B4C5D',
  'B2C3D4E5-F6A7-4B8C-9D0E-1F2A3B4C5D6E'
);
INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`) VALUES
('A1B2C3D4-E5F6-4A7B-8C9D-0E1F2A3B4C5D', '任务归档', 'B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', 9, 'admin/messagecenter/taskarchive', 1, 0, '', '消息中心', 0, '', 'admin'),
('B2C3D4E5-F6A7-4B8C-9D0E-1F2A3B4C5D6E', '任务恢复', 'B5D2E3F4-0516-4B27-9C38-D4E9FA0B2134', 10, 'admin/messagecenter/taskrestore', 1, 0, '', '消息中心', 0, '', 'admin');

-- ============================================================
-- 图形验证码 / 验证码发送滑块验证 配置项
-- 生成日期：2026-12-01
-- 兼容：MySQL 5.7 / 8.0；可重复执行（幂等）
-- 说明：1) 明确"图形验证码"语义，避免只写"验证码"产生歧义
--       2) 新增「验证码发送滑块验证」开关（用户分组）
-- ============================================================

-- 1. 图形验证码相关配置项文字描述
UPDATE `muucmf_config`
SET `title` = '图形验证码',
    `remark` = '登录、注册、密码重置时是否显示图形验证码'
WHERE `name` = 'VERIFY_OPEN';

UPDATE `muucmf_config`
SET `title` = '图形验证码类型',
    `remark` = '图形验证码的类型（中文/英文/数字/英文+数字）'
WHERE `name` = 'VERIFY_TYPE';

-- 2. 图形验证码默认开启注册/登录/密码重置（仅空值时补默认，不覆盖后台已有配置）
UPDATE `muucmf_config`
SET `value` = 'reg,login,reset'
WHERE `name` = 'VERIFY_OPEN' AND (`value` IS NULL OR `value` = '');

-- 3. 新增「验证码发送滑块验证」开关（用户分组，默认开启）
INSERT IGNORE INTO `muucmf_config`
  (`name`, `type`, `title`, `group`, `extra`, `remark`, `create_time`, `update_time`, `status`, `value`, `sort`)
VALUES
('SLIDER_ENABLED', 'radio', '验证码发送滑块验证', '3', '1:开启\r\n0:关闭', '开启后点击「获取验证码」需先完成滑块验证', UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 1, '1', 2);

-- 已存在时同步定义，保证重复执行后与 install.sql 一致（不覆盖管理员填写的 value）
UPDATE `muucmf_config`
SET `type` = 'radio',
    `title` = '验证码发送滑块验证',
    `group` = '3',
    `extra` = '1:开启\r\n0:关闭',
    `remark` = '开启后点击「获取验证码」需先完成滑块验证',
    `status` = 1,
    `sort` = 2
WHERE `name` = 'SLIDER_ENABLED';

-- ============================================================
-- 定时任务可视化增强（v1.1）
-- ============================================================

SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_crontab_log' AND COLUMN_NAME = 'run_no');
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE `muucmf_crontab_log` ADD COLUMN `run_no` varchar(64) NOT NULL DEFAULT '''' COMMENT ''关联运行记录编号'' AFTER `cid`, ADD KEY `idx_run_no` (`run_no`)',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `muucmf_crontab_run` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `run_no` varchar(64) NOT NULL DEFAULT '' COMMENT '全局唯一执行号',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `cid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '任务ID',
  `execute` varchar(200) NOT NULL DEFAULT '' COMMENT '执行类',
  `trigger_type` varchar(16) NOT NULL DEFAULT 'schedule' COMMENT 'schedule/manual/dependency/api',
  `cycle_key` varchar(64) NOT NULL DEFAULT '' COMMENT '同任务同周期锚点',
  `attempt` int(11) UNSIGNED NOT NULL DEFAULT '1' COMMENT '同周期第几次执行',
  `parent_run_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '上游运行记录ID',
  `status` tinyint(2) NOT NULL DEFAULT '0' COMMENT '0排队1运行2成功3失败4阻断5跳过6超时',
  `scheduled_at` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '计划执行时间',
  `started_at` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '开始时间',
  `finished_at` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '结束时间',
  `duration_ms` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '耗时毫秒',
  `error_msg` text COMMENT '错误信息',
  `result_summary` text COMMENT '结果摘要',
  `params` text COMMENT '补跑参数（脱敏后）',
  `operator_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '操作人UID',
  `operator_name` varchar(50) NOT NULL DEFAULT '' COMMENT '操作人名称',
  `reason` varchar(255) NOT NULL DEFAULT '' COMMENT '操作原因',
  `create_time` int(11) UNSIGNED NOT NULL COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_run_no` (`run_no`),
  KEY `idx_cid_cycle` (`cid`, `cycle_key`, `trigger_type`, `attempt`),
  KEY `idx_cid_time` (`cid`, `create_time`),
  KEY `idx_shop_status` (`shopid`, `status`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='计划任务运行记录表';

-- 保留期清理按 create_time 扫描，补独立时间索引避免全表扫描
SET @idx_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_crontab_log' AND INDEX_NAME = 'idx_create_time');
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE `muucmf_crontab_log` ADD KEY `idx_create_time` (`create_time`)',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'muucmf_crontab_run' AND INDEX_NAME = 'idx_create_time');
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE `muucmf_crontab_run` ADD KEY `idx_create_time` (`create_time`)',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `muucmf_crontab_alert_rule` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `scope` varchar(16) NOT NULL DEFAULT 'global' COMMENT 'global/shop/task',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `cid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '任务ID',
  `channels` varchar(255) NOT NULL DEFAULT '' COMMENT '通知渠道',
  `receivers` text COMMENT '接收人配置',
  `threshold` tinyint(2) NOT NULL DEFAULT '1' COMMENT '连续失败阈值',
  `window_minutes` int(11) NOT NULL DEFAULT '30' COMMENT '聚合窗口分钟',
  `cooldown_minutes` int(11) NOT NULL DEFAULT '30' COMMENT '冷却分钟',
  `severity` varchar(16) NOT NULL DEFAULT 'warning' COMMENT '级别',
  `consecutive_failures` int(11) NOT NULL DEFAULT '0' COMMENT '连续失败次数',
  `last_alert_at` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '上次告警时间',
  `last_recover_at` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '上次恢复时间',
  `status` tinyint(2) NOT NULL DEFAULT '1' COMMENT '0禁用1启用',
  `create_time` int(11) UNSIGNED NOT NULL COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_scope` (`scope`, `shopid`, `cid`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='计划任务告警规则表';

CREATE TABLE IF NOT EXISTS `muucmf_crontab_dependency` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shopid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `cid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '当前任务ID',
  `depends_on_cid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '上游任务ID',
  `mode` varchar(16) NOT NULL DEFAULT 'all_success' COMMENT 'all_success/any_success/always',
  `max_wait_minutes` int(11) NOT NULL DEFAULT '60' COMMENT '最长等待分钟',
  `enabled` tinyint(2) NOT NULL DEFAULT '1' COMMENT '0禁用1启用',
  `create_time` int(11) UNSIGNED NOT NULL COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_edge` (`shopid`, `cid`, `depends_on_cid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='计划任务依赖关系表';

CREATE TABLE IF NOT EXISTS `muucmf_crontab_worker` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `worker_id` varchar(100) NOT NULL DEFAULT '' COMMENT 'host_pid',
  `pid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '进程号',
  `host` varchar(100) NOT NULL DEFAULT '' COMMENT '主机名',
  `last_heartbeat_at` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '最后心跳时间',
  `loaded_tasks` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '已加载任务数',
  `config_version` varchar(64) NOT NULL DEFAULT '' COMMENT '任务配置版本',
  `status` tinyint(2) NOT NULL DEFAULT '1' COMMENT '0停止1运行',
  `create_time` int(11) UNSIGNED NOT NULL COMMENT '创建时间',
  `update_time` int(11) UNSIGNED NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_worker` (`worker_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='计划任务调度器心跳表';

-- 历史数据清理任务：按 execute 去重，避免与已有自定义任务 ID 冲突
INSERT INTO `muucmf_crontab` (`shopid`, `title`, `description`, `execute`, `cycle`, `day`, `hour`, `minute`, `status`, `create_time`, `update_time`)
SELECT 0, '计划任务历史数据清理', '按保留期清理执行日志和终态运行记录：日志默认 30 天，运行记录默认 180 天；排队/运行中的记录不删除', 'app\\common\\crontab\\Retention', 'day', 0, 4, 30, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_crontab` WHERE `execute` = 'app\\common\\crontab\\Retention');

INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`)
SELECT m.id, m.title, m.pid, m.sort, m.url, m.hide, m.type, m.tip, m.`group`, m.is_dev, m.icon, m.module
FROM (
  SELECT 'D45BDF8B-BC2F-4698-A98D-34DB1CDE4BFC' AS id, '运行记录' AS title, '9046DAB8-73C9-74CF-B95B-6110A41BF43D' AS pid, 1 AS sort, 'admin/crontab/runs' AS url, 1 AS hide, 0 AS type, '' AS tip, '' AS `group`, 0 AS is_dev, '' AS icon, 'admin' AS module
  UNION ALL SELECT 'B80DFC23-D10A-41C4-8817-1D1B85E9E451', '运行详情', '9046DAB8-73C9-74CF-B95B-6110A41BF43D', 2, 'admin/crontab/rundetail', 1, 0, '', '', 0, '', 'admin'
  UNION ALL SELECT 'A36ABAA1-8EFF-42D4-A5BC-894982829F7E', '立即执行', '9046DAB8-73C9-74CF-B95B-6110A41BF43D', 3, 'admin/crontab/run', 1, 0, '', '', 0, '', 'admin'
  UNION ALL SELECT 'D948D771-DE71-44FD-BB48-EAD5CFF1CE92', '失败补跑', '9046DAB8-73C9-74CF-B95B-6110A41BF43D', 4, 'admin/crontab/runretry', 1, 0, '', '', 0, '', 'admin'
  UNION ALL SELECT 'A54A2239-F302-482C-B277-A3C22670E1BB', '运行概览', '9046DAB8-73C9-74CF-B95B-6110A41BF43D', 5, 'admin/crontab/overview', 1, 0, '', '', 0, '', 'admin'
  UNION ALL SELECT '06EFCB96-76C8-4A90-B674-B6964B90998A', '告警规则', '9046DAB8-73C9-74CF-B95B-6110A41BF43D', 6, 'admin/crontab/alertrule', 1, 0, '', '', 0, '', 'admin'
  UNION ALL SELECT '509AB4EF-D0CF-4455-BC2A-1F9CDE25437D', '依赖配置', '9046DAB8-73C9-74CF-B95B-6110A41BF43D', 7, 'admin/crontab/dependency', 1, 0, '', '', 0, '', 'admin'
) AS m
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_menu` x WHERE x.id = m.id);

-- 收货地址省名归一：PC 旧版地区数据存的是简称或带全角空格的省名，
-- 与后台地区树、运费模板的省名口径不一致。改为单条 CASE 语句一次收敛，
-- WHERE 只命中旧省名或首尾带空格的记录，重复执行不再产生变更（幂等）。
UPDATE `muucmf_address`
SET `pos_province` = CASE TRIM(`pos_province`)
        WHEN '内蒙古' THEN '内蒙古自治区'
        WHEN '黑龙江' THEN '黑龙江省'
        WHEN '广西' THEN '广西壮族自治区'
        WHEN '广西省' THEN '广西壮族自治区'
        WHEN '西藏' THEN '西藏自治区'
        WHEN '西　藏' THEN '西藏自治区'
        WHEN '宁夏' THEN '宁夏回族自治区'
        WHEN '宁　夏' THEN '宁夏回族自治区'
        WHEN '新疆' THEN '新疆维吾尔自治区'
        WHEN '新　疆' THEN '新疆维吾尔自治区'
        WHEN '台湾省' THEN '台湾'
        WHEN '香港特别行政区' THEN '香港'
        WHEN '香　港' THEN '香港'
        WHEN '澳门特别行政区' THEN '澳门'
        WHEN '澳　门' THEN '澳门'
        ELSE TRIM(`pos_province`)
    END
WHERE TRIM(`pos_province`) IN (
        '内蒙古', '黑龙江', '广西', '广西省',
        '西藏', '西　藏', '宁夏', '宁　夏',
        '新疆', '新　疆', '台湾省',
        '香港特别行政区', '香　港', '澳门特别行政区', '澳　门'
    )
    OR `pos_province` <> TRIM(`pos_province`);

-- 队列失败任务表 queue 列宽收敛：MySQL 5.6 默认单索引上限 767 字节，
-- 原 varchar(255) 与 fail_time 组成的 idx_queue_time 达 1025 字节，5.6 建表会报 1071。
-- 队列名实际远小于 100 字符，收敛后索引 405 字节，5.6/5.7/8.0 均可建表。
ALTER TABLE `muucmf_failed_jobs` MODIFY COLUMN `queue` varchar(100) NOT NULL DEFAULT '' COMMENT '队列名';

-- ---------- 队列监控菜单与权限节点（幂等） ----------
-- 页面语义由“消息队列管理”调整为“队列监控”，只做运行态观测与失败任务处置。
UPDATE `muucmf_menu`
SET `title` = '队列监控', `group` = '异步任务', `icon` = 'exchange'
WHERE `id` = 'E400FF60-A02F-1A24-A28F-CF687914B8D3';

INSERT INTO `muucmf_menu` (`id`, `title`, `pid`, `sort`, `url`, `hide`, `type`, `tip`, `group`, `is_dev`, `icon`, `module`)
SELECT m.id, m.title, m.pid, m.sort, m.url, m.hide, m.type, m.tip, m.`group`, m.is_dev, m.icon, m.module
FROM (
  SELECT 'E400FF60-A02F-1A24-A28F-CF687914B8D4' AS id, '队列状态' AS title, 'E400FF60-A02F-1A24-A28F-CF687914B8D3' AS pid, 0 AS sort, 'admin/queue/status' AS url, 1 AS hide, 0 AS type, '' AS tip, '异步任务' AS `group`, 0 AS is_dev, '' AS icon, 'admin' AS module
  UNION ALL SELECT 'E400FF60-A02F-1A24-A28F-CF687914B8D5', '队列任务', 'E400FF60-A02F-1A24-A28F-CF687914B8D3', 1, 'admin/queue/jobs', 1, 0, '', '异步任务', 0, '', 'admin'
  UNION ALL SELECT 'E400FF60-A02F-1A24-A28F-CF687914B8D6', '失败任务', 'E400FF60-A02F-1A24-A28F-CF687914B8D3', 2, 'admin/queue/failed', 1, 0, '', '异步任务', 0, '', 'admin'
  UNION ALL SELECT 'E400FF60-A02F-1A24-A28F-CF687914B8D7', '失败任务重试', 'E400FF60-A02F-1A24-A28F-CF687914B8D3', 3, 'admin/queue/failedretry', 1, 0, '', '异步任务', 0, '', 'admin'
  UNION ALL SELECT 'E400FF60-A02F-1A24-A28F-CF687914B8D8', '失败任务删除', 'E400FF60-A02F-1A24-A28F-CF687914B8D3', 4, 'admin/queue/faileddelete', 1, 0, '', '异步任务', 0, '', 'admin'
) AS m
WHERE NOT EXISTS (SELECT 1 FROM `muucmf_menu` x WHERE x.id = m.id);



-- ---------- 订单超时自动取消：全模块统一 15 分钟口径（幂等） ----------
-- 1) 基础任务改为按分钟扫描（原 hour-n 在 15 分钟口径下最多滞后 1 小时）；
-- 2) 活动模块的独立任务行删除（任务类 app\activity\crontab\OrderTimeout 已移除，统一由基础任务处理）。
UPDATE `muucmf_crontab`
SET `title` = '订单15分钟自动取消',
    `description` = '全模块统一口径：订单下单后15分钟内未支付，系统自动取消并回补库存/释放营销占用与名额（按分钟扫描）',
    `cycle` = 'minute-n', `day` = 0, `hour` = 0, `minute` = 1, `update_time` = UNIX_TIMESTAMP()
WHERE `execute` = 'app\\common\\crontab\\Orders';

DELETE FROM `muucmf_crontab` WHERE `execute` = 'app\\activity\\crontab\\OrderTimeout';

-- ---------- 角色用户支持绑定多个角色类型（幂等） ----------
-- 关联表是唯一事实源；muucmf_author.group_id 保留为主角色类型，旧逻辑不受影响。
CREATE TABLE IF NOT EXISTS `muucmf_author_group_relation` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `author_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '角色用户ID',
  `group_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '角色类型ID',
  `create_time` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '创建时间',
  PRIMARY KEY (`id`) USING BTREE,
  UNIQUE KEY `uk_author_group` (`author_id`,`group_id`) USING BTREE,
  KEY `group_id` (`group_id`) USING BTREE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='角色用户-角色类型关联表' ROW_FORMAT=COMPACT;

INSERT IGNORE INTO `muucmf_author_group_relation` (`author_id`, `group_id`, `create_time`)
SELECT `id`, `group_id`, `create_time` FROM `muucmf_author` WHERE `group_id` > 0;
