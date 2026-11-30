import { useMemo } from 'react';

import { Button, SideSheet } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { ProductionPlugin } from '@/api/v1/productionStatus';
import { renderMarkdown } from '@/lib/markdown';

export interface PluginGuideDrawerProps {
  /** null 表示抽屉关闭；传插件即打开并渲染它的使用说明。 */
  plugin: ProductionPlugin | null;
  onClose: () => void;
}

// markdown 渲染产物是无样式的裸标签，这里把标题、步骤列表和表格的样式补齐；
// 边框用主题变量，深色浅色都能看清。
const GUIDE_CLASS =
  'text-sm leading-6 ' +
  '[&_h1]:mb-2 [&_h1]:mt-3 [&_h1]:text-lg [&_h1]:font-semibold first:[&_h1]:mt-0 ' +
  '[&_h2]:mb-2 [&_h2]:mt-4 [&_h2]:text-base [&_h2]:font-semibold ' +
  '[&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 ' +
  '[&_p]:my-2 ' +
  '[&_table]:my-2 [&_table]:w-full [&_table]:border-collapse ' +
  '[&_th]:border [&_th]:border-[var(--semi-color-border)] [&_th]:px-2 [&_th]:py-1 [&_th]:text-left ' +
  '[&_td]:border [&_td]:border-[var(--semi-color-border)] [&_td]:px-2 [&_td]:py-1';

/** 单个插件的「使用说明」抽屉：markdown 消毒渲染，底栏只有「关闭」。 */
export function PluginGuideDrawer({ plugin, onClose }: PluginGuideDrawerProps) {
  const { t } = useTranslation('plugins');
  const html = useMemo(
    () => (plugin ? renderMarkdown(plugin.guide_markdown) : ''),
    [plugin],
  );
  return (
    <SideSheet
      visible={plugin !== null}
      title={plugin ? `${t('guideDrawer.title')}：${plugin.name}` : t('guideDrawer.title')}
      width={560}
      onCancel={onClose}
      motion={false}
      footer={
        <div className="flex justify-end">
          <Button theme="light" onClick={onClose}>
            {t('guideDrawer.close')}
          </Button>
        </div>
      }
    >
      <div
        className={GUIDE_CLASS}
        data-testid="plugin-guide-content"
        // renderMarkdown 已过 dompurify，这里才能用 innerHTML。
        dangerouslySetInnerHTML={{ __html: html }}
      />
    </SideSheet>
  );
}
