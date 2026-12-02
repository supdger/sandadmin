import { useState } from 'react';

import { Banner, Button, Card, SideSheet, Skeleton, Table, Tag, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { getProductionStatus, type ProductionPlugin } from '@/api/v1/productionStatus';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { PluginGuideDrawer } from './PluginGuideDrawer';

const QUERY_KEY = ['v1', 'production-status'] as const;

/** 「查看升级与新装插件说明」抽屉：纯白话静态说明，底栏只有「关闭」。 */
function UpgradeGuideDrawer({ visible, onClose }: { visible: boolean; onClose: () => void }) {
  const { t } = useTranslation('plugins');
  return (
    <SideSheet
      visible={visible}
      title={t('upgradeGuide.title')}
      width={480}
      onCancel={onClose}
      motion={false}
      footer={
        <div className="flex justify-end">
          <Button theme="light" onClick={onClose}>
            {t('upgradeGuide.close')}
          </Button>
        </div>
      }
    >
      <div className="flex flex-col gap-4">
        <Typography.Paragraph>{t('upgradeGuide.intro')}</Typography.Paragraph>
        <div>
          <Typography.Title heading={6} style={{ marginTop: 0 }}>
            {t('upgradeGuide.upgradeTitle')}
          </Typography.Title>
          <Typography.Paragraph>{t('upgradeGuide.upgradeSteps')}</Typography.Paragraph>
        </div>
        <div>
          <Typography.Title heading={6}>{t('upgradeGuide.installTitle')}</Typography.Title>
          <Typography.Paragraph>{t('upgradeGuide.installSteps')}</Typography.Paragraph>
        </div>
      </div>
    </SideSheet>
  );
}

/**
 * 插件与系统版本生产查看页：/system/plugins 与 /system/update 共用。
 * 只读，没有任何安装、升级、卸载、启停入口；唯一实心主按钮打开说明抽屉。
 */
export function PluginsPage() {
  const { t } = useTranslation('plugins');
  const query = useQuery({ queryKey: QUERY_KEY, queryFn: getProductionStatus });
  const [guideOpen, setGuideOpen] = useState(false);
  const [guidePlugin, setGuidePlugin] = useState<ProductionPlugin | null>(null);

  const status = query.data ?? null;

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <Button theme="solid" onClick={() => setGuideOpen(true)}>
            {t('upgradeGuideButton')}
          </Button>
        }
      />
      <Banner type="info" fullMode={false} closeIcon={null} description={t('productionNotice')} />

      {query.isError || query.isPaused ? (
        <ErrorState
          kind="error"
          title={t('loadFailed')}
          error={query.error}
          paused={query.isPaused}
          onRetry={() => void query.refetch()}
          showHome={false}
        />
      ) : query.isPending ? (
        <Card>
          <Skeleton placeholder={<Skeleton.Paragraph rows={5} />} loading />
        </Card>
      ) : status ? (
        <>
          <Card title={t('version.cardTitle')}>
            <div className="flex flex-wrap items-center gap-3">
              <Typography.Text type="secondary">{t('version.currentLabel')}</Typography.Text>
              <Typography.Title heading={5} style={{ margin: 0 }}>
                {status.current_version}
              </Typography.Title>
              {status.update_available && status.latest_version ? (
                <Typography.Text type="warning">
                  {t('version.updateAvailable', { version: status.latest_version })}
                </Typography.Text>
              ) : (
                <Typography.Text type="secondary">{t('version.latest')}</Typography.Text>
              )}
            </div>
          </Card>

          <Card title={t('list.cardTitle')}>
            <Table
              rowKey="code"
              dataSource={status.plugins}
              pagination={false}
              empty={<Empty title={t('list.empty')} description={t('list.emptyDesc')} />}
              columns={[
                {
                  title: t('list.columns.name'),
                  dataIndex: 'name',
                  width: 140,
                  render: (name: string) => <Typography.Text strong>{name}</Typography.Text>,
                },
                {
                  title: t('list.columns.purpose'),
                  dataIndex: 'purpose',
                  render: (purpose: string) => (
                    <Typography.Text type="secondary" ellipsis={{ showTooltip: true }}>
                      {purpose}
                    </Typography.Text>
                  ),
                },
                {
                  title: t('list.columns.version'),
                  dataIndex: 'version',
                  width: 100,
                },
                {
                  title: t('list.columns.requiresBase'),
                  dataIndex: 'requires_base',
                  width: 160,
                },
                {
                  title: t('list.columns.runState'),
                  dataIndex: 'run_state',
                  width: 110,
                  render: (runState: ProductionPlugin['run_state']) =>
                    runState === 'running' ? (
                      <Tag color="green" size="small">
                        {t('list.runStates.running')}
                      </Tag>
                    ) : (
                      <Tag color="red" size="small">
                        {t('list.runStates.abnormal')}
                      </Tag>
                    ),
                },
                {
                  title: t('list.columns.actions'),
                  width: 110,
                  render: (_: unknown, plugin: ProductionPlugin) => (
                    <Button type="primary" theme="borderless" size="small" onClick={() => setGuidePlugin(plugin)}>
                      {t('list.guide')}
                    </Button>
                  ),
                },
              ]}
            />
          </Card>
        </>
      ) : null}

      <UpgradeGuideDrawer visible={guideOpen} onClose={() => setGuideOpen(false)} />
      <PluginGuideDrawer plugin={guidePlugin} onClose={() => setGuidePlugin(null)} />
    </div>
  );
}
