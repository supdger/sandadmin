import { useEffect, useMemo, useRef, useState } from 'react';

import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Banner, Button, Form, SideSheet, Toast, Typography } from '@douyinfe/semi-ui';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form/interface';

import { createUser, getUser, updateUser, type User, type UserUpdate, type UserWrite } from '@/api/v1/users';
import { isAdminSystemError, type AdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { AdminCopyButton } from '@/components/AdminErrorNotice';
import { FIELD_ACCOUNT_WIDTH, FIELD_CHOICE_WIDTH, FIELD_NAME_WIDTH } from '@/components/fieldWidth';
import { useFormIdempotencyKey } from '@/hooks/useFormIdempotencyKey';
import { useEnabledPostOptions, useRoleOptions, useUserDeptTree } from '../shared/useOrgOptions';
import { canUseOrdinaryRole } from './ordinaryRole';
import { makeDeptNodesSelectable, type DeptTreeOption } from '../shared/deptTree';
import { confirmAction } from '@/lib/confirmAction';

interface FormValues {
  nickname?: string;
  username?: string;
  dept_id?: string;
  post_id?: string;
  role_id?: string;
}

export interface UserFormSheetProps {
  visible: boolean;
  mode: 'create' | 'edit';
  user: User | null;
  defaultDeptId?: string;
  onClose: () => void;
  onSaved: () => void;
}


const USERNAME_PATTERN = /^[A-Za-z0-9_]{4,20}$/;
const FORM_KEYS = ['nickname', 'username', 'dept_id', 'post_id', 'role_id'] as const;

function snapshotOf(values: FormValues): string {
  return FORM_KEYS.map((key) => JSON.stringify(values[key] ?? null)).join('|');
}

function findOption(nodes: DeptTreeOption[], id: string): boolean {
  return nodes.some((node) => node.value === id || findOption(node.children ?? [], id));
}

/** 普通账号表单只暴露姓名、登录名、主部门、岗位和普通角色，不碰密码与高危安全项。 */
export function UserFormSheet({ visible, mode, user, defaultDeptId, onClose, onSaved }: UserFormSheetProps) {
  const { t } = useTranslation('org');
  const [formApi, setFormApi] = useState<FormApi<FormValues> | null>(null);
  const [saving, setSaving] = useState(false);
  const [systemError, setSystemError] = useState<AdminApiError | null>(null);
  const initialSnapshot = useRef('');

  const isEdit = mode === 'edit';
  const submitKey = useFormIdempotencyKey(visible && !isEdit);

  const detailQuery = useQuery({
    queryKey: ['v1', 'users', 'detail', user?.id],
    queryFn: () => getUser(user!.id),
    enabled: visible && isEdit && Boolean(user),
  });
  const deptTreeQuery = useUserDeptTree();
  const postsQuery = useEnabledPostOptions();
  const rolesQuery = useRoleOptions();

  const deptOptions = useMemo(() => deptTreeQuery.data?.options ?? [], [deptTreeQuery.data]);
  const deptTreeOptions = useMemo<DeptTreeOption[]>(() => {
    const options = [...deptOptions];
    if (isEdit && user?.dept_id && !findOption(options, user.dept_id)) {
      options.push({ value: user.dept_id, key: user.dept_id, label: user.dept_name ?? user.dept_id, children: [] });
    }
    // 主部门不因部门停用而禁选；禁选标记只保留给确实需要限制的场景。
    return makeDeptNodesSelectable(options);
  }, [deptOptions, isEdit, user]);

  const postOptions = useMemo(
    () => (postsQuery.data?.items ?? []).map((post) => ({ value: post.id, label: post.name })),
    [postsQuery.data],
  );
  const roleOptions = useMemo(
    () =>
      (rolesQuery.data?.items ?? [])
        .filter(canUseOrdinaryRole)
        .map((role) => ({
          value: role.id,
          label: role.name,
          remark: role.remark ?? undefined,
          disabled: role.status === 'disabled' && !user?.role_ids.includes(role.id),
        })),
    [rolesQuery.data, user],
  );

  useEffect(() => {
    if (!visible || !formApi) return;
    let values: FormValues;
    if (isEdit) {
      if (!detailQuery.data) return;
      const detail = detailQuery.data;
      values = {
        nickname: detail.nickname,
        username: detail.username ?? '',
        dept_id: detail.dept_id,
        post_id: detail.post_id ?? undefined,
        role_id: detail.role_ids.find((id) => roleOptions.some((option) => option.value === id)),
      };
    } else {
      values = { nickname: '', username: '', dept_id: defaultDeptId, post_id: undefined, role_id: undefined };
    }
    formApi.reset();
    formApi.setValues(values);
    initialSnapshot.current = snapshotOf(values);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible, isEdit, detailQuery.data, formApi, roleOptions]);

  const isDirty = () => Boolean(formApi) && snapshotOf(formApi!.getValues()) !== initialSnapshot.current;
  const requestClose = () => {
    if (isDirty()) {
      confirmAction({
        title: t('users.form.discardTitle'),
        content: t('users.form.discardContent'),
        okText: t('users.form.discard'),
        cancelText: t('users.form.keepEditing'),
        onOk: onClose,
      });
      return;
    }
    onClose();
  };

  const applyFieldErrors = (fields: Record<string, string[]> | undefined) => {
    if (!fields || !formApi) return;
    for (const [field, messages] of Object.entries(fields)) {
      const target = field === 'role_ids' ? 'role_id' : field;
      if (messages[0]) formApi.setError(target as keyof FormValues, messages[0]);
    }
  };

  const handleSaveError = (error: unknown) => {
    if (isAdminSystemError(error)) {
      setSystemError(error);
      return;
    }
    if (error && typeof error === 'object' && 'fields' in error) {
      const fields = (error as { fields?: Record<string, string[]> }).fields;
      const firstField = fields ? Object.keys(fields)[0] : undefined;
      if (fields && firstField) {
        applyFieldErrors(fields);
        formApi?.scrollToField((firstField === 'role_ids' ? 'role_id' : firstField) as keyof FormValues);
        return;
      }
    }
    Toast.error(adminErrorMessage(error, t('common:errors.system.message')));
  };

  const handleSubmit = async (values: FormValues) => {
    if (!formApi || saving) return;
    setSaving(true);
    setSystemError(null);
    Toast.destroyAll();
    try {
      const roleIds = values.role_id ? [values.role_id] : [];
      const payload = {
        nickname: (values.nickname ?? '').trim(),
        username: values.username?.trim() || null,
        dept_id: values.dept_id as string,
        post_id: values.post_id || null,
        role_ids: roleIds,
      };
      if (isEdit && user) {
        const saved = await updateUser(user.id, payload satisfies UserUpdate);
        Toast.success(t('users.form.saved', { name: saved.nickname }));
      } else {
        const body: UserWrite = { ...payload };
        const saved = await createUser(body, submitKey);
        Toast.success(t('users.form.added', { name: saved.nickname }));
      }
      onSaved();
      onClose();
    } catch (error) {
      handleSaveError(error);
    } finally {
      setSaving(false);
    }
  };

  return (
    <SideSheet
      visible={visible}
      title={isEdit ? t('users.editUser') : t('users.addUser')}
      size="small"
      onCancel={requestClose}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={requestClose} disabled={saving}>{t('common.cancel')}</Button>
          <Button theme="solid" loading={saving} onClick={() => formApi?.submitForm()}>
            {saving ? t('common.saving') : isEdit ? t('common.save') : t('common:create')}
          </Button>
        </div>
      }
    >
      {systemError ? (
        <Banner
          type="danger"
          closeIcon={null}
          description={<span>{t('common:errors.system.message')} <AdminCopyButton error={systemError} /></span>}
          style={{ marginBottom: 12 }}
        />
      ) : null}
      {isEdit && detailQuery.isPending ? (
        <Typography.Text type="secondary">{t('common:loading')}</Typography.Text>
      ) : (
        <Form<FormValues> getFormApi={(api) => setFormApi(api)} layout="vertical" onSubmit={handleSubmit}>
          {!isEdit ? (
            <Typography.Text type="secondary" size="small" style={{ display: 'block', marginBottom: 12 }}>
              {t('users.form.loginNotReady')}
            </Typography.Text>
          ) : null}
          <Form.Input
            field="nickname"
            label={t('users.form.nickname')}
            style={{ width: FIELD_NAME_WIDTH }}
            required
            maxLength={20}
            showClear
            rules={[
              { required: true, message: t('users.form.nicknameRequired', { defaultValue: '请填写姓名' }) },
              { type: 'string', max: 20, message: t('users.form.nicknameTooLong') },
            ]}
          />
          <Form.Input
            field="username"
            label={t('users.form.username')}
            style={{ width: FIELD_ACCOUNT_WIDTH }}
            required
            showClear
            helpText={t('users.form.usernameHint')}
            rules={[
              { required: true, message: t('users.form.usernameRequired', { defaultValue: '请填写登录名' }) },
              { pattern: USERNAME_PATTERN, message: t('users.form.usernameInvalid', { defaultValue: '登录名只能用字母、数字和下划线，4 到 20 位' }) },
            ]}
          />
          <Form.TreeSelect
            field="dept_id"
            label={t('users.form.dept')}
            style={{ width: FIELD_CHOICE_WIDTH }}
            treeData={deptTreeOptions}
            filterTreeNode
            rules={[{ required: true, message: t('users.form.deptRequired', { defaultValue: '请选择主部门' }) }]}
          />
          <Form.Select
            field="post_id"
            label={t('users.form.post')}
            style={{ width: FIELD_CHOICE_WIDTH }}
            placeholder={t('common.unset')}
            showClear
            filter
            helpText={t('users.form.postHint')}
            optionList={postOptions}
          />
          <Form.Select
            field="role_id"
            label={t('users.form.role')}
            style={{ width: FIELD_CHOICE_WIDTH }}
            filter
            showClear
            helpText={roleOptions.length === 0 ? t('users.form.noOrdinaryRoles') : t('users.form.roleHint')}
            optionList={roleOptions}
            renderOptionItem={(option) => (
              <div style={option.style} className={option.className} onClick={option.onClick} onMouseEnter={option.onMouseEnter}>
                <div>{option.label}</div>
                {option.remark ? <Typography.Text type="secondary" size="small">{option.remark}</Typography.Text> : null}
              </div>
            )}
            rules={[{ required: true, message: t('users.form.roleRequired', { defaultValue: '请选择一个普通角色' }) }]}
          />
        </Form>
      )}
    </SideSheet>
  );
}
