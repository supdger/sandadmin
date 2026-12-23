import { describe, expect, it } from 'vitest';

import i18n from '@/i18n/i18n';

import {
  listPluginCodes,
  loadPluginModule,
  resolvePluginSlotContributions,
  type PluginModule,
} from './registry';

const emptyComponent = () => null;

function moduleWithExtensions(code: string, extensions: PluginModule['extensions']): PluginModule {
  return { code, routes: [], extensions };
}

describe('plugin registry', () => {
  it('lazily loads the sand-hello plugin module', async () => {
    const plugin = await loadPluginModule('sand-hello');
    expect(plugin?.code).toBe('sand-hello');
    expect(plugin?.permission).toBe('sand_hello:page:read');
    expect(plugin?.routes.length).toBeGreaterThan(0);
    expect(plugin?.extensions?.length).toBeGreaterThan(0);
  });

  it('lists every collected plugin code without executing entry modules', () => {
    expect(listPluginCodes()).toContain('sand-hello');
  });

  it('returns null for an unregistered code', async () => {
    await expect(loadPluginModule('no-such-plugin')).resolves.toBeNull();
  });

  it('registers plugin locales into the plugin-<code> namespace', () => {
    expect(i18n.t('page.title', { ns: 'plugin-sand-hello' })).toBe('你好，插件');
    expect(i18n.t('menu.home', { ns: 'plugin-sand-hello' })).toBe('你好插件');
  });
});

describe('resolvePluginSlotContributions', () => {
  it('filters by runtime declaration and permission, then sorts by priority', () => {
    const modules = [
      moduleWithExtensions('sand-low', [
        { slot: 'workbench', priority: 1, component: emptyComponent },
      ]),
      moduleWithExtensions('sand-high', [
        { slot: 'workbench', priority: 20, permission: 'sand_high:card:read', component: emptyComponent },
      ]),
      moduleWithExtensions('sand-secret', [
        { slot: 'workbench', priority: 30, permission: 'sand_secret:card:read', component: emptyComponent },
      ]),
    ];
    const runtime = [
      { app: 'sand-low', extension_slots: ['sand_low.workbench'] },
      { app: 'sand-high', extension_slots: ['sand_high.workbench'] },
      { app: 'sand-secret', extension_slots: ['sand_secret.workbench'] },
    ];

    const resolved = resolvePluginSlotContributions('workbench', runtime, ['sand_high:card:read'], modules);

    expect(resolved.map((item) => item.plugin.code)).toEqual(['sand-high', 'sand-low']);
  });

  it('does not render a contribution missing from the runtime manifest', () => {
    const modules = [
      moduleWithExtensions('sand-one', [{ slot: 'settings', component: emptyComponent }]),
    ];

    expect(
      resolvePluginSlotContributions(
        'settings',
        [{ app: 'sand-one', extension_slots: [] }],
        ['*'],
        modules,
      ),
    ).toEqual([]);
  });

  it('derives the contracted sand_<stem> extension id for plugins without the sand- prefix', () => {
    const modules = [
      moduleWithExtensions('flow', [{ slot: 'settings', component: emptyComponent }]),
    ];

    const resolved = resolvePluginSlotContributions(
      'settings',
      [{ app: 'flow', extension_slots: ['sand_flow.settings'] }],
      [],
      modules,
    );

    expect(resolved).toHaveLength(1);
    expect(resolved[0]?.extensionId).toBe('sand_flow.settings');
  });

  it('accepts a full custom extension id declared by the runtime manifest', () => {
    const modules = [
      moduleWithExtensions('sand-one', [
        { id: 'sand_one.workbench_card', slot: 'workbench', component: emptyComponent },
      ]),
    ];

    const resolved = resolvePluginSlotContributions(
      'workbench',
      [{ app: 'sand-one', extension_slots: ['sand_one.workbench_card'] }],
      [],
      modules,
    );

    expect(resolved).toHaveLength(1);
    expect(resolved[0]?.extensionId).toBe('sand_one.workbench_card');
  });
});
