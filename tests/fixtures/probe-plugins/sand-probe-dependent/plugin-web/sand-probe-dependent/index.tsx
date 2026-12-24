import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-probe-dependent',
  permission: 'sand_probe_dependent:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
