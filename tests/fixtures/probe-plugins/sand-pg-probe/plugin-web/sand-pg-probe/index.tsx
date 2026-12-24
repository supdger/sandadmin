import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-pg-probe',
  permission: 'sand_pg_probe:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
