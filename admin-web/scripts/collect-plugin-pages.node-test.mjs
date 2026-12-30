import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import test from 'node:test';

import { collectPluginPages, MANAGED_MANIFEST_FILE } from './collect-plugin-pages.mjs';

function fixture() {
  const root = mkdtempSync(join(tmpdir(), 'sandadmin-collect-'));
  return {
    root,
    pluginRoot: join(root, 'plugin'),
    targetRoot: join(root, 'out'),
    manifestPath: join(root, 'out', MANAGED_MANIFEST_FILE),
    cleanup() {
      rmSync(root, { recursive: true, force: true });
    },
  };
}

function writeSource(pluginRoot, app, path, content) {
  const file = join(pluginRoot, app, 'plugin-web', app, path);
  mkdirSync(dirname(file), { recursive: true });
  writeFileSync(file, content);
}

function collect(paths) {
  return collectPluginPages({
    pluginRoot: paths.pluginRoot,
    targetRoot: paths.targetRoot,
    manifestPath: paths.manifestPath,
  });
}

test('收集候选目录并生成可复现的受管清单', () => {
  const paths = fixture();
  try {
    writeSource(paths.pluginRoot, 'sand-demo', 'index.tsx', 'export default {}\n');
    writeSource(paths.pluginRoot, 'sand-demo', 'pages/Home.tsx', 'export default function Home() {}\n');

    const result = collect(paths);
    assert.equal(result.skipped, false);
    assert.deepEqual(result.plugins.map((plugin) => plugin.app), ['sand-demo']);
    assert.equal(
      readFileSync(join(paths.targetRoot, 'sand-demo', 'index.tsx'), 'utf8'),
      'export default {}\n',
    );

    const firstManifest = readFileSync(paths.manifestPath, 'utf8');
    collect(paths);
    assert.equal(readFileSync(paths.manifestPath, 'utf8'), firstManifest);
    const manifest = JSON.parse(firstManifest);
    assert.deepEqual(
      manifest.plugins[0].files.map((file) => file.path),
      ['index.tsx', 'pages/Home.tsx'],
    );
  } finally {
    paths.cleanup();
  }
});

test('只清理受管孤儿产物，保护未受管目录和人工改动', () => {
  const paths = fixture();
  try {
    writeSource(paths.pluginRoot, 'sand-demo', 'index.tsx', 'export default {}\n');
    writeSource(paths.pluginRoot, 'sand-demo', 'pages/Old.tsx', 'old\n');
    writeSource(paths.pluginRoot, 'sand-demo', 'notes.txt', 'generated\n');
    collect(paths);

    writeFileSync(join(paths.targetRoot, 'sand-demo', 'local.txt'), 'developer owned\n');
    mkdirSync(join(paths.targetRoot, 'custom-plugin'), { recursive: true });
    writeFileSync(join(paths.targetRoot, 'custom-plugin', 'index.tsx'), 'custom\n');
    writeFileSync(join(paths.targetRoot, 'sand-demo', 'notes.txt'), 'edited by developer\n');

    rmSync(join(paths.pluginRoot, 'sand-demo', 'plugin-web', 'sand-demo', 'pages', 'Old.tsx'));
    rmSync(join(paths.pluginRoot, 'sand-demo', 'plugin-web', 'sand-demo', 'notes.txt'));
    collect(paths);

    assert.equal(existsSync(join(paths.targetRoot, 'sand-demo', 'pages', 'Old.tsx')), false);
    assert.equal(existsSync(join(paths.targetRoot, 'sand-demo', 'pages')), false);
    assert.equal(readFileSync(join(paths.targetRoot, 'sand-demo', 'local.txt'), 'utf8'), 'developer owned\n');
    assert.equal(readFileSync(join(paths.targetRoot, 'sand-demo', 'notes.txt'), 'utf8'), 'edited by developer\n');
    assert.equal(readFileSync(join(paths.targetRoot, 'custom-plugin', 'index.tsx'), 'utf8'), 'custom\n');

    rmSync(join(paths.pluginRoot, 'sand-demo'), { recursive: true, force: true });
    collect(paths);
    assert.equal(existsSync(join(paths.targetRoot, 'sand-demo', 'index.tsx')), false);
    assert.equal(existsSync(join(paths.targetRoot, 'sand-demo', 'local.txt')), true);
    assert.equal(existsSync(join(paths.targetRoot, 'custom-plugin')), true);
  } finally {
    paths.cleanup();
  }
});

test('拒绝覆盖未受管或人工改动的输出文件', () => {
  const existing = fixture();
  try {
    writeSource(existing.pluginRoot, 'sand-demo', 'index.tsx', 'export default {}\n');
    mkdirSync(join(existing.targetRoot, 'sand-demo'), { recursive: true });
    writeFileSync(join(existing.targetRoot, 'sand-demo', 'index.tsx'), 'export default {}\n');
    assert.throws(() => collect(existing), /未受管/);
    assert.equal(readFileSync(join(existing.targetRoot, 'sand-demo', 'index.tsx'), 'utf8'), 'export default {}\n');
  } finally {
    existing.cleanup();
  }

  const edited = fixture();
  try {
    writeSource(edited.pluginRoot, 'sand-demo', 'index.tsx', 'export default {}\n');
    collect(edited);
    writeFileSync(join(edited.targetRoot, 'sand-demo', 'index.tsx'), 'edited\n');
    assert.throws(() => collect(edited), /人工改动/);
    assert.equal(readFileSync(join(edited.targetRoot, 'sand-demo', 'index.tsx'), 'utf8'), 'edited\n');
  } finally {
    edited.cleanup();
  }
});

test('输出冲突预检失败时不写入部分结果，清障后可重试', () => {
  const paths = fixture();
  try {
    writeSource(paths.pluginRoot, 'sand-demo', 'a.txt', 'one\n');
    collect(paths);

    writeSource(paths.pluginRoot, 'sand-demo', 'a.txt', 'two\n');
    writeSource(paths.pluginRoot, 'sand-demo', 'b.txt', 'new\n');
    writeFileSync(join(paths.targetRoot, 'sand-demo', 'b.txt'), 'manual\n');
    assert.throws(() => collect(paths), /未受管文件占用/);
    assert.equal(readFileSync(join(paths.targetRoot, 'sand-demo', 'a.txt'), 'utf8'), 'one\n');

    rmSync(join(paths.targetRoot, 'sand-demo', 'b.txt'));
    collect(paths);
    assert.equal(readFileSync(join(paths.targetRoot, 'sand-demo', 'a.txt'), 'utf8'), 'two\n');
    assert.equal(readFileSync(join(paths.targetRoot, 'sand-demo', 'b.txt'), 'utf8'), 'new\n');
  } finally {
    paths.cleanup();
  }
});

test('拒绝不规范插件名与保留字', () => {
  for (const app of ['Bad_Name', 'system', 'sandadmin', 'system-x', 'host-x', 'sand-system', 'sand-core-reports']) {
    const paths = fixture();
    try {
      writeSource(paths.pluginRoot, app, 'index.tsx', 'export default {}\n');
      assert.throws(() => collect(paths), /插件名/);
    } finally {
      paths.cleanup();
    }
  }
});

test('后端插件目录不存在时安静跳过且不触碰输出', () => {
  const paths = fixture();
  try {
    const result = collect(paths);
    assert.deepEqual(result, { plugins: [], skipped: true });
    assert.equal(existsSync(paths.targetRoot), false);
  } finally {
    paths.cleanup();
  }
});
