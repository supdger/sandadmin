import { act, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { registerWorkbenchExtension } from './workbenchExtensionRegistry';
import { WorkbenchExtensionSlot } from './WorkbenchExtensionSlot';

describe('WorkbenchExtensionSlot', () => {
  it('零贡献时不渲染任何占位节点', () => {
    const { container } = render(<WorkbenchExtensionSlot slot="workbench.main" />);
    expect(container).toBeEmptyDOMElement();
  });

  it('按顺序渲染已注册贡献，注销后自动移除', () => {
    const unregisterLater = registerWorkbenchExtension({
      id: 'later',
      plugin: 'demo-plugin',
      slot: 'workbench.main',
      order: 20,
      component: () => <div>后面的贡献</div>,
    });
    const unregisterFirst = registerWorkbenchExtension({
      id: 'first',
      plugin: 'demo-plugin',
      slot: 'workbench.main',
      order: 10,
      component: () => <div>前面的贡献</div>,
    });

    const { container } = render(<WorkbenchExtensionSlot slot="workbench.main" />);
    expect(screen.getByText('前面的贡献')).toBeInTheDocument();
    expect(screen.getByText('后面的贡献')).toBeInTheDocument();
    expect(container.textContent?.indexOf('前面的贡献')).toBeLessThan(container.textContent?.indexOf('后面的贡献') ?? 0);

    act(() => unregisterFirst());
    expect(screen.queryByText('前面的贡献')).not.toBeInTheDocument();
    expect(screen.getByText('后面的贡献')).toBeInTheDocument();

    act(() => unregisterLater());
    expect(container).toBeEmptyDOMElement();
  });

  it('只渲染指定槽位的贡献', () => {
    const unregister = registerWorkbenchExtension({
      id: 'sidebar-card',
      plugin: 'demo-plugin',
      slot: 'workbench.sidebar',
      component: () => <div>侧栏贡献</div>,
    });

    const { container } = render(<WorkbenchExtensionSlot slot="workbench.summary" />);
    expect(container).toBeEmptyDOMElement();
    expect(screen.queryByText('侧栏贡献')).not.toBeInTheDocument();

    act(() => unregister());
  });
});
