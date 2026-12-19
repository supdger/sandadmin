import { Collapse, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';

import type { JsonObject } from '@/components/a2ui/types';
import { ToolCallList, type ToolCallProgress } from '@/pages/ai/workbench/ToolCallList';

interface CaseLookupSummary {
  case_no: string;
  found: boolean;
  title: string;
  summary: string;
  stage: string;
}

function toolColor(state: string): TagColor {
  if (state === 'succeeded') return 'green';
  if (state === 'failed') return 'red';
  return 'blue';
}

function asCaseLookupSummary(output: JsonObject | undefined): CaseLookupSummary | null {
  if (!output) {
    return null;
  }
  const caseNo = output.case_no;
  const found = output.found;
  const title = output.title;
  const summary = output.summary;
  const stage = output.stage;
  if (
    typeof caseNo !== 'string' ||
    typeof found !== 'boolean' ||
    typeof title !== 'string' ||
    typeof summary !== 'string' ||
    typeof stage !== 'string'
  ) {
    return null;
  }
  return { case_no: caseNo, found, title, summary, stage };
}

export interface LvxuToolListProps {
  calls: ToolCallProgress[];
}

/** 律序工具进度：案卷查询只展示业务摘要，当事人姓名等敏感字段不上屏。 */
export function LvxuToolList({ calls }: LvxuToolListProps) {
  const { t } = useTranslation('lvxu');
  const caseCalls = calls.filter((call) => call.tool === 'lvxu_case_lookup');
  const otherCalls = calls.filter((call) => call.tool !== 'lvxu_case_lookup');

  if (calls.length === 0) {
    return null;
  }

  return (
    <div className="flex flex-col gap-2">
      {caseCalls.length > 0 ? (
        <Collapse defaultActiveKey="lvxu-case-tools">
          <Collapse.Panel itemKey="lvxu-case-tools" header={t('tools.caseLookupTitle', { count: caseCalls.length })}>
            <div className="flex flex-col gap-2">
              {caseCalls.map((call) => {
                const summary = asCaseLookupSummary(call.output);
                return (
                  <div key={call.key} className="rounded border border-[var(--semi-color-border)] p-3">
                    <div className="mb-2 flex flex-wrap items-center gap-2">
                      <Typography.Text strong size="small">{t('tools.caseLookup')}</Typography.Text>
                      <Tag size="small" color={toolColor(call.state)}>
                        {t(`tools.states.${call.state}`, { defaultValue: call.state })}
                      </Tag>
                      <Typography.Text type="tertiary" size="small">{t('tools.redacted')}</Typography.Text>
                    </div>
                    {call.error_code ? (
                      <Typography.Text type="danger" size="small">{call.error_code}</Typography.Text>
                    ) : null}
                    {summary ? (
                      <dl className="m-0 grid grid-cols-1 gap-2 text-sm md:grid-cols-[96px_1fr]">
                        <dt className="text-[var(--semi-color-text-2)]">{t('tools.caseNo')}</dt>
                        <dd className="m-0">{summary.case_no}</dd>
                        <dt className="text-[var(--semi-color-text-2)]">{t('tools.found')}</dt>
                        <dd className="m-0">{summary.found ? t('tools.foundYes') : t('tools.foundNo')}</dd>
                        {summary.title ? (
                          <>
                            <dt className="text-[var(--semi-color-text-2)]">{t('tools.caseTitle')}</dt>
                            <dd className="m-0">{summary.title}</dd>
                          </>
                        ) : null}
                        {summary.stage ? (
                          <>
                            <dt className="text-[var(--semi-color-text-2)]">{t('tools.stage')}</dt>
                            <dd className="m-0">{summary.stage}</dd>
                          </>
                        ) : null}
                        <dt className="text-[var(--semi-color-text-2)]">{t('tools.summary')}</dt>
                        <dd className="m-0 whitespace-pre-wrap">{summary.summary}</dd>
                      </dl>
                    ) : (
                      <Typography.Text type="tertiary" size="small">{t('tools.waiting')}</Typography.Text>
                    )}
                  </div>
                );
              })}
            </div>
          </Collapse.Panel>
        </Collapse>
      ) : null}
      <ToolCallList calls={otherCalls} />
    </div>
  );
}
