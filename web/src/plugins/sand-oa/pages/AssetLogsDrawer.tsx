import { useQuery } from '@tanstack/react-query';
import { SideSheet, Table, Typography } from '@douyinfe/semi-ui';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useTranslation } from 'react-i18next';

import { listOaAssetLogs, type OaAsset, type OaLog } from '../api/oa';

export interface AssetLogsDrawerProps {
  asset: OaAsset | null;
  onClose: () => void;
}

export function AssetLogsDrawer({ asset, onClose }: AssetLogsDrawerProps) {
  const { t } = useTranslation('plugin-sand-oa');
  const query = useQuery({
    queryKey: ['sand-oa', 'asset-logs', asset?.id],
    queryFn: () => listOaAssetLogs(asset?.id ?? '0'),
    enabled: asset !== null,
  });
  const columns: ColumnProps<OaLog>[] = [
    { title: t('common.actions'), dataIndex: 'action', width: 150 },
    {
      title: t('asset.leaseStatus'),
      render: (_: unknown, record: OaLog) => `${record.old_status ?? '-'} → ${record.new_status ?? '-'}`,
    },
    { title: t('common.reason'), dataIndex: 'reason' },
    { title: t('asset.manualStatus'), dataIndex: 'operator', width: 110 },
    { title: t('asset.createTime', '时间'), dataIndex: 'create_time', width: 170 },
  ];

  return (
    <SideSheet visible={asset !== null} onCancel={onClose} title={`${asset?.asset_name ?? ''} · ${t('asset.logs')}`} width={720}>
      {query.isError ? <Typography.Text type="danger">{query.error instanceof Error ? query.error.message : 'error'}</Typography.Text> : null}
      <Table<OaLog>
        rowKey="id"
        size="small"
        loading={query.isPending}
        columns={columns}
        dataSource={query.data?.items ?? []}
        pagination={false}
      />
    </SideSheet>
  );
}
