<?php

return [
    'think\exception\Handle'       => '\\app\\common\\exception\\ExceptionHandle',
    // 覆盖队列 Worker：pcntl 函数被 disable_functions 禁用时不再误调用
    'think\queue\Worker'           => '\\app\\common\\queue\\Worker',
];