import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-probe-pg',
  permission: 'sand_probe_pg:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
