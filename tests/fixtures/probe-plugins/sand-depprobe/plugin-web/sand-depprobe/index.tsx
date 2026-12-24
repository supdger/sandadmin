import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-depprobe',
  permission: 'sand_depprobe:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
