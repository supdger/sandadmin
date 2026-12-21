import RecordsPage from './pages/RecordsPage';

export const pluginRoutes = [
  {
    path: '/plugin/sand-probe',
    permission: 'sand_probe:record:read',
    component: RecordsPage,
  },
];

export default pluginRoutes;
