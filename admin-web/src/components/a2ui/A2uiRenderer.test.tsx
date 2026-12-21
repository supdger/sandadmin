import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { A2uiRenderer } from './A2uiRenderer';
import { applyA2uiMessage } from './surface';
import { A2UI_CATALOG_ID, type A2uiSurface } from './types';
import { validateA2uiEnvelope } from './validate';

function makeSurface(): A2uiSurface {
  const validation = validateA2uiEnvelope({
    version: '1.0',
    createSurface: {
      surfaceId: 'surface_1',
      catalogId: A2UI_CATALOG_ID,
      components: [
        { id: 'root', component: 'Card', child: 'body' },
        { id: 'body', component: 'Column', children: ['title', 'button'] },
        { id: 'title', component: 'Text', text: '已查到 2 条结果' },
        {
          id: 'button',
          component: 'Button',
          child: 'button_text',
          action: { event: { name: 'refresh', userMessage: '请刷新', context: { tool: 'search' } } },
        },
        { id: 'button_text', component: 'Text', text: '刷新' },
      ],
    },
  });
  if (!validation.ok) {
    throw new Error('fixture invalid');
  }
  const surfaces = applyA2uiMessage({}, validation.envelope);
  return surfaces.surface_1;
}

describe('A2uiRenderer', () => {
  it('用 Semi 白名单组件渲染文本并回传 Button 动作', () => {
    const onAction = vi.fn();
    render(<A2uiRenderer surface={makeSurface()} onAction={onAction} />);

    expect(screen.getByText('已查到 2 条结果')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: '刷新' }));
    expect(onAction).toHaveBeenCalledWith({
      name: 'refresh',
      userMessage: '请刷新',
      context: { tool: 'search' },
      surfaceId: 'surface_1',
    });
  });

  it('遇到渲染层循环引用时安全停止而不是卡死', () => {
    const surface = makeSurface();
    surface.components.body.children = ['body'];
    const { container } = render(<A2uiRenderer surface={surface} />);
    expect(container.querySelector('.a2ui-surface')).not.toBeNull();
  });

  it('渲染过程抛错时降级成可读提示', () => {
    const surface = makeSurface();
    Object.defineProperty(surface.components, 'root', {
      get() {
        throw new Error('broken surface');
      },
    });
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    try {
      render(<A2uiRenderer surface={surface} />);
      expect(screen.getByText('这张交互卡片渲染失败，已安全隐藏，不影响对话内容')).toBeInTheDocument();
    } finally {
      consoleError.mockRestore();
    }
  });
});
