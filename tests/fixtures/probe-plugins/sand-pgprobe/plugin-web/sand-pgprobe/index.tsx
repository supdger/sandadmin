import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: 'sand-pgprobe',
  permission: 'sand_pgprobe:record:read',
  routes: pluginRoutes,
};

export default pluginModule;
