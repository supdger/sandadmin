import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { server } from '@/mocks/server';
import { __authMock } from '@/mocks/handlers/auth';
import { ClickCaptcha } from './ClickCaptcha';

const base = env.apiBaseUrl;

function renderCaptcha() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  render(
    <QueryClientProvider client={queryClient}>
      <ClickCaptcha onVerified={() => undefined} />
    </QueryClientProvider>,
  );
}

describe('ClickCaptcha', () => {
  it('shows the unified system notice and recovers via retry on HTTP 5xx', async () => {
    let calls = 0;
    server.use(
      http.get(`${base}/admin/v1/auth/captcha`, () => {
        calls += 1;
        if (calls === 1) {
          return HttpResponse.json({ code: 5000, message: 'boom', data: null }, { status: 500 });
        }
        return HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: {
            captchaId: 'captcha-ok',
            imageDataUrl: 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg"/>',
          },
          request_id: 'v1-captcha-test',
        });
      }),
    );

    renderCaptcha();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '复制问题信息' })).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: '重试' }));

    expect(await screen.findByTestId('captcha-image')).toBeInTheDocument();
  });

  it('shows the backend reason verbatim when verify is rejected', async () => {
    server.use(
      http.post(`${base}/admin/v1/auth/captcha/verify`, () =>
        HttpResponse.json(
          {
            code: 'CAPTCHA_INVALID',
            message: '点选验证暂时不可用，请稍后再试',
            fields: {},
            request_id: 'v1-captcha-test',
          },
          { status: 422 },
        ),
      ),
    );

    renderCaptcha();

    // Clicks are ignored until the captcha image has loaded.
    await screen.findByTestId('captcha-image');
    const box = screen.getByTestId('captcha-box');
    // Three clicks complete the point set and trigger the verify request.
    for (let i = 0; i < 3; i += 1) {
      fireEvent.click(box, { clientX: 40 + i * 30, clientY: 60 });
    }

    expect(await screen.findByText('点选验证暂时不可用，请稍后再试')).toBeInTheDocument();
    expect(screen.queryByText('点的位置不对，已换一张，请重新点选')).not.toBeInTheDocument();
  });

  it('lets keyboard users move the cursor and complete verification', async () => {
    renderCaptcha();

    const image = await screen.findByTestId('captcha-image');
    const captchaId = image.getAttribute('data-captcha-id');
    const centers = captchaId ? __authMock.captchaCenters(captchaId) : null;
    expect(centers).not.toBeNull();
    const box = screen.getByTestId('captcha-box');
    fireEvent.focus(box);

    const cursorPoint = (): [number, number] => {
      const cursor = screen.getByTestId('captcha-keyboard-cursor');
      return [
        Number.parseFloat(cursor.style.left) + 10,
        Number.parseFloat(cursor.style.top) + 10,
      ];
    };
    const moveCursor = (targetX: number, targetY: number) => {
      for (let guard = 0; guard < 240; guard += 1) {
        const [x, y] = cursorPoint();
        const dx = targetX - x;
        const dy = targetY - y;
        if (dx === 0 && dy === 0) return;
        if (dx !== 0) {
          fireEvent.keyDown(box, {
            key: dx < 0 ? 'ArrowLeft' : 'ArrowRight',
            shiftKey: Math.abs(dx) < 8,
          });
        } else {
          fireEvent.keyDown(box, {
            key: dy < 0 ? 'ArrowUp' : 'ArrowDown',
            shiftKey: Math.abs(dy) < 8,
          });
        }
      }
      throw new Error('keyboard cursor did not reach target');
    };

    for (let index = 0; index < (centers?.length ?? 0); index += 2) {
      moveCursor(centers?.[index] ?? 0, centers?.[index + 1] ?? 0);
      fireEvent.keyDown(box, { key: 'Enter' });
      if (index === 0) {
        fireEvent.keyDown(box, { key: 'Enter', repeat: true });
      }
    }

    expect(await screen.findByTestId('captcha-ok')).toBeInTheDocument();
  }, 10000);
});
