<?php

return [
    'rules' => '每台服务器的规则数',
    'rules_help' => '0 表示不另设上限。Automation 设置中的数量始终有效，取较小值。',
    'actions' => '新规则可以执行的操作',
    'actions_help' => '已包含某步骤的规则会保留该步骤。',
    'actions.command' => '发送命令',
    'actions.message' => '向玩家发消息',
    'actions.start' => '启动服务器',
    'actions.stop' => '停止服务器',
    'actions.restart' => '重启服务器',
    'actions.backup' => '创建备份',
    'actions.files' => '删除旧文件',
    'actions.web' => '请求网页地址',
    'actions.mail' => '发送邮件',
    'console' => '响应控制台内容的规则',
    'console_help' => '新规则可在控制台出现某行时启动。',
    'closing.rules' => '已有规则会保留，但关闭期间不会启动。',
];
