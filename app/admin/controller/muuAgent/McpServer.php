<?php

namespace app\admin\controller\muuAgent;

use app\admin\controller\Admin;
use app\common\service\MuuAgent;

/**
 * @title MCP Server管理接口
 * @package app\admin\controller\muuAgent
 *
 * 通过 MuuAgent 中台管理端接口管理 MCP Server
 * 支持三种传输协议：HTTP、SSE、STDIO
 */
class McpServer extends Admin
{
    /** @var MuuAgent MuuAgent 中台客户端 */
    protected MuuAgent $muuAgent;

    public function __construct()
    {
        parent::__construct();
        $this->muuAgent = new MuuAgent();
    }

    /**
     * 获取 MCP Server 列表（分页）
     *
     * @return mixed 返回MCP Server列表数据
     */
    public function list()
    {
        $page         = (int)input('get.page', 1, 'intval');           // 页码，从1开始
        $pageSize     = (int)input('get.page_size', 10, 'intval');     // 每页条数
        // 钳制到中台 DTO 允许范围（QueryMcpServerDto 校验 pageSize 最大 100）
        $pageSize     = min(max($pageSize, 1), 100);
        $enabled      = input('get.enabled', '');                      // 是否启用筛选（''/true/false/'true'/'false'/'1'/'0'）
        $healthStatus = (string)input('get.health_status', '', 'text'); // 健康状态筛选
        $transport    = (string)input('get.transport', '', 'text');    // 传输协议筛选

        $data = [
            'page'     => $page,
            'pageSize' => $pageSize,
            // 注意：管理端接口不需要传递 appCode，它通过 OAuth Token 自动识别应用；
            // 若按扩展配置 appCode 过滤，中台会硬过滤（仅返回该 appCode 数据），公共/其它资源不可见
        ];

        // enabled 支持布尔 true/false 与字符串 'true'/'false'/'1'/'0'，避免 false 被 (string) 转空串而丢失筛选
        if ($enabled !== '' && $enabled !== null) {
            $data['enabled'] = $enabled === true || $enabled === 'true' || $enabled === '1';
        }
        if (!empty($healthStatus)) {
            $data['healthStatus'] = $healthStatus;
        }
        if (!empty($transport)) {
            $data['transport'] = $transport;
        }

        try {
            $result = $this->muuAgent->callAdmin('GET', '/api/admin/mcp-server', $data);
            return $this->success('请求成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 获取 MCP Server 详情
     *
     * @return mixed 返回MCP Server详情数据
     */
    public function detail()
    {
        $id = (string)input('get.id', '', 'text');  // MCP Server ID

        if (empty($id)) {
            return $this->error('MCP Server ID 不能为空');
        }

        try {
            $result = $this->muuAgent->callAdmin('GET', '/api/admin/mcp-server/' . $id);
            return $this->success('请求成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 创建 MCP Server
     *
     * @return mixed 返回创建结果
     */
    public function create()
    {
        $name        = (string)input('post.name', '', 'text');        // MCP Server名称（唯一标识）
        $displayName = (string)input('post.displayName', '', 'text'); // 显示名称
        $description = (string)input('post.description', '', 'text'); // 描述
        $transport   = (string)input('post.transport', 'http', 'text'); // 传输协议（http/sse/stdio）
        $url         = (string)input('post.url', '', 'text');        // HTTP/SSE端点地址
        $command     = (string)input('post.command', '', 'text');    // stdio命令
        $args        = input('post.args', '', 'text');              // stdio参数（JSON数组，兼容数组与JSON字符串）
        $env         = input('post.env', '', 'text');               // 环境变量（JSON对象，兼容数组与JSON字符串）
        $apiKey      = (string)input('post.apiKey', '', 'text');    // API密钥
        $timeout     = (int)input('post.timeout', 30000, 'intval');  // 超时时间（毫秒）
        $enabled     = $this->parseBool(input('post.enabled'), true); // 是否启用
        $tools       = input('post.tools', '', 'text');             // 允许的工具列表（JSON数组，兼容数组与JSON字符串）
        $metadata    = input('post.metadata', '', 'text');          // 扩展元数据（JSON对象，兼容数组与JSON字符串）

        if (empty($name)) {
            return $this->error('MCP Server 名称不能为空');
        }

        // 验证名称格式
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $name)) {
            return $this->error('名称必须以字母开头，只能包含字母、数字、下划线和连字符');
        }

        // 验证传输协议必填字段
        if ($transport === 'http' || $transport === 'sse') {
            if (empty($url)) {
                return $this->error('HTTP/SSE 协议需要提供端点地址');
            }
        } elseif ($transport === 'stdio') {
            if (empty($command)) {
                return $this->error('STDIO 协议需要提供命令');
            }
        }

        $data = [
            'name'      => $name,
            'transport' => $transport,
            'timeout'   => $timeout,
            'enabled'   => $enabled,
            'appCode'   => $this->muuAgent->getAppCode(), // 从扩展配置自动获取
        ];

        // 可选参数
        if (!empty($displayName)) {
            $data['displayName'] = $displayName;
        }
        if (!empty($description)) {
            $data['description'] = $description;
        }
        if (!empty($url)) {
            $data['url'] = $url;
        }
        if (!empty($command)) {
            $data['command'] = $command;
        }
        if (!empty($args)) {
            $data['args'] = $this->parseJsonField($args);
        }
        if (!empty($env)) {
            $data['env'] = $this->parseJsonField($env);
        }
        if (!empty($apiKey)) {
            $data['apiKey'] = $apiKey;
        }
        if (!empty($tools)) {
            $data['tools'] = $this->parseJsonField($tools);
        }
        if (!empty($metadata)) {
            $data['metadata'] = $this->parseJsonField($metadata);
        }

        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server', $data);
            return $this->success('创建成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 更新 MCP Server
     *
     * @return mixed 返回更新结果
     */
    public function edit()
    {
        $id          = (string)input('post.id', '', 'text');         // MCP Server ID
        $displayName = (string)input('post.displayName', '', 'text'); // 显示名称
        $description = (string)input('post.description', '', 'text'); // 描述
        $transport   = (string)input('post.transport', '', 'text');  // 传输协议
        $url         = (string)input('post.url', '', 'text');        // HTTP/SSE端点地址
        $command     = (string)input('post.command', '', 'text');    // stdio命令
        $args        = input('post.args', '', 'text');              // stdio参数（JSON数组，兼容数组与JSON字符串）
        $env         = input('post.env', '', 'text');               // 环境变量（JSON对象，兼容数组与JSON字符串）
        $apiKey      = input('post.apiKey', null);                   // API密钥（传null清空）
        $timeout     = (int)input('post.timeout', 0, 'intval');      // 超时时间（毫秒）
        $enabled     = $this->parseBool(input('post.enabled')); // 是否启用
        $tools       = input('post.tools', '', 'text');             // 允许的工具列表（JSON数组，兼容数组与JSON字符串）
        $metadata    = input('post.metadata', '', 'text');          // 扩展元数据（JSON对象，兼容数组与JSON字符串）

        if (empty($id)) {
            return $this->error('MCP Server ID 不能为空');
        }

        // 公共 MCP Server（app_code 为 null）为全局共享资源，禁止通过 php_server 编辑
        try {
            $detail = $this->muuAgent->callAdmin('GET', '/api/admin/mcp-server/' . $id);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
        if (empty($detail['appCode'])) {
            return $this->error('公共 MCP Server（appCode 为 null）禁止编辑，请在中台管理后台操作');
        }

        $data = [];

        // 更新参数（可选）
        if (!empty($displayName)) {
            $data['displayName'] = $displayName;
        }
        if (!empty($description)) {
            $data['description'] = $description;
        }
        if (!empty($transport)) {
            $data['transport'] = $transport;
        }
        if (!empty($url)) {
            $data['url'] = $url;
        }
        if (!empty($command)) {
            $data['command'] = $command;
        }
        if (!empty($args)) {
            $data['args'] = $this->parseJsonField($args);
        }
        if (!empty($env)) {
            $data['env'] = $this->parseJsonField($env);
        }
        if (isset($apiKey)) {
            $data['apiKey'] = $apiKey;
        }
        if ($timeout > 0) {
            $data['timeout'] = $timeout;
        }
        if (isset($enabled)) {
            $data['enabled'] = $enabled;
        }
        if (!empty($tools)) {
            $data['tools'] = $this->parseJsonField($tools);
        }
        if (!empty($metadata)) {
            $data['metadata'] = $this->parseJsonField($metadata);
        }

        try {
            $result = $this->muuAgent->callAdmin('PUT', '/api/admin/mcp-server/' . $id, $data);
            return $this->success('更新成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 删除 MCP Server
     *
     * @return mixed 返回删除结果
     */
    public function del()
    {
        $id = (string)input('post.id', '', 'text');  // MCP Server ID

        if (empty($id)) {
            return $this->error('MCP Server ID 不能为空');
        }

        // 公共 MCP Server（app_code 为 null）禁止删除
        try {
            $detail = $this->muuAgent->callAdmin('GET', '/api/admin/mcp-server/' . $id);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
        if (empty($detail['appCode'])) {
            return $this->error('公共 MCP Server（appCode 为 null）禁止删除，请在中台管理后台操作');
        }

        try {
            $result = $this->muuAgent->callAdmin('DELETE', '/api/admin/mcp-server/' . $id);
            return $this->success('删除成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 导入 MCP Server（支持 Claude Desktop 配置格式）
     *
     * @return mixed 返回导入结果
     */
    public function import()
    {
        $mcpServers = (string)input('post.mcp_servers', '', 'text'); // Claude Desktop配置格式（JSON）

        if (empty($mcpServers)) {
            return $this->error('MCP Server 配置不能为空');
        }

        $data = [
            'mcpServers' => is_string($mcpServers) ? json_decode($mcpServers, true) : $mcpServers,
        ];

        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/import', $data);
            return $this->success('导入成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 发现 MCP Server 工具
     *
     * @return mixed 返回工具列表
     */
    public function discoverTools()
    {
        $serverId  = (string)input('post.serverId', '', 'text');    // MCP Server ID（可选）
        $transport = (string)input('post.transport', 'http', 'text'); // 传输协议
        $url       = (string)input('post.url', '', 'text');          // HTTP/SSE端点地址
        $command   = (string)input('post.command', '', 'text');      // stdio命令
        $args      = input('post.args', '', 'text');                 // stdio参数（JSON数组，兼容数组与JSON字符串）
        $env       = input('post.env', '', 'text');                  // 环境变量（JSON对象，兼容数组与JSON字符串）
        $apiKey    = (string)input('post.apiKey', '', 'text');      // API密钥
        $timeout   = (int)input('post.timeout', 30000, 'intval');    // 超时时间（毫秒）

        $data = [
            'transport' => $transport,
            'timeout'   => $timeout,
        ];

        if (!empty($serverId)) {
            $data['serverId'] = $serverId;
        }
        if (!empty($url)) {
            $data['url'] = $url;
        }
        if (!empty($command)) {
            $data['command'] = $command;
        }
        if (!empty($args)) {
            $data['args'] = $this->parseJsonField($args);
        }
        if (!empty($env)) {
            $data['env'] = $this->parseJsonField($env);
        }
        if (!empty($apiKey)) {
            $data['apiKey'] = $apiKey;
        }

        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/discover', $data);
            return $this->success('发现成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 同步 MCP Server 工具
     *
     * @return mixed 返回同步结果
     */
    public function syncTools()
    {
        $id = (string)input('post.id', '', 'text');  // MCP Server ID

        if (empty($id)) {
            return $this->error('MCP Server ID 不能为空');
        }

        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/' . $id . '/sync');
            return $this->success('同步成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 测试 MCP Server 连接
     *
     * @return mixed 返回测试结果
     */
    public function testConnection()
    {
        $serverId  = (string)input('post.serverId', '', 'text');    // MCP Server ID（可选）
        $transport = (string)input('post.transport', 'http', 'text'); // 传输协议
        $url       = (string)input('post.url', '', 'text');          // HTTP/SSE端点地址
        $command   = (string)input('post.command', '', 'text');      // stdio命令
        $args      = input('post.args', '', 'text');                 // stdio参数（JSON数组，兼容数组与JSON字符串）
        $env       = input('post.env', '', 'text');                  // 环境变量（JSON对象，兼容数组与JSON字符串）
        $apiKey    = (string)input('post.apiKey', '', 'text');      // API密钥
        $toolName  = (string)input('post.toolName', '', 'text');    // 工具名称（可选）
        $params    = input('post.params', '', 'text');               // 工具参数（JSON对象，兼容数组与JSON字符串）
        $timeout   = (int)input('post.timeout', 30000, 'intval');    // 超时时间（毫秒）

        $data = [
            'transport' => $transport,
            'timeout'   => $timeout,
        ];

        if (!empty($serverId)) {
            $data['serverId'] = $serverId;
        }
        if (!empty($url)) {
            $data['url'] = $url;
        }
        if (!empty($command)) {
            $data['command'] = $command;
        }
        if (!empty($args)) {
            $data['args'] = $this->parseJsonField($args);
        }
        if (!empty($env)) {
            $data['env'] = $this->parseJsonField($env);
        }
        if (!empty($apiKey)) {
            $data['apiKey'] = $apiKey;
        }
        if (!empty($toolName)) {
            $data['toolName'] = $toolName;
        }
        if (!empty($params)) {
            $data['params'] = $this->parseJsonField($params);
        }

        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/test', $data);
            return $this->success('测试成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 测试已注册的 MCP Server 连接
     *
     * @return mixed 返回测试结果
     */
    public function testConnectionById()
    {
        $id = (string)input('post.id', '', 'text');  // MCP Server ID

        if (empty($id)) {
            return $this->error('MCP Server ID 不能为空');
        }

        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/' . $id . '/test');
            return $this->success('测试成功', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 健康检查所有 MCP Server
     *
     * @return mixed 返回健康状态
     */
    public function healthCheck()
    {
        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/health-check');
            return $this->success('检查完成', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * 解析 JSON 字段
     * @description 前端表单编码提交可能与旧缓存页面不同：新版本提交 JSON 字符串，
     *              旧版本会被 axios 展开成 env[K]、tools[] 的表单数组；这里两种都接受，
     *              避免数组被 (string) 转成 "Array" 后 json_decode 失败而落成 null
     * @param mixed $value 原始提交值
     * @return mixed 解析后的数组/对象；非法 JSON 返回 null
     */
    private function parseJsonField($value)
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || '' === $value) {
            return null;
        }
        $decoded = json_decode($value, true);
        return JSON_ERROR_NONE === json_last_error() ? $decoded : null;
    }

    /**
     * 刷新 MCP Server 缓存
     *
     * @return mixed 返回刷新结果
     */
    public function refreshCache()
    {
        try {
            $result = $this->muuAgent->callAdmin('POST', '/api/admin/mcp-server/refresh-cache');
            return $this->success('缓存已刷新', $result);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
    }
}