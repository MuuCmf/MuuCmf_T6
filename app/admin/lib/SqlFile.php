<?php
namespace app\admin\lib;

/**
 * 兼容壳。
 *
 * 实现已迁移到 app\common\lib\SqlFile：common 层的 Module 模型也要用同一个切分器，
 * 而 common 不能反向依赖 admin，所以实现下沉，admin 侧保留本类以兼容既有引用
 * （Upgrade.php 与 tests/*）。
 */
class SqlFile extends \app\common\lib\SqlFile
{
}
