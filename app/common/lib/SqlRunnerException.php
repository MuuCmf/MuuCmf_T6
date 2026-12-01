<?php
namespace app\common\lib;

/**
 * SQL 执行器异常。
 *
 * 安装模式遇到非幂等错误时抛出，携带已执行结果与失败语句，
 * 便于调用方整体回滚并向用户展示「第几条失败、失败原因」。
 */
class SqlRunnerException extends \RuntimeException
{
    /** @var array 执行结果（executed / skipped / failed / errors ...） */
    protected $result = [];

    /** @var string 失败语句 */
    protected $sql = '';

    public function __construct($message = '', $sql = '', array $result = [], $code = 0, \Throwable $previous = null)
    {
        $this->sql = (string) $sql;
        $this->result = $result;
        parent::__construct((string) $message, (int) $code, $previous);
    }

    public function getResult()
    {
        return $this->result;
    }

    public function getSql()
    {
        return $this->sql;
    }
}
