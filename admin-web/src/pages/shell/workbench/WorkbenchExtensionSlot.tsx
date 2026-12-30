import { Component, useSyncExternalStore, type ReactNode } from 'react';

import {
  readWorkbenchSlotSnapshot,
  subscribeWorkbenchExtensions,
  type WorkbenchSlotName,
} from './workbenchExtensionRegistry';

class ExtensionBoundary extends Component<{ children: ReactNode }, { failed: boolean }> {
  state = { failed: false };

  static getDerivedStateFromError(): { failed: boolean } {
    return { failed: true };
  }

  render(): ReactNode {
    return this.state.failed ? null : this.props.children;
  }
}

/** 命名扩展槽：零贡献时返回 null，不产生空卡片、空容器或额外占位间距。 */
export function WorkbenchExtensionSlot({ slot }: { slot: WorkbenchSlotName }) {
  const items = useSyncExternalStore(subscribeWorkbenchExtensions, () => readWorkbenchSlotSnapshot(slot));
  if (items.length === 0) {
    return null;
  }
  return (
    <>
      {items.map((item) => {
        const Contribution = item.component;
        return (
          <ExtensionBoundary key={`${item.plugin}:${item.slot}:${item.id}`}>
            <Contribution />
          </ExtensionBoundary>
        );
      })}
    </>
  );
}
