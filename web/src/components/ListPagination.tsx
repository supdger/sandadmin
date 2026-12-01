import { Pagination, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

export interface ListPaginationProps {
  total: number;
  page: number;
  pageSize: number;
  onChange: (page: number, pageSize: number) => void;
}

/** 列表底栏：总条数、每页条数和页码固定在表格下方可见。 */
export function ListPagination({ total, page, pageSize, onChange }: ListPaginationProps) {
  const { t } = useTranslation('common');
  const pageSizeOpts = Array.from(new Set([10, 20, 50, 100, pageSize])).sort((a, b) => a - b);

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-[var(--semi-color-border)] bg-[var(--semi-color-bg-1)] px-3 py-2">
      <Typography.Text type="secondary" size="small">
        {t('list.total', { count: total })}
      </Typography.Text>
      <Pagination
        total={total}
        currentPage={page}
        pageSize={pageSize}
        pageSizeOpts={pageSizeOpts}
        showSizeChanger
        onChange={onChange}
      />
    </div>
  );
}
