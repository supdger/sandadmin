import { useRef, useState } from 'react';

import { Button, Card, Input, Modal, Select, Table, Tag, TextArea, Toast, Typography } from '@douyinfe/semi-ui';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  ingestKnowledgeDocument,
  listKnowledgeDocuments,
  type KnowledgeCollection,
  type KnowledgeDocument,
} from '@/api/v1/knowledge';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { adminErrorMessage } from '@/lib/adminError';
import { isAdminApiError } from '@/lib/adminClient';
import { formatDateTime } from '@/lib/format';

const MAX_CONTENT_BYTES = 2_000_000;

interface IngestInput {
  collectionId: string;
  title: string;
  content: string;
  origin: 'paste' | 'file';
  replace?: boolean;
}

export interface KnowledgeDocumentPanelProps {
  collections: KnowledgeCollection[];
  canIngest: boolean;
}

export function KnowledgeDocumentPanel({ collections, canIngest }: KnowledgeDocumentPanelProps) {
  const { t } = useTranslation('knowledge');
  const queryClient = useQueryClient();
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const [chosenCollectionId, setChosenCollectionId] = useState<string | null>(null);
  const [title, setTitle] = useState('');
  const [content, setContent] = useState('');
  const [formError, setFormError] = useState<string | null>(null);
  const [replaceCandidate, setReplaceCandidate] = useState<IngestInput | null>(null);

  const fallbackCollectionId = (collections.find((item) => item.status === 1) ?? collections[0])?.id ?? '';
  const collectionId = chosenCollectionId !== null && collections.some((item) => item.id === chosenCollectionId)
    ? chosenCollectionId
    : fallbackCollectionId;
  const documentsQuery = useQuery({
    queryKey: ['knowledge', 'documents', collectionId],
    queryFn: () => listKnowledgeDocuments(collectionId),
    enabled: collectionId !== '',
  });

  const ingestMutation = useMutation({
    mutationFn: (input: IngestInput) => ingestKnowledgeDocument(input.collectionId, {
      title: input.title,
      content: input.content,
      ...(input.replace === true ? { replace: true } : {}),
    }),
    onSuccess: async (receipt, input) => {
      Toast.success(t('documents.ingestSuccess', { count: receipt.chunk_count }));
      if (input.origin === 'paste') {
        setTitle('');
        setContent('');
      }
      setFormError(null);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['knowledge', 'documents', input.collectionId] }),
        queryClient.invalidateQueries({ queryKey: ['v1', 'ai-knowledge-collections'] }),
      ]);
    },
    onError: (error, input) => {
      if (input.replace !== true && isAdminApiError(error) && error.fields?.replace !== undefined) {
        setReplaceCandidate(input);
        return;
      }
      setFormError(adminErrorMessage(error, t('documents.ingestFailed')));
    },
  });

  const refresh = () => void documentsQuery.refetch();
  const documents = documentsQuery.data?.items ?? [];
  const currentCollection = collections.find((item) => item.id === collectionId);
  const ingestDisabled = !canIngest || collectionId === '' || currentCollection?.status !== 1 || ingestMutation.isPending;

  const submitPaste = () => {
    const cleanTitle = title.trim();
    const cleanContent = content.trim();
    if (collectionId === '') {
      setFormError(t('documents.chooseCollection'));
      return;
    }
    if (cleanTitle === '') {
      setFormError(t('documents.titleRequired'));
      return;
    }
    if (cleanContent === '') {
      setFormError(t('documents.contentRequired'));
      return;
    }
    if (new Blob([cleanContent]).size > MAX_CONTENT_BYTES) {
      setFormError(t('documents.tooLarge'));
      return;
    }
    ingestMutation.mutate({ collectionId, title: cleanTitle, content: cleanContent, origin: 'paste' });
  };

  const submitFile = async (file: File | undefined) => {
    if (!file) {
      return;
    }
    const lowerName = file.name.toLowerCase();
    if (!lowerName.endsWith('.md') && !lowerName.endsWith('.txt')) {
      setFormError(t('documents.fileTypeError'));
      return;
    }
    if (file.size === 0) {
      setFormError(t('documents.fileEmpty'));
      return;
    }
    if (file.size > MAX_CONTENT_BYTES) {
      setFormError(t('documents.tooLarge'));
      return;
    }
    if (collectionId === '') {
      setFormError(t('documents.chooseCollection'));
      return;
    }
    const text = await file.text();
    if (text.trim() === '') {
      setFormError(t('documents.fileEmpty'));
      return;
    }
    const fileTitle = file.name.replace(/\.(md|txt)$/i, '').trim() || file.name;
    ingestMutation.mutate({ collectionId, title: fileTitle, content: text, origin: 'file' });
  };

  const columns = [
    {
      title: t('documents.columns.title'),
      dataIndex: 'title',
      render: (value: string, row: KnowledgeDocument) => (
        <div className="flex min-w-0 flex-col">
          <Typography.Text strong ellipsis={{ showTooltip: true }}>{value}</Typography.Text>
          <Typography.Text size="small" type="tertiary" ellipsis={{ showTooltip: true }}>{row.source_uri || row.source_key}</Typography.Text>
        </div>
      ),
    },
    {
      title: t('documents.columns.state'),
      width: 150,
      render: (_: unknown, row: KnowledgeDocument) => (
        <div className="flex flex-wrap gap-1">
          <Tag color={row.chunk_count > 0 ? 'green' : 'orange'} size="small">
            {t('documents.chunks', { count: row.chunk_count })}
          </Tag>
          {row.version > 1 ? <Tag color="blue" size="small">v{row.version}</Tag> : null}
        </div>
      ),
    },
    {
      title: t('documents.columns.updateTime'),
      dataIndex: 'update_time',
      width: 150,
      render: (value: string) => <Typography.Text size="small" type="secondary">{formatDateTime(value)}</Typography.Text>,
    },
  ];

  return (
    <Card
      title={t('documents.title')}
      headerExtraContent={(
        <Button size="small" onClick={refresh} loading={documentsQuery.isFetching} disabled={collectionId === ''}>
          {t('actions.refresh')}
        </Button>
      )}
    >
      <div className="flex flex-col gap-4">
        <div className="grid gap-3 lg:grid-cols-[240px_1fr_auto_auto]">
          <Select
            aria-label={t('documents.collectionLabel')}
            value={collectionId}
            optionList={collections.map((item) => ({
              value: item.id,
              label: item.status === 1 ? item.title : `${item.title}（${t('collections.status.disabled')}）`,
            }))}
            onChange={(value) => setChosenCollectionId(String(value))}
            placeholder={t('documents.chooseCollection')}
            disabled={collections.length === 0}
          />
          <Input
            aria-label={t('documents.titleLabel')}
            value={title}
            onChange={setTitle}
            placeholder={t('documents.titlePlaceholder')}
            maxLength={255}
            disabled={!canIngest}
          />
          <Button disabled={ingestDisabled} onClick={() => fileInputRef.current?.click()}>
            {t('documents.uploadFile')}
          </Button>
          <Button type="primary" theme="solid" disabled={ingestDisabled} loading={ingestMutation.isPending} onClick={submitPaste}>
            {t('documents.ingestPaste')}
          </Button>
        </div>
        <TextArea
          aria-label={t('documents.contentLabel')}
          value={content}
          onChange={setContent}
          placeholder={t('documents.contentPlaceholder')}
          rows={4}
          disabled={!canIngest}
        />
        <input
          ref={fileInputRef}
          data-testid="knowledge-file-input"
          type="file"
          accept=".md,.txt,text/plain,text/markdown"
          className="hidden"
          onChange={(event) => {
            void submitFile(event.target.files?.[0]);
            event.target.value = '';
          }}
        />
        {formError ? <Typography.Text type="danger">{formError}</Typography.Text> : null}
        {!canIngest ? <Typography.Text type="tertiary" size="small">{t('documents.noPermission')}</Typography.Text> : null}

        <Modal
          title={t('documents.replaceTitle')}
          visible={replaceCandidate !== null}
          okText={t('documents.replaceOk')}
          cancelText={t('documents.replaceCancel')}
          confirmLoading={ingestMutation.isPending && replaceCandidate?.replace === true}
          onCancel={() => setReplaceCandidate(null)}
          onOk={() => {
            if (replaceCandidate !== null) {
              const next = { ...replaceCandidate, replace: true };
              setReplaceCandidate(null);
              ingestMutation.mutate(next);
            }
          }}
        >
          <Typography.Text>{t('documents.replaceContent', { title: replaceCandidate?.title ?? '' })}</Typography.Text>
        </Modal>

        {collections.length === 0 ? (
          <Empty title={t('documents.noCollection')} />
        ) : documentsQuery.isPending ? (
          <Table columns={columns} dataSource={[]} loading pagination={false} />
        ) : documentsQuery.isError ? (
          <ErrorState kind="error" error={documentsQuery.error} onRetry={refresh} showHome={false} />
        ) : (
          <Table<KnowledgeDocument>
            columns={columns}
            dataSource={documents}
            rowKey="id"
            pagination={false}
            empty={<Empty title={t('documents.emptyTitle')} description={t('documents.emptyDescription')} />}
          />
        )}
      </div>
    </Card>
  );
}
