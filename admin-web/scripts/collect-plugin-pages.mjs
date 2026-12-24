// 构建期插件前端收集：把 ../server/plugin/<app>/plugin-web/<app>/ 复制到
// src/plugins/<app>/，并用受管清单精确清理已移除的生成产物；未登记目录一律不动。
import { createHash } from 'node:crypto';
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  rmdirSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { dirname, isAbsolute, join, normalize, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

export const MANAGED_MANIFEST_FILE = '.managed-manifest.json';

const APP_PATTERN = /^[a-z0-9]+(-[a-z0-9]+)*$/;
const RESERVED_IDENTIFIERS = new Set([
  'system',
  'host',
  'sandadmin',
  'sand-admin',
  'core',
  'kernel',
  'plugin',
  'plugins',
  'default',
  'pgsql',
  'mysql',
  'public',
  'admin',
  'api',
  'setup',
  'health',
  'auth',
  'mcp',
  'security',
  'lifecycle',
]);
const RESERVED_TABLE_PREFIXES = ['sand_system_', 'sand_host_', 'sand_core_', 'sand_kernel_'];

function fail(message) {
  throw new Error(`collect:plugins ${message}`);
}

function pluginStem(app) {
  const stem = app.startsWith('sand-') ? app.slice(5) : app;
  return stem.replaceAll('-', '_');
}

export function validatePluginApp(app) {
  if (!APP_PATTERN.test(app)) {
    fail(`插件名 ${JSON.stringify(app)} 不符合小写连字符规范`);
  }
  const stem = pluginStem(app);
  if (RESERVED_IDENTIFIERS.has(app) || RESERVED_IDENTIFIERS.has(stem)) {
    fail(`插件名 ${app} 占用保留字`);
  }
  const tablePrefix = `sand_${stem}_`;
  if (RESERVED_TABLE_PREFIXES.some((prefix) => tablePrefix.startsWith(prefix))) {
    fail(`插件名 ${app} 占用保留表前缀`);
  }
}

function posixPath(path) {
  return path.split(sep).join('/');
}

function assertSafeRelativePath(path, owner) {
  if (!path || isAbsolute(path) || path.split('/').some((part) => part === '..')) {
    fail(`${owner} 含有不安全路径 ${JSON.stringify(path)}`);
  }
}

function isInside(root, path) {
  const rel = relative(root, path);
  return rel === '' || (!rel.startsWith('..') && !isAbsolute(rel));
}

function sha256File(path) {
  return createHash('sha256').update(readFileSync(path)).digest('hex');
}

function scanFiles(sourceDir, app) {
  const files = [];

  function walk(dir) {
    const entries = readdirSync(dir, { withFileTypes: true }).sort((a, b) =>
      a.name < b.name ? -1 : a.name > b.name ? 1 : 0,
    );
    for (const entry of entries) {
      const absolute = join(dir, entry.name);
      const rel = posixPath(relative(sourceDir, absolute));
      if (entry.isDirectory()) {
        walk(absolute);
        continue;
      }
      if (!entry.isFile()) {
        fail(`${app} 含有非常规文件 ${rel}，为保证可复现构建已停止`);
      }
      files.push({ path: rel, absolute });
    }
  }

  walk(sourceDir);
  return files;
}

function readManagedManifest(manifestPath) {
  if (!existsSync(manifestPath)) {
    return { version: 1, plugins: [] };
  }
  let parsed;
  try {
    parsed = JSON.parse(readFileSync(manifestPath, 'utf8'));
  } catch {
    fail(`受管清单 ${manifestPath} 不是有效 JSON`);
  }
  if (!parsed || parsed.version !== 1 || !Array.isArray(parsed.plugins)) {
    fail(`受管清单 ${manifestPath} 版本或结构不受支持`);
  }
  return parsed;
}

function removeEmptyDirs(startDir, stopDir, includeStop = false) {
  let current = normalize(startDir);
  const stop = normalize(stopDir);
  while (isInside(stop, current) && existsSync(current)) {
    const isStop = current === stop;
    if (isStop && !includeStop) {
      return;
    }
    if (!statSync(current).isDirectory() || readdirSync(current).length > 0) {
      return;
    }
    rmdirSync(current);
    if (isStop) {
      return;
    }
    current = dirname(current);
  }
}

function targetFilePath(targetRoot, app, filePath) {
  assertSafeRelativePath(filePath, `插件 ${app}`);
  const target = normalize(join(targetRoot, app, filePath));
  if (!isInside(normalize(targetRoot), target)) {
    fail(`插件 ${app} 的输出路径越界`);
  }
  return target;
}

function cleanManagedOrphans(previousManifest, currentByApp, targetRoot) {
  const root = normalize(targetRoot);
  for (const plugin of previousManifest.plugins) {
    if (!plugin || typeof plugin.app !== 'string' || !Array.isArray(plugin.files)) {
      fail('受管清单中存在无法识别的插件记录');
    }
    validatePluginApp(plugin.app);
    const currentFiles = currentByApp.get(plugin.app);
    const currentPaths = new Set((currentFiles ?? []).map((file) => file.path));
    const pluginTargetRoot = normalize(join(root, plugin.app));
    if (!isInside(root, pluginTargetRoot)) {
      fail(`受管清单中插件 ${plugin.app} 的输出路径越界`);
    }

    for (const file of plugin.files) {
      if (!file || typeof file.path !== 'string' || typeof file.sha256 !== 'string') {
        fail(`受管清单中插件 ${plugin.app} 的文件记录不完整`);
      }
      if (currentPaths.has(file.path)) {
        continue;
      }
      const target = targetFilePath(root, plugin.app, file.path);
      // 只删除与上次生成摘要完全一致的文件；被人工改过的产物视为未受管内容保留。
      if (existsSync(target) && statSync(target).isFile() && sha256File(target) === file.sha256) {
        rmSync(target);
        removeEmptyDirs(dirname(target), pluginTargetRoot);
      }
    }

    if (!currentFiles && existsSync(pluginTargetRoot)) {
      removeEmptyDirs(pluginTargetRoot, pluginTargetRoot, true);
    }
  }
}

function validateCopyConflicts(plugin, targetRoot, previousFiles) {
  const targetDir = join(targetRoot, plugin.app);
  if (
    previousFiles.length === 0 &&
    existsSync(targetDir) &&
    (!statSync(targetDir).isDirectory() || readdirSync(targetDir).length > 0)
  ) {
    fail(`插件 ${plugin.app} 的输出目录已被未受管内容占用，为避免覆盖已停止`);
  }
  const previousByPath = new Map(previousFiles.map((file) => [file.path, file.sha256]));
  for (const file of plugin.files) {
    const target = targetFilePath(targetRoot, plugin.app, file.path);
    if (!existsSync(target)) {
      continue;
    }
    const previousHash = previousByPath.get(file.path);
    if (!previousHash) {
      fail(`插件 ${plugin.app} 的输出 ${file.path} 已被未受管文件占用，为避免覆盖已停止`);
    }
    if (!statSync(target).isFile() || sha256File(target) !== previousHash) {
      fail(`插件 ${plugin.app} 的受管输出 ${file.path} 已被人工改动，为避免覆盖已停止`);
    }
  }
}

function copyPluginFiles(plugin, targetRoot) {
  for (const file of plugin.files) {
    const target = targetFilePath(targetRoot, plugin.app, file.path);
    mkdirSync(dirname(target), { recursive: true });
    copyFileSync(file.absolute, target);
  }
}

/**
 * 收集候选插件前端并写入确定性受管清单。
 * 返回收集到的插件；pluginRoot 不存在时返回空结果且不触碰既有输出，
 * 因为单独开发 admin-web 时无法判断插件是被移除还是后端目录根本不在本机。
 */
export function collectPluginPages({ pluginRoot, targetRoot, manifestPath }) {
  if (!existsSync(pluginRoot) || !statSync(pluginRoot).isDirectory()) {
    return { plugins: [], skipped: true };
  }

  mkdirSync(targetRoot, { recursive: true });
  const candidates = [];
  for (const entry of readdirSync(pluginRoot, { withFileTypes: true })) {
    if (!entry.isDirectory()) {
      continue;
    }
    const sourceDir = join(pluginRoot, entry.name, 'plugin-web', entry.name);
    if (!existsSync(sourceDir) || !statSync(sourceDir).isDirectory()) {
      continue;
    }
    validatePluginApp(entry.name);
    candidates.push({ app: entry.name, sourceDir });
  }
  candidates.sort((a, b) => (a.app < b.app ? -1 : a.app > b.app ? 1 : 0));

  const plugins = candidates.map(({ app, sourceDir }) => {
    const files = scanFiles(sourceDir, app).map((file) => ({
      path: file.path,
      absolute: file.absolute,
      sha256: sha256File(file.absolute),
    }));
    if (files.length === 0) {
      fail(`插件 ${app} 的前端目录为空`);
    }
    return { app, sourceDir, files };
  });

  const currentByApp = new Map(plugins.map((plugin) => [plugin.app, plugin.files]));
  const previousManifest = readManagedManifest(manifestPath);
  const previousByApp = new Map(
    previousManifest.plugins.map((plugin) => [plugin.app, plugin.files]),
  );

  for (const plugin of plugins) {
    validateCopyConflicts(plugin, targetRoot, previousByApp.get(plugin.app) ?? []);
  }
  cleanManagedOrphans(previousManifest, currentByApp, targetRoot);
  for (const plugin of plugins) {
    copyPluginFiles(plugin, targetRoot);
  }

  const manifest = {
    version: 1,
    plugins: plugins.map((plugin) => ({
      app: plugin.app,
      source: `server/plugin/${plugin.app}/plugin-web/${plugin.app}`,
      files: plugin.files.map(({ path, sha256 }) => ({ path, sha256 })),
    })),
  };
  writeFileSync(manifestPath, `${JSON.stringify(manifest, null, 2)}\n`);
  return { plugins, skipped: false };
}

function main() {
  const webRoot = fileURLToPath(new URL('..', import.meta.url));
  const targetRoot = join(webRoot, 'src', 'plugins');
  const result = collectPluginPages({
    pluginRoot: join(webRoot, '..', 'server', 'plugin'),
    targetRoot,
    manifestPath: join(targetRoot, MANAGED_MANIFEST_FILE),
  });
  for (const plugin of result.plugins) {
    console.log(`collect:plugins ${plugin.app} -> src/plugins/${plugin.app}`);
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  main();
}
