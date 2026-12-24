import { useEffect, useRef, useState } from 'react';

import type { LogResult } from '@/api/v1/logs';
import { useUrlQuery, type UrlQueryFields, type UrlQueryValues } from '@/hooks/useUrlQuery';

export const LOG_URL_FIELDS: UrlQueryFields = {
  keyword: {},
  result: {},
  module: {},
  start_time: {},
  end_time: {},
  page: { kind: 'number', defaultValue: 1 },
  page_size: { kind: 'number', defaultValue: 20 },
};

export interface LogQueryState {
  keyword: string;
  keywordInput: string;
  result: LogResult | undefined;
  module: string | undefined;
  startTime: string | undefined;
  endTime: string | undefined;
  page: number;
  pageSize: number;
  hasFilters: boolean;
  setKeywordInput: (value: string) => void;
  setValues: (patch: UrlQueryValues, options?: { replace?: boolean }) => void;
  clearFilters: () => void;
}

/** 日志页共用的 URL 查询状态；关键词防抖 300ms 后写入地址栏。 */
export function useLogQueryState(): LogQueryState {
  const { values, setValues } = useUrlQuery(LOG_URL_FIELDS);
  const keyword = (values.keyword as string | undefined) ?? '';
  const result = values.result as LogResult | undefined;
  const module = values.module as string | undefined;
  const startTime = values.start_time as string | undefined;
  const endTime = values.end_time as string | undefined;
  const page = (values.page as number) ?? 1;
  const pageSize = (values.page_size as number) ?? 20;

  const [keywordInput, setKeywordInput] = useState(keyword);
  const lastPushedKeyword = useRef<string | undefined>(undefined);
  useEffect(() => {
    if (keyword !== lastPushedKeyword.current) {
      lastPushedKeyword.current = keyword;
      setKeywordInput(keyword);
    }
  }, [keyword]);
  useEffect(() => {
    const timer = setTimeout(() => {
      const next = keywordInput.trim();
      if (next !== keyword) {
        lastPushedKeyword.current = next;
        setValues({ keyword: next || undefined, page: 1 });
      }
    }, 300);
    return () => clearTimeout(timer);
  }, [keywordInput, keyword, setValues]);

  const hasFilters = Boolean(keyword || result || module || startTime || endTime);
  const clearFilters = () => {
    lastPushedKeyword.current = '';
    setKeywordInput('');
    setValues({
      keyword: undefined,
      result: undefined,
      module: undefined,
      start_time: undefined,
      end_time: undefined,
      page: 1,
    });
  };

  return {
    keyword,
    keywordInput,
    result,
    module,
    startTime,
    endTime,
    page,
    pageSize,
    hasFilters,
    setKeywordInput,
    setValues,
    clearFilters,
  };
}
