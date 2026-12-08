import '@douyinfe/semi-ui/react19-adapter';

import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import { CursorPagination } from './CursorPagination';

describe('CursorPagination', () => {
  it('keepsCurrentPageOnRetry', async () => {
    const onNext = vi.fn();
    const onPrevious = vi.fn();
    const onFirst = vi.fn();
    const view = render(
      <CursorPagination
        hasMore
        canGoPrevious
        onFirst={onFirst}
        onPrevious={onPrevious}
        onNext={onNext}
        firstLabel="首页"
        previousLabel="上一页"
        nextLabel="下一页"
      />,
    );

    await userEvent.click(screen.getByRole('button', { name: '下一页' }));
    expect(onNext).toHaveBeenCalledTimes(1);
    view.rerender(
      <CursorPagination
        hasMore
        canGoPrevious
        loading
        onFirst={onFirst}
        onPrevious={onPrevious}
        onNext={onNext}
        firstLabel="首页"
        previousLabel="上一页"
        nextLabel="下一页"
      />,
    );
    expect(screen.getByRole('button', { name: '上一页' })).toBeDisabled();
    expect(screen.getByRole('button', { name: '首页' })).toBeDisabled();
  });
});
