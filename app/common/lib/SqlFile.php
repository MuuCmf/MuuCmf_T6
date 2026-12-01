<?php
namespace app\common\lib;

class SqlFile
{
    /**
     * 从sql文件获取纯sql语句
     * @param  string $sql_file sql文件路径
     * @param  bool $string 如果为真，则只返回一条sql语句，默认以数组形式返回
     * @param  array $replace 替换前缀，如：['my_' => 'me_']，表示将表前缀"my_"替换成"me_"
     *         这种前缀替换方法不一定准确，比如正常内容内有跟前缀相同的字符，也会被替换
     * @return mixed
     */
    public static function getSqlFromFile($sql_file = '', $string = false, $replace = [])
    {
        if (!file_exists($sql_file)) {
            return false;
        }

        // 读取sql文件内容
        $handle = self::read_file($sql_file);
        // 分割语句
        $handle = self::parseSql($handle, $string, $replace);

        return $handle;
    }

    /**
     * 分割sql语句
     *
     * 注意：不能按 ";\n" 直接 explode。upgrade.sql 中存在
     * `PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;` 这类同一行写多条语句的写法，
     * 按行切割会把三条语句拼成一条“多语句查询”，而 ThinkPHP 的 PDO 连接固定
     * PDO::ATTR_EMULATE_PREPARES = false，多语句会直接报 1064；升级流程逐条 try-catch 吞异常，
     * 表现为「升级成功但 SQL 没生效」。这里按引号/注释感知的状态机逐字符切分，字符串和注释里的分号不切。
     *
     * @param  string $content sql内容
     * @param  bool $string 如果为真，则只返回第一条sql语句，默认以数组形式返回
     * @param  array $replace 替换前缀，如：['my_' => 'me_']，表示将表前缀"my_"替换成"me_"
     * @return array|string 除去注释之后的sql语句数组或一条语句
     */
    public static function parseSql($content = '', $string = false, $replace = [])
    {
        $sql = str_replace(["\r\n", "\r"], "\n", (string) $content);

        if (!empty($replace)) {
            //替换表前缀
            $orginal_prefix = array_key_first($replace);
            $replace_prefix = $replace[$orginal_prefix];
            $sql = str_replace(" `{$orginal_prefix}", " `{$replace_prefix}", $sql);
        }

        $statements = self::splitStatements($sql);

        return $string ? (string) ($statements[0] ?? '') : $statements;
    }

    /**
     * 按分号切分语句（引号、行注释、块注释内的分号不切）
     *
     * @param  string $sql 归一化换行后的 sql 内容
     * @return array 可执行语句列表（自动丢弃空语句与纯注释片段）
     */
    private static function splitStatements($sql)
    {
        $statements = [];
        $current = '';
        // 当前片段是否含可执行内容（纯注释/空白的片段不交给数据库执行）
        $has_code = false;
        $length = strlen($sql);
        $quote = '';
        $in_line_comment = false;
        $in_block_comment = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            // 行注释内：保留原文，直到换行结束
            if ($in_line_comment) {
                $current .= $char;
                if ($char === "\n") {
                    $in_line_comment = false;
                }
                continue;
            }

            // 块注释内：保留原文，直到 */
            if ($in_block_comment) {
                $current .= $char;
                if ($char === '*' && $next === '/') {
                    $current .= '/';
                    $i++;
                    $in_block_comment = false;
                }
                continue;
            }

            // 字符串/反引号标识符内：处理反斜杠转义与重复引号
            if ($quote !== '') {
                $current .= $char;
                if ($char === '\\' && $quote !== '`' && $next !== '') {
                    $current .= $next;
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        $current .= $next;
                        $i++;
                        continue;
                    }
                    $quote = '';
                }
                continue;
            }

            // 行注释起点：-- 后必须跟空白/控制符；# 直接到行尾
            if (($char === '-' && $next === '-'
                    && ($i + 2 >= $length || $sql[$i + 2] === ' ' || $sql[$i + 2] === "\t" || $sql[$i + 2] === "\n"))
                || $char === '#') {
                $in_line_comment = true;
                $current .= $char;
                continue;
            }

            // 块注释起点
            if ($char === '/' && $next === '*') {
                $in_block_comment = true;
                $current .= $char;
                continue;
            }

            // 引号起点
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $has_code = true;
                $current .= $char;
                continue;
            }

            // 顶层分号：切分语句
            if ($char === ';') {
                if ($has_code) {
                    $statements[] = trim($current);
                }
                $current = '';
                $has_code = false;
                continue;
            }

            if (!ctype_space($char)) {
                $has_code = true;
            }
            $current .= $char;
        }

        // 最后一条语句（文件末尾可能没有分号）
        if ($has_code) {
            $statements[] = trim($current);
        }

        return $statements;
    }

    /**
     * 读取文件内容
     * @param  string $filename 文件名
     * @return string 文件内容
     */
    public static function read_file($filename) {
        $content = '';
        if(function_exists('file_get_contents')) {
            @$content = file_get_contents($filename);
        } else {
            if(@$fp = fopen($filename, 'r')) {
                @$content = fread($fp, filesize($filename));
                @fclose($fp);
            }
        }
        return $content;
    }
}

