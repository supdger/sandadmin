import { useEffect } from 'react';

import { Button, Descriptions, SideSheet, Table, Tag, Typography } from '@douyinfe/semi-ui';
import { IconClose } from '@douyinfe/semi-icons';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import type { AuditChange, AuditLog } from '@/api/v1/auditLogs';
import { Empty } from '@/components/Empty';
import { formatDateTime } from '@/lib/format';


const DRAWER_SELECTOR = '.audit-detail-drawer .semi-sidesheet-inner';
const FOCUSABLE_SELECTOR = [
  'button:not([disabled])',
  'a[href]',
  'input:not([disabled])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  '[tabindex]:not([tabindex="-1"])',
].join(',');

function getFocusableElements(dialog: HTMLElement): HTMLElement[] {
  return Array.from(dialog.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR));
}

function focusDrawerDialog(): HTMLElement | null {
  const dialog = document.querySelector<HTMLElement>(DRAWER_SELECTOR);
  dialog?.focus({ preventScroll: true });
  return dialog ?? null;
}

function trapTabKey(event: KeyboardEvent, dialog: HTMLElement): void {
  if (event.key !== 'Tab') return;
  const focusable = getFocusableElements(dialog);
  if (focusable.length === 0) {
    event.preventDefault();
    return;
  }
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  const active = document.activeElement;
  if (event.shiftKey && (active === first || active === dialog)) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && (active === last || active === dialog)) {
    event.preventDefault();
    first.focus();
  }
}

export interface AuditDetailDrawerProps {
  log: AuditLog | null;
  onClose: () => void;
}

export function AuditDetailDrawer({ log, onClose }: AuditDetailDrawerProps) {
  const { t } = useTranslation('securityLogs');

  // Semi 2.104.0 的 SideSheet 只提供 closeOnEsc，不接管初始焦点和焦点循环；
  // 这里把焦点移进抽屉并循环在少量关闭控件内，避免前几轮 Tab 落在遮罩后的列表按钮上。
  useEffect(() => {
    if (!log) return;
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    let removeTrap: (() => void) | undefined;
    const timer = window.setTimeout(() => {
      const dialog = focusDrawerDialog();
      if (!dialog) return;
      const onKeyDown = (event: KeyboardEvent) => trapTabKey(event, dialog);
      dialog.addEventListener('keydown', onKeyDown);
      removeTrap = () => dialog.removeEventListener('keydown', onKeyDown);
    }, 0);
    return () => {
      window.clearTimeout(timer);
      removeTrap?.();
      if (opener?.isConnected) opener.focus({ preventScroll: true });
    };
  }, [log]);

  const columns: ColumnProps<AuditChange>[] = [
    {
      title: t('audit.detail.changeName'),
      dataIndex: 'name',
      width: 130,
      render: (value) => <Typography.Text strong>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('audit.detail.before'),
      dataIndex: 'before',
      render: (value) => String(value ?? ''),
    },
    {
      title: t('audit.detail.after'),
      dataIndex: 'after',
      render: (value) => String(value ?? ''),
    },
  ];

  return (
    <SideSheet
      visible={log !== null}
      className="audit-detail-drawer"
      closeOnEsc
      closeIcon={<IconClose aria-label={t('audit.actions.close')} />}
      width={560}
      title={t('audit.detail.title')}
      onCancel={onClose}
      footer={<Button onClick={onClose}>{t('audit.actions.close')}</Button>}
    >
      {log ? (
        <div className="flex flex-col gap-5">
          <Descriptions align="left">
            <Descriptions.Item itemKey={t('audit.detail.actor')}>{log.actor_name}</Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.time')}>
              {formatDateTime(log.create_time)}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.action')}>{log.action_text}</Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.device')}>
              {log.device_label}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.location')}>{log.location}</Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.target')}>
              {log.target_label}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.result')}>
              <Tag color={log.succeeded ? 'green' : 'red'}>
                {t(log.succeeded ? 'audit.results.succeeded' : 'audit.results.failed')}
              </Tag>
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('audit.detail.ip')}>
              {log.ip ?? t('audit.detail.noIp')}
            </Descriptions.Item>
          </Descriptions>

          <section className="flex flex-col gap-2">
            <Typography.Title heading={6} style={{ margin: 0 }}>
              {t('audit.detail.changes')}
            </Typography.Title>
            <Table
              columns={columns}
              dataSource={log.changes}
              rowKey="name"
              pagination={false}
              empty={<Empty title={t('audit.detail.noChanges')} description="" />}
            />
          </section>
        </div>
      ) : null}
    </SideSheet>
  );
}
