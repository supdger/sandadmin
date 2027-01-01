import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-dependent',
  permission: 'sand_dependent:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
