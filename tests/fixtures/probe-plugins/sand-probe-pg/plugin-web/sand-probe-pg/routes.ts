import RecordsPage from './pages/RecordsPage';

export const pluginRoutes = [
  {
    path: '/plugin/sand-probe-pg',
    permission: 'sand_probe_pg:record:read',
    component: RecordsPage,
  },
];

export default pluginRoutes;
