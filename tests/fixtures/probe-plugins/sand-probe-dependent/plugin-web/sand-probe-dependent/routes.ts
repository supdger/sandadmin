import RecordsPage from './pages/RecordsPage';

export const pluginRoutes = [
  {
    path: '/plugin/sand-probe-dependent',
    permission: 'sand_probe_dependent:record:read',
    component: RecordsPage,
  },
];

export default pluginRoutes;
