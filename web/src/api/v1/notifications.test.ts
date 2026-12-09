import { describe, expect, it } from 'vitest';

import { notificationLinkTarget } from './notifications';

describe('notificationLinkTarget', () => {
  it('keeps same-site absolute paths', () => {
    expect(notificationLinkTarget('/files/42')).toBe('/files/42');
    expect(notificationLinkTarget('/notifications?tab=unread')).toBe('/notifications?tab=unread');
  });

  it('rejects external and backslash-normalizable paths', () => {
    for (const link of ['//evil.example/x', 'https://evil.example/x', '/files\\x', '/files/%5c..%5cevil', 'files/1']) {
      expect(notificationLinkTarget(link)).toBeNull();
    }
  });
});
