import { useQuery, type UseQueryResult } from '@tanstack/react-query';

import { getMyMenus, MY_MENUS_QUERY_KEY, type MyMenuTree } from '@/api/v1/me';
import { useMe } from '@/hooks/useMe';
import { filterMenuTree } from '@/layouts/menuTree';

/** 布局包共用的 /me/menus 查询；与 AppShell 同一 queryKey，缓存共享。 */
export function useMyMenus(): UseQueryResult<MyMenuTree> {
  const me = useMe();
  const permissionCodes = me.data?.permissions;
  return useQuery({
    queryKey: MY_MENUS_QUERY_KEY,
    queryFn: getMyMenus,
    staleTime: 60_000,
    enabled: me.data !== undefined,
    select: (tree) => ({
      ...tree,
      items: filterMenuTree(tree.items, permissionCodes ?? []),
    }),
  });
}
