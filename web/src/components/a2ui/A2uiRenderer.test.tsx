import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { A2uiRenderer } from './A2uiRenderer';
import { createSurface } from './surface';
import { A2UI_CATALOG_ID, type A2uiComponent, type JsonObject } from './types';

function surfaceWith(components: A2uiComponent[], dataModel: JsonObject = {}) {
  return createSurface({
    surfaceId: 'card_1',
    catalogId: A2UI_CATALOG_ID,
    components,
    dataModel,
  });
}

describe('A2uiRenderer', () => {
  it('renders whitelisted layout text table form and button cards', async () => {
    const user = userEvent.setup();
    const onAction = vi.fn();
    const surface = surfaceWith(
      [
        { id: 'root', component: 'Column', children: ['title', 'table', 'form', 'submit'] },
        { id: 'title', component: 'Text', text: { '@path': '/title' }, variant: 'title' },
        {
          id: 'table',
          component: 'Table',
          columns: [
            { title: '名称', dataIndex: 'name' },
            { title: '状态', dataIndex: 'state' },
          ],
          rows: { '@path': '/rows' },
        },
        { id: 'form', component: 'Form', children: ['input'] },
        { id: 'input', component: 'TextField', label: '备注', value: { '@path': '/note' } },
        {
          id: 'submit',
          component: 'Button',
          text: '提交',
          variant: 'primary',
          action: { event: { name: 'submit_form', context: { note: { '@path': '/note' } } } },
        },
      ],
      { title: '运维确认', note: '同意执行' },
    );
    surface.dataModel.rows = [{ name: '配置', state: '待确认' }];

    render(<A2uiRenderer surface={surface} onAction={onAction} />);

    expect(screen.getByText('运维确认')).toBeInTheDocument();
    expect(screen.getByText('配置')).toBeInTheDocument();
    expect(screen.getByLabelText('备注')).toHaveValue('同意执行');
    await user.click(screen.getByRole('button', { name: '提交' }));
    expect(onAction).toHaveBeenCalledWith({
      surfaceId: 'card_1',
      name: 'submit_form',
      userMessage: undefined,
      context: { note: '同意执行' },
    });
  });

  it('rejects unknown components instead of executing dynamic content', () => {
    const surface = surfaceWith([
      { id: 'root', component: 'Column', children: ['bad'] },
      { id: 'bad', component: 'Iframe', src: 'https://evil.example' },
    ]);

    const { container } = render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('这条交互卡片含有不允许的内容，已被安全拦截')).toBeInTheDocument();
    expect(container.querySelector('iframe')).toBeNull();
  });

  it('blocks XSS payloads and event handler properties', () => {
    const surface = surfaceWith([
      { id: 'root', component: 'Column', children: ['bad'] },
      {
        id: 'bad',
        component: 'Text',
        text: '<script>window.xss=1</script>',
        dangerouslySetInnerHTML: { __html: '<img src=x onerror=alert(1)>' },
        onClick: 'alert(1)',
      },
    ]);

    const { container } = render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('这条交互卡片含有不允许的内容，已被安全拦截')).toBeInTheDocument();
    expect(container.querySelector('script')).toBeNull();
    expect(container.querySelector('img')).toBeNull();
    expect((window as unknown as { xss?: boolean }).xss).toBeUndefined();
  });

  it('rejects components outside the SandAI Semi catalog', () => {
    const surface = surfaceWith([
      { id: 'root', component: 'Text', text: 'hello', '@catalogId': 'https://evil.example/catalog' },
    ]);

    render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('这条交互卡片不符合白名单要求，已被安全拦截')).toBeInTheDocument();
  });
});
