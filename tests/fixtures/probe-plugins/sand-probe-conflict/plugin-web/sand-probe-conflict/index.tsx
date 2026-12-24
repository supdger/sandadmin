import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-probe-conflict',
  permission: 'sand_probe_conflict:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
