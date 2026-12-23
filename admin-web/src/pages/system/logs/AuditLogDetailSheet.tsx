import { Button, Descriptions, SideSheet, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { AuditLogItem } from '@/api/v1/logs';
import { formatDateTime } from '@/lib/format';

export interface AuditLogDetailSheetProps {
  item: AuditLogItem | null;
  moduleName: string | undefined;
  onClose: () => void;
}

/** 审计日志详情；内容只读展示，不提供任何编辑入口。 */
export function AuditLogDetailSheet({ item, moduleName, onClose }: AuditLogDetailSheetProps) {
  const { t } = useTranslation('logs');

  return (
    <SideSheet visible={item !== null} width={520} title={t('detail.title')} onCancel={onClose}>
      {item ? (
        <div className="flex flex-col gap-4">
          <Descriptions align="left">
            <Descriptions.Item itemKey={t('table.actor')}>{item.actor_name}</Descriptions.Item>
            <Descriptions.Item itemKey={t('table.result')}>
              <Tag color={item.succeeded ? 'green' : 'red'}>
                {t(item.succeeded ? 'result.success' : 'result.failed')}
              </Tag>
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('table.module')}>{moduleName ?? item.module}</Descriptions.Item>
            <Descriptions.Item itemKey={t('table.action')}>{item.action_text}</Descriptions.Item>
            <Descriptions.Item itemKey={t('table.target')}>
              {item.target_label || item.target_id || '-'}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('table.createTime')}>
              {formatDateTime(item.create_time) || '-'}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('table.ip')}>{item.ip ?? '-'}</Descriptions.Item>
            <Descriptions.Item itemKey={t('table.location')}>{item.location || '-'}</Descriptions.Item>
            <Descriptions.Item itemKey={t('table.device')}>{item.device_label || '-'}</Descriptions.Item>
            <Descriptions.Item itemKey={t('table.requestId')}>
              <Typography.Text copyable={{ content: item.request_id }}>{item.request_id}</Typography.Text>
            </Descriptions.Item>
          </Descriptions>
          <div>
            <Typography.Title heading={6}>{t('detail.changes')}</Typography.Title>
            {item.changes && Object.keys(item.changes).length > 0 ? (
              <pre className="mt-2 max-h-[360px] overflow-auto rounded-md bg-[var(--semi-color-fill-0)] p-3 text-xs leading-5 whitespace-pre-wrap break-all">
                {JSON.stringify(item.changes, null, 2)}
              </pre>
            ) : (
              <Typography.Text type="secondary">{t('detail.noChanges')}</Typography.Text>
            )}
          </div>
          <div className="flex justify-end">
            <Button onClick={onClose}>{t('detail.close')}</Button>
          </div>
        </div>
      ) : null}
    </SideSheet>
  );
}
