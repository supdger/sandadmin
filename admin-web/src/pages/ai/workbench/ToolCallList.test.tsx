import '@douyinfe/semi-ui/react19-adapter';

import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { ToolCallList } from './ToolCallList';

describe('ToolCallList', () => {
  it('折叠展示工具结果并隐藏敏感字段', async () => {
    render(
      <ToolCallList
        calls={[
          {
            key: 'call-1',
            tool: 'law_search',
            state: 'succeeded',
            error_code: null,
            output: { count: 1, api_key: 'secret-value', nested: { token: 'secret-token' } },
          },
        ]}
      />,
    );

    await userEvent.click(screen.getByText('工具调用（1）'));
    expect(await screen.findByText('law_search')).toBeInTheDocument();
    expect(screen.queryByText(/secret-value|secret-token/)).not.toBeInTheDocument();
    expect(document.body.textContent).toContain('******');
  });
});
