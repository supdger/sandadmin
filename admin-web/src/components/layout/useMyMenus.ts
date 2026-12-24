import { useQuery, type UseQueryResult } from '@tanstack/react-query';

import { getMyMenus, MY_MENUS_QUERY_KEY, type MyMenuTree } from '@/api/v1/me';
import { useMe } from '@/hooks/useMe';
import { filterMenuTree } from '@/layouts/menuTree';

/** 布局包共用的 /me/menus 查询；服务端先过滤，前端再按节点权限码兜底显隐。 */
export function useMyMenus(): UseQueryResult<MyMenuTree> {
  const me = useMe();
  return useQuery({
    queryKey: MY_MENUS_QUERY_KEY,
    queryFn: getMyMenus,
    staleTime: 60_000,
    enabled: me.data !== undefined,
    select: (data) => ({
      ...data,
      items: filterMenuTree(data.items, me.data?.permissions ?? []),
    }),
  });
}
