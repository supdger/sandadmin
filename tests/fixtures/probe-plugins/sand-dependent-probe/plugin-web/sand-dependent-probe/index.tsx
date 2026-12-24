import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-dependent-probe',
  permission: 'sand_dependent_probe:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
