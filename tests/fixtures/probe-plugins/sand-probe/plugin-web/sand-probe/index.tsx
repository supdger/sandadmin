import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-probe',
  permission: 'sand_probe:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
