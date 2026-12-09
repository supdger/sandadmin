import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { A2uiRenderer } from './A2uiRenderer';
import { createSurface } from './surface';
import { A2UI_CATALOG_ID, type A2uiComponent, type JsonObject, type JsonValue } from './types';
import { A2UI_DEPTH_LIMIT, A2UI_EXPANSION_LIMIT } from './validation';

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
    surface.dataModel.rows = [{ key: 'row-1', name: '配置', state: '待确认' }];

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

  it('keeps numeric select values matching numeric option labels', async () => {
    const user = userEvent.setup();
    const onDataModelChange = vi.fn();
    const surface = surfaceWith(
      [
        { id: 'root', component: 'Column', children: ['level'] },
        {
          id: 'level',
          component: 'Select',
          label: '档位',
          value: { '@path': '/level' },
          options: [
            { label: '一档', value: 1 },
            { label: '二档', value: 2 },
          ],
        },
      ],
      { level: 1 },
    );

    const { container } = render(<A2uiRenderer surface={surface} onDataModelChange={onDataModelChange} />);

    const selection = () => container.querySelector('.semi-select-selection')?.textContent;
    expect(selection()).toBe('一档');

    await user.click(container.querySelector('.semi-select') as HTMLElement);
    await user.click(await screen.findByText('二档'));

    expect(onDataModelChange).toHaveBeenCalledWith('card_1', '/level', 2);
    expect(selection()).toBe('二档');
  });

  it('keeps string select values matching string option labels', () => {
    const surface = surfaceWith(
      [
        { id: 'root', component: 'Column', children: ['level'] },
        {
          id: 'level',
          component: 'Select',
          label: '档位',
          value: { '@path': '/level' },
          options: [
            { label: '一档', value: 'one' },
            { label: '二档', value: 'two' },
          ],
        },
      ],
      { level: 'two' },
    );

    const { container } = render(<A2uiRenderer surface={surface} />);

    expect(container.querySelector('.semi-select-selection')?.textContent).toBe('二档');
  });

  function tableSurface(rows: Array<Record<string, JsonValue>>, rowKey?: string) {
    return surfaceWith(
      [
        { id: 'root', component: 'Column', children: ['table'] },
        {
          id: 'table',
          component: 'Table',
          columns: [{ title: '名称', dataIndex: 'name' }],
          rows: { '@path': '/rows' },
          ...(rowKey === undefined ? {} : { rowKey }),
        },
      ],
      { rows },
    );
  }

  it('renders table rows with a unique default key', () => {
    const surface = tableSurface([{ key: 'row-1', name: '配置' }]);

    render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('配置')).toBeInTheDocument();
  });

  it('renders table rows keyed by a declared rowKey field', () => {
    const surface = tableSurface([{ id: 'task-1', name: '配置' }], 'id');

    render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('配置')).toBeInTheDocument();
  });

  it('blocks table rows missing the default key', () => {
    const surface = tableSurface([{ name: '配置' }]);

    render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('这条交互卡片的表格数据缺少唯一行键，已被安全拦截')).toBeInTheDocument();
    expect(screen.queryByText('配置')).toBeNull();
  });

  it('blocks table rows with duplicate keys', () => {
    const surface = tableSurface([
      { key: 'row-1', name: '配置' },
      { key: 'row-1', name: '配置副本' },
    ]);

    render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('这条交互卡片的表格数据缺少唯一行键，已被安全拦截')).toBeInTheDocument();
    expect(screen.queryByText('配置副本')).toBeNull();
  });

  it('blocks table rows missing the declared rowKey field', () => {
    const surface = tableSurface([{ key: 'row-1', name: '配置' }], 'id');

    render(<A2uiRenderer surface={surface} />);

    expect(screen.getByText('这条交互卡片的表格数据缺少唯一行键，已被安全拦截')).toBeInTheDocument();
    expect(screen.queryByText('配置')).toBeNull();
  });

  function sharedTreeComponents(): A2uiComponent[] {
    let levelCount = 1;
    while (2 ** (levelCount + 1) - 1 <= A2UI_EXPANSION_LIMIT) {
      levelCount += 1;
    }
    const idsAt = (level: number) => [`shared_${level}_a`, `shared_${level}_b`];
    const components: A2uiComponent[] = [{ id: 'root', component: 'Column', children: idsAt(0) }];
    for (let level = 0; level < levelCount; level += 1) {
      const isLeaf = level === levelCount - 1;
      for (const id of idsAt(level)) {
        components.push(
          isLeaf
            ? { id, component: 'Text', text: '共享子树叶子' }
            : { id, component: 'Column', children: idsAt(level + 1) },
        );
      }
    }
    return components;
  }

  it('rejects a shared subtree whose repeated expansion exceeds the card budget and still renders later cards', () => {
    const badSurface = surfaceWith(sharedTreeComponents());
    const goodSurface = surfaceWith([{ id: 'root', component: 'Text', text: '后续正常卡片' }]);

    render(
      <>
        <A2uiRenderer surface={badSurface} />
        <A2uiRenderer surface={goodSurface} />
      </>,
    );

    expect(screen.getByText('这条交互卡片层级或节点过多，已被安全拦截')).toBeInTheDocument();
    expect(screen.queryByText('共享子树叶子')).toBeNull();
    expect(screen.getByText('后续正常卡片')).toBeInTheDocument();
  });

  it('rejects a component tree deeper than the card depth limit', () => {
    const chainLength = A2UI_DEPTH_LIMIT + 1;
    const components: A2uiComponent[] = Array.from({ length: chainLength }, (_, index) => {
      const id = index === 0 ? 'root' : `deep_${index}`;
      if (index === chainLength - 1) {
        return { id, component: 'Text', text: '超深叶子' };
      }
      return { id, component: 'Column', children: [`deep_${index + 1}`] };
    });

    render(<A2uiRenderer surface={surfaceWith(components)} />);

    expect(screen.getByText('这条交互卡片层级或节点过多，已被安全拦截')).toBeInTheDocument();
    expect(screen.queryByText('超深叶子')).toBeNull();
  });

  it('rejects repeated cyclic references before they can monopolize rendering', () => {
    const cyclicSurface = surfaceWith([
      {
        id: 'root',
        component: 'Column',
        children: Array.from({ length: A2UI_EXPANSION_LIMIT + 1 }, () => 'root'),
      },
    ]);

    render(<A2uiRenderer surface={cyclicSurface} />);

    expect(screen.getByText('这条交互卡片层级或节点过多，已被安全拦截')).toBeInTheDocument();
  });
});
