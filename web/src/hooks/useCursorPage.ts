import { useCallback, useState } from 'react';

export interface CursorPageControls {
  cursor: string | undefined;
  canGoPrevious: boolean;
  goNext: (nextCursor: string | null) => void;
  goPrevious: () => void;
  goFirst: () => void;
  reset: () => void;
}

/** 游标只保存在页面状态里；历史也只服务本次浏览，刷新、后退和分享都回到第一页。 */
export function useCursorPage(): CursorPageControls {
  const [cursor, setCursor] = useState<string | undefined>(undefined);
  const [history, setHistory] = useState<(string | undefined)[]>([]);
  const goNext = useCallback((nextCursor: string | null) => {
    if (nextCursor === null) return;
    setHistory((current) => [...current, cursor]);
    setCursor(nextCursor);
  }, [cursor]);
  const goPrevious = useCallback(() => {
    if (history.length === 0) return;
    const previous = history[history.length - 1];
    setHistory(history.slice(0, -1));
    setCursor(previous);
  }, [history]);
  const goFirst = useCallback(() => {
    setCursor(undefined);
    setHistory([]);
  }, []);
  return { cursor, canGoPrevious: history.length > 0, goNext, goPrevious, goFirst, reset: goFirst };
}
