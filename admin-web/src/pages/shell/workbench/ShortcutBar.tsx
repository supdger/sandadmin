import { Card } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { getShortcuts } from '@/api/v1/dashboard';
import { ShortcutGrid } from '@/components/layout/ShortcutGrid';
import { isNetworkFailure } from '@/lib/networkFailure';
import { LoadError } from './LoadError';

const SHORTCUTS_QUERY_KEY = ['dashboard', 'shortcuts'] as const;

/** 工作台快捷入口：当前契约只支持服务端下发清单，不提供前端手工配置入口。 */
export function ShortcutBar() {
  const { t } = useTranslation('workbench');
  const shortcuts = useQuery({ queryKey: SHORTCUTS_QUERY_KEY, queryFn: getShortcuts });

  return (
    <Card title={t('shortcuts.title')}>
      {shortcuts.isPaused || isNetworkFailure(shortcuts.error) ? (
        <LoadError error={shortcuts.error} paused={shortcuts.isPaused} onRetry={() => void shortcuts.refetch()} />
      ) : (
        <ShortcutGrid />
      )}
    </Card>
  );
}
