-- -----------------------------
-- 表结构 `muucmf_articles_articles`
-- -----------------------------
CREATE TABLE IF NOT EXISTS `muucmf_articles_articles` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `shopid` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `title` varchar(50) NOT NULL COMMENT '标题',
  `keywords` varchar(255) NOT NULL DEFAULT '' COMMENT '关键字，多个用,分割',
  `description` varchar(200) NOT NULL COMMENT '描述',
  `category_id` int(11) unsigned NOT NULL COMMENT '分类ID',
  `cover` varchar(255) NOT NULL DEFAULT '' COMMENT '封面',
  `content` mediumtext COMMENT '内容',
  `status` tinyint(2) NOT NULL DEFAULT '0' COMMENT '状态',
  `sort` int(5) NOT NULL DEFAULT '0' COMMENT '排序',
  `position` int(4) NOT NULL DEFAULT '0' COMMENT '定位，展示位',
  `view` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '阅读量',
  `f_view` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '自定义浏览量',
  `comment` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '评论量',
  `favorites` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '收藏量',
  `f_favorites` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '自定义收藏量',
  `support` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '点赞量',
  `f_support` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '自定义点赞量',
  `source` varchar(200) DEFAULT NULL COMMENT '来源url',
  `reason` varchar(100) DEFAULT NULL COMMENT '审核失败原因',
  `author_id` int(11) unsigned DEFAULT '0' COMMENT '创作者ID',
  `create_time` int(11) unsigned NOT NULL COMMENT '创建时间',
  `update_time` int(11) unsigned NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`) USING BTREE
) ENGINE=MyISAM AUTO_INCREMENT=100 DEFAULT CHARSET=utf8 ROW_FORMAT=DYNAMIC COMMENT='文章';


-- -----------------------------
-- 表结构 `muucmf_articles_category`
-- -----------------------------
CREATE TABLE IF NOT EXISTS `muucmf_articles_category` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT COMMENT '自增ID',
  `shopid` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '店铺ID',
  `title` varchar(32) NOT NULL COMMENT '标题',
  `description` varchar(200) NOT NULL DEFAULT '' COMMENT '描述',
  `cover` varchar(256) NOT NULL COMMENT '图标',
  `pid` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '上级分类ID',
  `can_post` tinyint(4) NOT NULL DEFAULT '0' COMMENT '前台可投稿',
  `need_audit` tinyint(4) NOT NULL DEFAULT '0' COMMENT '前台投稿是否需要审核',
  `sort` tinyint(4) unsigned NOT NULL DEFAULT '0' COMMENT '排序',
  `status` tinyint(4) NOT NULL DEFAULT '0' COMMENT '状态',
  `create_time` int(11) unsigned NOT NULL COMMENT '创建时间',
  `update_time` int(11) unsigned NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`) USING BTREE
) ENGINE=MyISAM AUTO_INCREMENT=15 DEFAULT CHARSET=utf8 ROW_FORMAT=DYNAMIC COMMENT='文章分类';


-- -----------------------------
-- 表结构 `muucmf_articles_config`
-- -----------------------------
CREATE TABLE IF NOT EXISTS `muucmf_articles_config` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT COMMENT '店铺ID',
  `shopid` int(10) unsigned NOT NULL DEFAULT '0',
  `comment` text COMMENT '评论配置数据，json格式',
  `status` tinyint(2) NOT NULL DEFAULT '0' COMMENT '店铺状态',
  `close_desc` varchar(255) NOT NULL DEFAULT '' COMMENT '应用关闭时的描述',
  `create_time` int(11) unsigned NOT NULL COMMENT '创建时间',
  `update_time` int(11) unsigned NOT NULL COMMENT '更新时间',
  PRIMARY KEY (`id`) USING BTREE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8 ROW_FORMAT=COMPACT COMMENT='店铺表配置表';

-- 后台菜单：与 guide.json 保持一致（安装时已由 guide.json 导入，此处 INSERT 由安装器转为 INSERT IGNORE）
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

