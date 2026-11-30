import { PluginsPage } from '@/pages/system/plugins/PluginsPage';

/**
 * /system/update 与 /system/plugins 是同一个生产查看页（清单第 17 条做成一页）。
 * 这里只做薄封装，页面主体在 plugins 目录。
 */
export function SystemUpdatePage() {
  return <PluginsPage />;
}
