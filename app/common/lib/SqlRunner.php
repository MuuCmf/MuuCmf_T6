<?php
namespace app\common\lib;

use think\facade\Db;

/**
 * 统一 SQL 执行器。
 *
 * 安装（install.sql）、升级（upgrade.sql）、卸载（uninstall.sql）三处过去各写一套切分与执行逻辑，
 * 差异导致「同一份 SQL 在不同入口表现不同」：安装只认 CREATE TABLE 与 INSERT INTO、
 * 卸载只对 DROP TABLE 做前缀改写。这里收敛为一份实现：
 *
 * - 切分交给 SqlFile（引号/注释感知的状态机），不再按 ";\n" 粗切；
 * - 表前缀按反引号标识符统一改写，DROP / DELETE / UPDATE / INSERT 一视同仁；
 * - 错误分三类：预期内幂等冲突（跳过）、可继续的失败（记录）、安装期致命失败（抛出中止）；
 * - 单条失败绝不静默。
 *
 * 三种模式：
 * - install   结构必须建齐，非幂等错误立即抛出（SqlRunnerException）；
 * - upgrade   跨版本累积 SQL，单条失败记录后继续，结果交给调用方回传前端；
 * - uninstall 清理尽可能做完，单条失败记录后继续，避免删表半途而废。
 */
class SqlRunner
{
    const MODE_INSTALL = 'install';
    const MODE_UPGRADE = 'upgrade';
    const MODE_UNINSTALL = 'uninstall';

    /** @var string SQL 文件里书写的默认表前缀 */
    protected $defaultPrefix = 'muucmf_';

    /** @var string 当前站点实际表前缀 */
    protected $targetPrefix = 'muucmf_';

    /** @var string 执行模式 */
    protected $mode = self::MODE_INSTALL;

    /** @var array 按语句类型跳过，例如 ['DROP TABLE']（卸载「保留数据」以外的特殊场景） */
    protected $skipTypes = [];

    /** @var bool 安装模式是否把 INSERT INTO 改写为 INSERT IGNORE INTO（与旧安装行为一致） */
    protected $rewriteInsertIgnore = false;

    /** @var array 最近一次执行结果 */
    protected $result = [];

    /** @var string 日志上下文（应用名 / 版本），仅用于错误信息前缀 */
    protected $context = '';

    public function __construct($mode = self::MODE_INSTALL, array $options = [])
    {
        $this->mode = $mode;
        if (isset($options['default_prefix'])) {
            $this->defaultPrefix = (string) $options['default_prefix'];
        }
        if (isset($options['target_prefix'])) {
            $this->targetPrefix = (string) $options['target_prefix'];
        }
        if (!empty($options['skip_types']) && is_array($options['skip_types'])) {
            $this->skipTypes = array_values($options['skip_types']);
        }
        if (isset($options['context'])) {
            $this->context = (string) $options['context'];
        }
        if (array_key_exists('rewrite_insert_ignore', $options)) {
            $this->rewriteInsertIgnore = (bool) $options['rewrite_insert_ignore'];
        } else {
            // 默认只用回旧安装行为：安装脚本里的 INSERT INTO 在旧实现中都会被改写成 INSERT IGNORE，
            // 保留这一差异最小的语义，避免「保留数据卸载后重装」在无唯一键的配置表里插出重复行
            $this->rewriteInsertIgnore = $this->mode === self::MODE_INSTALL;
        }
    }

    /**
     * 执行一个 SQL 文件
     *
     * @param  string $file
     * @return array 执行结果
     */
    public function runFile($file)
    {
        if (!is_file($file)) {
            throw new SqlRunnerException('SQL 文件不存在：' . $file);
        }
        $content = (string) file_get_contents($file);
        return $this->runContent($content);
    }

    /**
     * 执行一段 SQL 文本
     *
     * @param  string $content
     * @return array
     */
    public function runContent($content)
    {
        $replace = [];
        if ($this->defaultPrefix !== '' && $this->targetPrefix !== ''
            && $this->defaultPrefix !== $this->targetPrefix) {
            $replace[$this->defaultPrefix] = $this->targetPrefix;
        }
        $statements = SqlFile::parseSql((string) $content, false, $replace);
        return $this->runStatements($statements);
    }

