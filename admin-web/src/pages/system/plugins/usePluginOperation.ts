import { useEffect, useState } from 'react';

import { getPluginOperation, type PluginOperation } from '@/api/v1/plugins';
import { AdminApiError } from '@/lib/adminClient';
import { isRequestRunning } from './pluginView';

const POLL_INTERVAL_MS = 3_000;

export interface PluginOperationPoll {
  operation: PluginOperation | null;
  error: AdminApiError | null;
  retry: () => void;
}

/** 每 3 秒读取一次生命周期申请；接口必须只读，终态后停止。 */
export function usePluginOperation(requestId: string | null): PluginOperationPoll {
  const [result, setResult] = useState<{
    requestId: string | null;
    operation: PluginOperation | null;
    error: AdminApiError | null;
  }>({ requestId: null, operation: null, error: null });
  const [round, setRound] = useState(0);

  useEffect(() => {
    if (!requestId) return;

    let stopped = false;
    let timer: ReturnType<typeof setInterval> | null = null;

    const stop = () => {
      if (timer !== null) {
        clearInterval(timer);
        timer = null;
      }
    };

    const tick = async () => {
      try {
        const next = await getPluginOperation(requestId);
        if (stopped) return;
        setResult({ requestId, operation: next, error: null });
        if (!isRequestRunning(next.status)) stop();
      } catch (cause) {
        if (stopped) return;
        setResult({
          requestId,
          operation: null,
          error: cause instanceof AdminApiError
            ? cause
            : new AdminApiError({
                code: 'INTERNAL_ERROR',
                message: String(cause),
                httpStatus: 0,
                method: 'GET',
                url: `/lifecycle-requests/${requestId}`,
                system: true,
              }),
        });
        stop();
      }
    };

    void tick();
    timer = setInterval(() => {
      if (typeof document === 'undefined' || document.visibilityState === 'visible') {
        void tick();
      }
    }, POLL_INTERVAL_MS);

    return () => {
      stopped = true;
      stop();
    };
  }, [requestId, round]);

  return {
    operation: result.requestId === requestId ? result.operation : null,
    error: result.requestId === requestId ? result.error : null,
    retry: () => setRound((value) => value + 1),
  };
}
