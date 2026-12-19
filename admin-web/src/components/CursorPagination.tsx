import { Button, Space } from '@douyinfe/semi-ui';

export interface CursorPaginationProps {
  hasMore: boolean;
  canGoPrevious: boolean;
  loading?: boolean;
  onFirst: () => void;
  onPrevious: () => void;
  onNext: () => void;
  firstLabel: string;
  previousLabel: string;
  nextLabel: string;
}

/** 游标分页控件：不展示伪造的总数或页码，只根据后端确认的位置前进/后退。 */
export function CursorPagination({
  hasMore,
  canGoPrevious,
  loading,
  onFirst,
  onPrevious,
  onNext,
  firstLabel,
  previousLabel,
  nextLabel,
}: CursorPaginationProps) {
  if (!hasMore && !canGoPrevious) return null;
  return (
    <div className="flex justify-center py-3">
      <Space>
        <Button disabled={!canGoPrevious || loading} onClick={onFirst}>{firstLabel}</Button>
        <Button disabled={!canGoPrevious || loading} onClick={onPrevious}>{previousLabel}</Button>
        <Button disabled={!hasMore} loading={loading} onClick={onNext}>{nextLabel}</Button>
      </Space>
    </div>
  );
}
