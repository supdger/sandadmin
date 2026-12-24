import type { PluginModule } from '../registry';

import { pluginRoutes } from './routes';

const pluginModule: PluginModule = {
  code: '{{PLUGIN_CODE}}',
  permission: '{{PERMISSION}}',
  routes: pluginRoutes,
};

export default pluginModule;
