<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 字段级与场景错误文案（domain=error_detail）。
return [
    'announcement_id_invalid' => '公告编号不正确',
    'boolean_invalid' => '取值必须是 true 或 false',
    'field_invalid' => '填写不正确',
    'field_required' => '这一项需要填写',
    'field_format_invalid' => '格式不正确',
    'string_invalid' => '必须是字符串',
    'cursor_invalid' => '分页游标不正确，请回到第一页重新查看',
    'cursor_legacy_param' => '游标分页不能混用旧分页参数',
    'cursor_not_configured' => '游标分页还没配置好，请稍后再试',
    'page_too_deep_use_cursor' => '页数太深了，请改用游标分页继续查看',
    'pagination_invalid' => 'pagination 只能是 cursor 或 offset',
    'dynamic_filter_unsupported' => '请使用登记的查询参数',
    'enum_values' => '取值必须是 {{values}}',
    'min_value' => '不能小于 {{min}}',
    'like_not_allowed' => '不支持模糊查询',
    'query_field_not_allowed' => '这个查询字段不支持',
    'file_id_invalid' => '文件编号不正确',
    'file_multiple' => '一次只能上传一个文件',
    'file_required' => '请使用 file 字段上传文件',
    'file_unreadable' => '无法读取上传文件',
    'file_upload_incomplete' => '上传未完成',
    'file_usage_invalid' => '用途标识格式应为 类型:编号',
    'file_kind_invalid' => '文件类型不正确',
    'integer_invalid' => '必须是整数',
    'integer_range_invalid' => '取值超出允许范围',
    'integer_between' => '必须在 {{min}} 到 {{max}} 之间',
    'file_visibility_invalid' => '取值必须是 private 或 public',
    'idempotency_key_invalid' => '幂等键不正确',
    'keyword_too_long' => '关键词过长',
    'menu_key_required' => '请填写菜单标识',
    'notification_id_invalid' => '消息编号不正确',
    'notification_not_found' => '这条消息不存在',
    'operation_invalid' => '未登记的业务操作',
    'password_required' => '请填写临时密码',
    'phone_taken' => '这个手机号已经有人用了',
    'request_id_invalid' => '申请编号不正确',
    'schedule_code_invalid' => '任务编码不正确',
    'status_invalid' => '状态不正确',
    'task_id_invalid' => '任务编号不正确',
    'task_state_invalid' => '任务状态不正确',
    'task_type_invalid' => '任务类型不正确',
    'time_format_invalid' => '时间格式应为 ISO 8601',
    'usage_state_invalid' => '使用情况取值不正确',
];
