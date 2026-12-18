import { Button, Card, Spin, Typography } from '@douyinfe/semi-ui';
import { IconDelete, IconEdit, IconPlus } from '@douyinfe/semi-icons';
import { useTranslation } from 'react-i18next';

import type { AiConversation } from '@/api/v1/ai';
import { Empty } from '@/components/Empty';
import { formatDateTime } from '@/lib/format';

export interface ConversationSidebarProps {
  conversations: AiConversation[];
  selectedId: string | null;
  loading: boolean;
  loadingMore: boolean;
  hasMore: boolean;
  canCreate: boolean;
  canRename: boolean;
  canDelete: boolean;
  creating: boolean;
  onCreate: () => void;
  onSelect: (conversation: AiConversation) => void;
  onRename: (conversation: AiConversation) => void;
  onDelete: (conversation: AiConversation) => void;
  onLoadMore: () => void;
}

export function ConversationSidebar({
  conversations,
  selectedId,
  loading,
  loadingMore,
  hasMore,
  canCreate,
  canRename,
  canDelete,
  creating,
  onCreate,
  onSelect,
  onRename,
  onDelete,
  onLoadMore,
}: ConversationSidebarProps) {
  const { t } = useTranslation('ai');
  return (
    <Card className="flex min-h-[560px] flex-col overflow-hidden" bodyStyle={{ display: 'flex', flexDirection: 'column', gap: 12, minHeight: 0 }}>
      <Button theme="solid" type="primary" icon={<IconPlus />} loading={creating} disabled={!canCreate} onClick={onCreate} block>
        {t('newConversation')}
      </Button>
      <div className="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto">
        {loading ? (
          <div className="flex justify-center py-10"><Spin /></div>
        ) : conversations.length === 0 ? (
          <Empty title={t('emptyConversations')} />
        ) : (
          conversations.map((conversation) => {
            const selected = conversation.id === selectedId;
            return (
              <div
                key={conversation.id}
                role="button"
                tabIndex={0}
                className={`cursor-pointer rounded border p-3 ${selected ? 'border-[var(--semi-color-primary)] bg-[var(--semi-color-primary-light-default)]' : 'border-[var(--semi-color-border)]'}`}
                onClick={() => onSelect(conversation)}
                onKeyDown={(event) => {
                  if (event.target !== event.currentTarget) {
                    return;
                  }
                  if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    onSelect(conversation);
                  }
                }}
              >
                <div className="flex items-start justify-between gap-2">
                  <Typography.Text strong ellipsis={{ rows: 1, showTooltip: true }} style={{ flex: 1 }}>
                    {conversation.title || t('untitled')}
                  </Typography.Text>
                  <span className="flex shrink-0 items-center">
                    {canRename ? (
                      <Button
                        size="small"
                        theme="borderless"
                        icon={<IconEdit />}
                        aria-label={t('rename')}
                        onClick={(event) => {
                          event.stopPropagation();
                          onRename(conversation);
                        }}
                      />
                    ) : null}
                    {canDelete ? (
                      <Button
                        size="small"
                        theme="borderless"
                        type="danger"
                        icon={<IconDelete />}
                        aria-label={t('delete')}
                        onClick={(event) => {
                          event.stopPropagation();
                          onDelete(conversation);
                        }}
                      />
                    ) : null}
                  </span>
                </div>
                <Typography.Text type="tertiary" size="small">
                  {formatDateTime(conversation.last_message_time ?? conversation.update_time)}
                </Typography.Text>
              </div>
            );
          })
        )}
      </div>
      {hasMore ? (
        <Button loading={loadingMore} onClick={onLoadMore} block>
          {loadingMore ? t('loadingMore') : t('loadMore')}
        </Button>
      ) : null}
    </Card>
  );
}
