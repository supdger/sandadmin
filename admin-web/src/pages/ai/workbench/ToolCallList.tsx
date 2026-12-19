import { Collapse, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';

import type { JsonObject } from '@/components/a2ui/types';

export interface ToolCallProgress {
  key: string;
  tool: string;
  state: 'running' | 'succeeded' | 'failed' | string;
  error_code: string | null;
  output?: JsonObject;
}

function toolColor(state: string): TagColor {
  if (state === 'succeeded') return 'green';
  if (state === 'failed') return 'red';
  return 'blue';
}

function sensitiveKey(key: string): boolean {
  const normalized = key.replace(/[-_]/g, '').toLowerCase();
  return ['apikey', 'token', 'accesstoken', 'refreshtoken', 'secret', 'password', 'authorization'].some(
    (sensitive) => normalized === sensitive || normalized.endsWith(sensitive),
  );
}

function redactJson(value: unknown, key = ''): unknown {
  if (sensitiveKey(key)) {
    return '******';
  }
  if (Array.isArray(value)) {
    return value.map((item) => redactJson(item));
  }
  if (typeof value === 'object' && value !== null) {
    return Object.fromEntries(Object.entries(value).map(([itemKey, item]) => [itemKey, redactJson(item, itemKey)]));
  }
  return value;
}

function outputText(output: JsonObject | undefined): string {
  if (!output) return '';
  const text = JSON.stringify(redactJson(output), null, 2);
  return text.length > 2600 ? `${text.slice(0, 2597)}...` : text;
}

export interface ToolCallListProps {
  calls: ToolCallProgress[];
}

export function ToolCallList({ calls }: ToolCallListProps) {
  const { t } = useTranslation('ai');
  if (calls.length === 0) return null;
  return (
    <Collapse>
      <Collapse.Panel itemKey="tools" header={t('toolCalls', { count: calls.length })}>
        <div className="flex flex-col gap-2">
          {calls.map((call) => (
            <div key={call.key} className="rounded border border-[var(--semi-color-border)] p-2">
              <div className="mb-1 flex items-center gap-2">
                <Typography.Text strong size="small">{call.tool}</Typography.Text>
                <Tag size="small" color={toolColor(call.state)}>{t(`toolStates.${call.state}`, { defaultValue: call.state })}</Tag>
              </div>
              {call.error_code ? <Typography.Text type="danger" size="small">{call.error_code}</Typography.Text> : null}
              {call.output ? (
                <pre className="mt-1 max-h-40 overflow-auto rounded bg-[var(--semi-color-fill-1)] p-2 text-xs whitespace-pre-wrap">
                  {outputText(call.output)}
                </pre>
              ) : null}
            </div>
          ))}
        </div>
      </Collapse.Panel>
    </Collapse>
  );
}
