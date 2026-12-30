import '@douyinfe/semi-ui/react19-adapter';

import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { PluginErrorBoundary } from './PluginErrorBoundary';

describe('PluginErrorBoundary', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('isolates a plugin failure and retries without remounting the host sibling', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    let shouldThrow = true;
    function BrokenPlugin() {
      if (shouldThrow) {
        throw new Error('plugin boom');
      }
      return <div>插件已恢复</div>;
    }

    render(
      <section>
        <div>宿主内容</div>
        <PluginErrorBoundary>
          <BrokenPlugin />
        </PluginErrorBoundary>
      </section>,
    );

    expect(screen.getByText('宿主内容')).toBeInTheDocument();
    expect(screen.getByText('出了点问题')).toBeInTheDocument();

    shouldThrow = false;
    await userEvent.click(screen.getByRole('button', { name: '重试' }));
    expect(screen.getByText('插件已恢复')).toBeInTheDocument();
    expect(screen.getByText('宿主内容')).toBeInTheDocument();
  });
});
