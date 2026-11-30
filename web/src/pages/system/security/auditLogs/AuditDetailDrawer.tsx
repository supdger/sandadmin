import { Button, Descriptions, SideSheet, Table, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import type { AuditChange, AuditLog } from '@/api/v1/auditLogs';
import { Empty } from '@/components/Empty';
import { formatDateTime } from '@/lib/format';

export interface AuditDetailDrawerProps {
  log: AuditLog | null;
  onClose: () => void;
}

export function AuditDetailDrawer({ log, onClose }: AuditDetailDrawerProps) {
  const { t } = useTranslation('securityLogs');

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
              empty={<Empty title={t('audit.detail.noChanges')} />}
            />
          </section>
        </div>
      ) : null}
    </SideSheet>
  );
}
