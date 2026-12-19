import '@douyinfe/semi-ui/react19-adapter';

import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { ConversationSidebar } from './ConversationSidebar';

const conversation = {
  id: '21',
  org_id: '1',
  actor_id: '2',
  provider_id: '11',
  agent_key: 'sandadmin.assistant',
  title: '产品问题',
  version: 1,
  last_message_time: null,
  create_time: null,
  update_time: null,
};

describe('ConversationSidebar', () => {
  it('焦点在重命名按钮时按 Enter 不选中整行', async () => {
    const onSelect = vi.fn();
    const onRename = vi.fn();
    render(
      <ConversationSidebar
        conversations={[conversation]}
        selectedId={null}
        loading={false}
        loadingMore={false}
        hasMore={false}
        canCreate
        canRename
        canDelete
        creating={false}
        onCreate={vi.fn()}
        onSelect={onSelect}
        onRename={onRename}
        onDelete={vi.fn()}
        onLoadMore={vi.fn()}
      />,
    );

    screen.getByRole('button', { name: '重命名' }).focus();
    await userEvent.keyboard('{Enter}');

    expect(onRename).toHaveBeenCalledWith(conversation);
    expect(onSelect).not.toHaveBeenCalled();
  });
});
