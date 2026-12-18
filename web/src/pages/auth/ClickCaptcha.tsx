import { useRef, useState } from 'react';

import { Button, Spin, Typography } from '@douyinfe/semi-ui';
import { IconRefresh } from '@douyinfe/semi-icons';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { getCaptcha, verifyCaptcha } from '@/api/auth';
import { SystemErrorNotice } from '@/components/SystemErrorNotice';
import { adminErrorMessage } from '@/lib/adminError';

const CHAR_COUNT = 3;

export interface ClickCaptchaProps {
  /** Called once the backend accepts the clicked points. */
  onVerified: (captchaId: string, points: number[]) => void;
}

/**
 * Self-hosted click-to-select captcha ("自研极简点选验证码"): the backend
 * returns an image with scattered characters and keeps the expected centers;
 * the user clicks them in order and the points are verified server-side.
 * No third-party service is involved.
 */
export function ClickCaptcha({ onVerified }: ClickCaptchaProps) {
  const { t } = useTranslation('auth');
  const boxRef = useRef<HTMLDivElement>(null);
  const [epoch, setEpoch] = useState(1);
  const [points, setPoints] = useState<number[]>([]);
  const [verifying, setVerifying] = useState(false);
  const [passed, setPassed] = useState(false);
  const [failed, setFailed] = useState(false);
  // Backend rejections carry their own plain-language reason; a bare `false`
  // result has none and falls back to the generic copy.
  const [failMessage, setFailMessage] = useState<string | null>(null);
  const [cursor, setCursor] = useState<[number, number]>([150, 100]);
  const [keyboardActive, setKeyboardActive] = useState(false);

  const captchaQuery = useQuery({
    queryKey: ['auth', 'captcha', epoch],
    queryFn: getCaptcha,
    retry: false,
    // Captchas are single-use server-side — never serve a stale image.
    gcTime: 0,
    staleTime: 0,
  });
  const captcha = captchaQuery.data;
  const ready = Boolean(captcha) && !verifying && !passed;

  const refresh = () => {
    setPoints([]);
    setFailed(false);
    setFailMessage(null);
    setPassed(false);
    setEpoch((n) => n + 1);
  };

  const addPoint = (x: number, y: number) => {
    if (!captcha || !ready) return;
    const next = [...points, x, y];
    setPoints(next);

    if (next.length === CHAR_COUNT * 2) {
      setVerifying(true);
      verifyCaptcha(captcha.captchaId, next)
        .then((ok) => {
          setVerifying(false);
          if (ok) {
            setPassed(true);
            onVerified(captcha.captchaId, next);
          } else {
            setFailed(true);
            setFailMessage(null);
            setEpoch((n) => n + 1);
            setPoints([]);
          }
        })
        .catch((e: unknown) => {
          setVerifying(false);
          setFailed(true);
          setFailMessage(adminErrorMessage(e, t('login.captchaFailed')));
          setEpoch((n) => n + 1);
          setPoints([]);
        });
    }
  };

  const handleClick = (e: React.MouseEvent<HTMLDivElement>) => {
    const rect = boxRef.current?.getBoundingClientRect();
    addPoint(
      Math.round(e.clientX - (rect?.left ?? 0)),
      Math.round(e.clientY - (rect?.top ?? 0)),
    );
  };

  const handleKeyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
    if (!ready) return;
    const step = e.shiftKey ? 1 : 8;
    const [x, y] = cursor;
    const moves: Record<string, [number, number]> = {
      ArrowLeft: [-step, 0],
      ArrowRight: [step, 0],
      ArrowUp: [0, -step],
      ArrowDown: [0, step],
    };
    const move = moves[e.key];
    if (move) {
      e.preventDefault();
      setCursor([
        Math.min(300, Math.max(0, x + move[0])),
        Math.min(160, Math.max(0, y + move[1])),
      ]);
      return;
    }
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      if (!e.repeat) {
        addPoint(x, y);
      }
    }
  };

  return (
    <div data-testid="click-captcha" className="flex flex-col gap-2">
      <Typography.Text type="secondary" size="small">
        {t('login.captchaTip')}
      </Typography.Text>
      <div
        ref={boxRef}
        data-testid="captcha-box"
        onClick={handleClick}
        onKeyDown={handleKeyDown}
        onFocus={() => setKeyboardActive(true)}
        onBlur={() => setKeyboardActive(false)}
        tabIndex={ready ? 0 : -1}
        aria-label={t('login.captchaKeyboard')}
        className="relative self-start"
        style={{ cursor: ready ? 'pointer' : 'default' }}
      >
        {captchaQuery.isError ? (
          <div className="flex items-center justify-center" style={{ width: 300, height: 160 }}>
            <SystemErrorNotice
              error={captchaQuery.error}
              onRetry={() => void captchaQuery.refetch()}
              fallback={<Spin />}
            />
          </div>
        ) : captcha ? (
          <img
            data-testid="captcha-image"
            data-captcha-id={captcha.captchaId}
            src={captcha.imageDataUrl}
            alt={t('login.captchaTip')}
            draggable={false}
            style={{ display: 'block', userSelect: 'none' }}
          />
        ) : (
          <div className="flex items-center justify-center" style={{ width: 300, height: 160 }}>
            <Spin />
          </div>
        )}
        {Array.from({ length: Math.floor(points.length / 2) }, (_, i) => (
          <span
            key={i}
            className="absolute flex items-center justify-center"
            style={{
              left: points[i * 2] - 11,
              top: points[i * 2 + 1] - 11,
              width: 22,
              height: 22,
              borderRadius: 'var(--semi-border-radius-circle)',
              background: 'var(--semi-color-primary)',
              color: 'var(--semi-color-white)',
              fontSize: 'var(--semi-font-size-small)',
              pointerEvents: 'none',
            }}
          >
            {i + 1}
          </span>
        ))}
        {keyboardActive && ready ? (
          <span
            data-testid="captcha-keyboard-cursor"
            aria-hidden="true"
            className="absolute flex items-center justify-center"
            style={{
              left: cursor[0] - 10,
              top: cursor[1] - 10,
              width: 20,
              height: 20,
              border: '2px solid var(--semi-color-primary)',
              borderRadius: 'var(--semi-border-radius-circle)',
              color: 'var(--semi-color-primary)',
              fontWeight: 700,
              pointerEvents: 'none',
              boxSizing: 'border-box',
            }}
          >
            +
          </span>
        ) : null}
      </div>
      <div className="flex items-center gap-2">
        <Button
          size="small"
          icon={<IconRefresh />}
          onClick={refresh}
          disabled={captchaQuery.isPending || verifying}
        >
          {t('login.captchaRefresh')}
        </Button>
        {verifying ? (
          <Typography.Text size="small" type="secondary">
            {t('login.captchaVerifying')}
          </Typography.Text>
        ) : null}
        {passed ? (
          <Typography.Text size="small" type="success" data-testid="captcha-ok">
            {t('login.captchaOk')}
          </Typography.Text>
        ) : null}
        {failed ? (
          <Typography.Text size="small" type="danger">
            {failMessage ?? t('login.captchaFailed')}
          </Typography.Text>
        ) : null}
      </div>
    </div>
  );
}
