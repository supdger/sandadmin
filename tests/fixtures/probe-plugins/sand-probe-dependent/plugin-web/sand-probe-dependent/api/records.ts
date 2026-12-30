export interface RecordsSummary {
  plugin: string;
  state: string;
  table: string;
}

export async function fetchRecordsSummary(): Promise<RecordsSummary> {
  const response = await fetch('/api/admin/v1/plugin/sand-probe-dependent/records', {
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
  });
  if (!response.ok) {
    throw new Error('示例记录加载失败');
  }
  const body = await response.json() as { data?: RecordsSummary };
  if (!body.data) {
    throw new Error('示例记录响应缺少 data');
  }

  return body.data;
}
