import { useEffect, useState } from 'react';

import { Input, Modal, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import { confirmSudo, createSudoChallenge, verifySudoChallenge } from '@/api/v1/security';
import { adminErrorMessage } from '@/lib/adminError';
import { onAppEvent, type AppEvents } from '@/lib/eventBus';

type SudoPrompt = AppEvents['sudo:required'];

/**
 * 全局高危操作二次确认。请求层收到 SUDO_REQUIRED 后在这里等待密码；
 * 确认成功会自动重试原请求，调用方仍按一次完整提交拿到结果。
 */
export function SudoPromptModal() {
  const { t } = useTranslation();
  const [queue, setQueue] = useState<SudoPrompt[]>([]);
  const [password, setPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [errorText, setErrorText] = useState<string | null>(null);
  const current = queue[0] ?? null;

  useEffect(
    () =>
      onAppEvent('sudo:required', (prompt) => {
        prompt.accept();
        setQueue((items) => [...items, prompt]);
      }),
    [],
  );

  const finishCurrent = () => {
    setQueue((items) => items.slice(1));
    setPassword('');
    setErrorText(null);
    setSubmitting(false);
  };

  const cancel = () => {
    if (submitting || !current) return;
    current.cancel();
    finishCurrent();
  };

  const submit = () => {
    if (!current || password === '') return;
    setSubmitting(true);
    setErrorText(null);
    void (async () => {
      try {
        let sudoToken: string | undefined;
        if (current.sudo) {
          // 每次提交都新签挑战：挑战短时有效，复用旧的只会撞上过期或已消费。
          const challenge = await createSudoChallenge({
            operation: current.sudo.operation,
            plugin_code: current.sudo.plugin_code,
            target_version: current.sudo.target_version ?? null,
            package_sha256: current.sudo.package_sha256 ?? null,
            request_hash: current.sudo.request_hash,
          });
          const approval = await verifySudoChallenge(challenge.challenge_id, password);
          sudoToken = approval.sudo_token;
        } else {
          await confirmSudo(password);
        }
        const retry = current.retry;
        finishCurrent();
        // 重试结果仍交还原调用方；这里只吞掉同一 promise 的二次 rejection。
        void retry(sudoToken).catch(() => undefined);
      } catch (error) {
        setErrorText(adminErrorMessage(error, t('sudo.failed')));
        setSubmitting(false);
      }
    })();
  };

  return (
    <Modal
      visible={current !== null}
      title={t('sudo.title')}
      width={420}
      okText={t('sudo.confirm')}
      cancelText={t('sudo.cancel')}
      confirmLoading={submitting}
      okButtonProps={{ disabled: password === '' }}
      onCancel={cancel}
      onOk={submit}
    >
      <div className="flex flex-col gap-3">
        <Typography.Paragraph style={{ margin: 0 }}>{t('sudo.description')}</Typography.Paragraph>
        <Input
          autoFocus
          type="password"
          value={password}
          onChange={setPassword}
          placeholder={t('sudo.password')}
          onEnterPress={submit}
        />
        {errorText ? <Typography.Text type="danger">{errorText}</Typography.Text> : null}
      </div>
    </Modal>
  );
}
