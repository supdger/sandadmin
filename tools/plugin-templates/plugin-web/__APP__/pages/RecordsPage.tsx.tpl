import { useEffect, useState } from 'react';
import { fetchRecordsSummary, type RecordsSummary } from '../api/records';

export default function RecordsPage() {
  const [summary, setSummary] = useState<RecordsSummary | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    fetchRecordsSummary().then(setSummary).catch((cause: unknown) => {
      setError(cause instanceof Error ? cause.message : '加载失败');
    });
  }, []);

  return (
    <main data-plugin-page="{{PLUGIN_CODE}}">
      <h1>{{PLUGIN_TITLE_HTML}}</h1>
      {error !== '' ? <p role="alert">{error}</p> : null}
      {summary === null ? <p>正在加载示例记录状态…</p> : (
        <dl>
          <dt>插件</dt>
          <dd>{summary.plugin}</dd>
          <dt>状态</dt>
          <dd>{summary.state}</dd>
          <dt>示例表</dt>
          <dd>{summary.table}</dd>
        </dl>
      )}
    </main>
  );
}