    /**
     * 执行语句列表
     *
     * @param  array $statements
     * @return array
     */
    public function runStatements(array $statements)
    {
        $this->result = [
            'total'    => count($statements),
            'executed' => 0,
            'skipped'  => 0,
            'failed'   => 0,
            'errors'   => [],
            'skips'    => [],
            'types'    => [],
        ];

        foreach ($statements as $s) {
            $s = trim((string) $s);
            if ($s === '') {
                $this->result['total']--;
                continue;
            }
            $type = self::statementType($s);
            if ($type !== '') {
                $this->result['types'][$type] = ($this->result['types'][$type] ?? 0) + 1;
            }
            if ($type !== '' && in_array($type, $this->skipTypes, true)) {
                $this->recordSkip($s, '按类型跳过（' . $type . '）');
                continue;
            }
            if ($this->rewriteInsertIgnore && $type === 'INSERT') {
                $s = self::rewriteInsertIgnore($s);
            }
            try {
                @Db::execute($s);
                $this->result['executed']++;
            } catch (\Throwable $e) {
                $msg = (string) $e->getMessage();
                if (self::isIdempotentError($msg, $s)) {
                    // 结构已存在、数据已写入、删除目标已不存在：属预期内路径，不计失败
                    $this->recordSkip($s, '幂等冲突：' . $msg);
                    continue;
                }
                $this->result['failed']++;
                $this->result['errors'][] = ['sql' => $s, 'msg' => $msg];
                if ($this->mode === self::MODE_INSTALL) {
                    throw new SqlRunnerException(
                        $this->prefixMessage('安装 SQL 执行失败：' . $msg),
                        $s,
                        $this->result,
                        0,
                        $e
                    );
                }
            }
        }

        return $this->result;
    }

    public function getResult()
    {
        return $this->result;
    }

    protected function recordSkip($sql, $reason)
    {
        $this->result['skipped']++;
        $this->result['skips'][] = ['sql' => $sql, 'reason' => $reason];
    }

    protected function prefixMessage($message)
    {
        return $this->context === '' ? $message : '[' . $this->context . '] ' . $message;
    }

    /**
     * 语句类型（取前两个关键词，DDL 用两段以便识别 DROP TABLE / CREATE TABLE）
     *
     * @param  string $sql
     * @return string
     */
    public static function statementType($sql)
    {
        $sql = self::stripLeadingComments($sql);
        if ($sql === '') {
            return '';
        }
        if (!preg_match('/^([A-Za-z]+)(?:\s+([A-Za-z]+))?/', $sql, $m)) {
            return '';
        }
        $first = strtoupper($m[1]);
        $second = isset($m[2]) ? strtoupper($m[2]) : '';
        $two_word = ['CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME'];
        if ($second !== '' && in_array($first, $two_word, true)) {
            return $first . ' ' . $second;
        }
        return $first;
    }

    /**
     * 去掉语句开头的空白与注释
     *
     * 与 Upgrade::stripLeadingComments 同一套规则；独立成静态方法以便升级链路复用，
     * 避免「安装认得出、升级认不出」的二次漂移。
     *
     * @param  string $sql
     * @return string
     */
    public static function stripLeadingComments($sql)
    {
        $sql = ltrim((string) $sql);
        $guard = 0;
        while ($sql !== '' && $guard++ < 100) {
            if (strncmp($sql, '--', 2) === 0 || strncmp($sql, '#', 1) === 0) {
                $pos = strpos($sql, "\n");
                if ($pos === false) {
                    return '';
                }
                $sql = ltrim(substr($sql, $pos + 1));
                continue;
            }
            if (strncmp($sql, '/*', 2) === 0) {
                $pos = strpos($sql, '*/');
                if ($pos === false) {
                    return '';
                }
                $sql = ltrim(substr($sql, $pos + 2));
                continue;
            }
            break;
        }
        return $sql;
    }

    /**
     * 把首条 INSERT INTO 改写为 INSERT IGNORE INTO
     *
     * 与旧安装实现 `str_replace('INSERT INTO', 'INSERT IGNORE INTO')` 等价，但只改第一个关键词：
     * 旧写法会把字符串字面量里的 "INSERT INTO" 一并替换，这里避免该类误伤。
     *
     * @param  string $sql
     * @return string
     */
    public static function rewriteInsertIgnore($sql)
    {
        $sql = (string) $sql;
        if (!preg_match('/INSERT\s+INTO/i', $sql) || preg_match('/INSERT\s+IGNORE\s+INTO/i', $sql)) {
            return $sql;
        }
        return (string) preg_replace('/INSERT\s+INTO/i', 'INSERT IGNORE INTO', $sql, 1);
    }

    /**
     * 判断 SQL 失败是否属于预期内的幂等冲突
     *
     * 规则与升级链路保持一致：重复数据仅 INSERT 视为幂等（UPDATE 撞唯一键说明预期更新未生效，要上报）；
     * 「表不存在」仅 DROP TABLE 视为幂等。
     *
     * @param  string $message
     * @param  string $sql
     * @return bool
     */
    public static function isIdempotentError($message, $sql = '')
    {
        $message = (string) $message;
        if ($message === '') {
            return false;
        }
        $sql = self::stripLeadingComments($sql);

        if (preg_match('/Duplicate entry/i', $message)) {
            return (bool) preg_match('/^INSERT\s/i', $sql);
        }
        if (preg_match('/Duplicate column name|Duplicate key name|already exists/i', $message)) {
            return true;
        }
        if (preg_match("/Check that column\\/key exists|Can't DROP/i", $message)) {
            return true;
        }
        if (preg_match("/Unknown table|doesn't exist|does not exist/i", $message)
            && preg_match('/^DROP\s+TABLE/i', $sql)) {
            return true;
        }
        return false;
    }
}
