import { useQuery } from '@tanstack/react-query';

import { listSystemParams } from '@/api/v1/systemParams';

const FALLBACK_PAGE_SIZE = 20;

/** 普通列表的默认每页条数；参数接口不可用时回退到产品约定的 20 条。 */
export function useDefaultPageSize(): number {
  const query = useQuery({
    queryKey: ['v1', 'system-params'],
    queryFn: listSystemParams,
    staleTime: 30_000,
    retry: false,
  });
  const value = query.data?.items.find((item) => item.key === 'default_page_size')?.value;
  return typeof value === 'number' && Number.isFinite(value) && value > 0
    ? value
    : FALLBACK_PAGE_SIZE;
}
