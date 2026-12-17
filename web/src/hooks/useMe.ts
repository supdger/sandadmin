import { useSyncExternalStore } from 'react';
import { useQuery, type UseQueryResult } from '@tanstack/react-query';

import { getMe } from '@/api/v1/me';
import type { User } from '@/api/v1/users';
import { getAuthSessionEpoch, subscribeAuthSessionEpoch } from '@/lib/authToken';

export const ME_QUERY_KEY = ['me'] as const;

/** 身份缓存按会话代数分格；换账号后即使异常残留旧缓存，也不会被新会话命中。 */
export function resolveMeQueryKey(epoch = getAuthSessionEpoch()) {
  return [...ME_QUERY_KEY, epoch] as const;
}

export function useMe(): UseQueryResult<User> {
  const epoch = useSyncExternalStore(subscribeAuthSessionEpoch, getAuthSessionEpoch);
  return useQuery({ queryKey: resolveMeQueryKey(epoch), queryFn: getMe, staleTime: 60_000, retry: 1 });
}
