<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 首次管理员初始化命令的提示与内置显示名。
return [
    'account_or_phone_conflict' => '账号或手机号已存在，为避免覆盖口令，本次未创建管理员',
    'username_format_invalid' => '管理员账号必须是 4-20 位字母、数字或下划线',
    'phone_format_invalid' => '管理员手机号必须是 11 位数字',
    'nickname_format_invalid' => '管理员姓名必须是 1-20 个字符',
    'numeric_username_must_equal_phone' => '纯数字登录账号必须等于本人手机号',
    'password_strength_invalid' => '管理员密码至少 12 位，并且要同时包含字母和数字',
    'password_same_as_username' => '管理员密码不能和账号相同',
    'weak_password_rejected' => '管理员密码太常见，请换一个',
    'dept_name' => '系统管理',
    'role_name' => '超级管理员',
    'role_remark' => '初始化命令创建的系统超级管理员角色',
    'user_nickname' => '系统管理员',
    'manager_role_name' => '普通管理员',
    'manager_role_remark' => '负责日常管理，不包含角色授权等高危操作',
    'auditor_role_name' => '只读审计员',
    'auditor_role_remark' => '只能查看后台数据，用于审计和检查',
    'site_name' => 'SandAdmin 管理后台',
    'site_description' => '开箱即用的企业管理后台',
    'dict_status_name' => '状态',
    'dict_status_remark' => '后台通用启停状态',
    'dict_status_enabled' => '正常',
    'dict_status_disabled' => '停用',
    'dict_gender_name' => '性别',
    'dict_gender_remark' => '人员资料使用的性别选项',
    'dict_gender_unknown' => '未知',
    'dict_gender_male' => '男',
    'dict_gender_female' => '女',
    'dict_boolean_name' => '布尔',
    'dict_boolean_remark' => '是与否两类通用选项',
    'dict_boolean_yes' => '是',
    'dict_boolean_no' => '否',
    'dict_log_type_name' => '日志类型',
    'dict_log_type_remark' => '日志筛选使用的类型选项',
    'dict_log_type_login' => '登录日志',
    'dict_log_type_operation' => '操作日志',
    'dict_log_type_audit' => '审计日志',
    'dict_log_type_security' => '安全日志',
    'dict_log_type_system' => '系统日志',
];
