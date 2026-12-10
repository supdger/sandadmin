import { useEffect, useRef, useState } from 'react';

import { Button, Modal, Toast, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import { adminProblemReport, queryCodeOf } from '@/lib/adminError';
import { AdminApiError } from '@/lib/adminClient';
import { onAppEvent } from '@/lib/eventBus';

const DEDUPE_MS = 5000;

async function copyText(text: string): Promise<boolean> {
  const clipboard = typeof navigator === 'undefined' ? undefined : navigator.clipboard;
  if (!clipboard?.writeText) return false;
  try {
    await clipboard.writeText(text);
    return true;
  } catch {
    return false;
  }
}

/** 全局系统故障弹窗；页面内的重试/返回入口继续保留在原位。 */
export function SystemErrorHost() {
  const { t } = useTranslation();
  const [requestId, setRequestId] = useState<string | undefined>();
  const [visible, setVisible] = useState(false);
  const shownAt = useRef(new Map<string, number>());

  useEffect(
    () =>
      onAppEvent('system:error', (event) => {
        const code = queryCodeOf(event.requestId);
        const now = Date.now();
        const last = shownAt.current.get(code) ?? 0;
        if (now - last < DEDUPE_MS) return;
        shownAt.current.set(code, now);
        setRequestId(event.requestId);
        setVisible(true);
      }),
    [],
  );

  const queryCode = queryCodeOf(requestId);
  const copyReport = () => {
    const error = new AdminApiError({
      code: 'INTERNAL_ERROR',
      message: t('errors.system.message'),
      httpStatus: 500,
      requestId,
      method: 'GET',
      url: '',
    });
    void copyText(adminProblemReport(error)).then((copied) => {
      if (copied) Toast.success(t('errors.system.copied'));
      else Toast.error(t('errors.system.copyFailed'));
    });
  };

  return (
    <Modal
      visible={visible}
      title={t('errors.system.modalTitle')}
      onCancel={() => setVisible(false)}
      footer={
        <Button theme="solid" onClick={copyReport}>
          {t('errors.system.copy')}
        </Button>
      }
      width={420}
      centered
      zIndex={1100}
    >
      <div className="flex flex-col gap-3">
        <Typography.Text>{t('errors.system.message')}</Typography.Text>
        <div className="flex items-baseline gap-2">
          <Typography.Text strong>{t('errors.system.queryCode')}</Typography.Text>
          <Typography.Title heading={4} style={{ margin: 0 }}>
            {queryCode}
          </Typography.Title>
        </div>
        <Typography.Text type="secondary" size="small">
          {t('errors.system.tellSupport', { code: queryCode })}
        </Typography.Text>
      </div>
    </Modal>
  );
}
