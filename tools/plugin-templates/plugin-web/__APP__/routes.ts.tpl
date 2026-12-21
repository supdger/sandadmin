import RecordsPage from './pages/RecordsPage';

export const pluginRoutes = [
  {
    path: '/plugin/{{PLUGIN_CODE}}',
    permission: '{{PERMISSION}}',
    component: RecordsPage,
  },
];

export default pluginRoutes;
