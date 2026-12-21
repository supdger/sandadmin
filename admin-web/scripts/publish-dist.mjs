// 构建后把前端产物并入 Webman 的 server/public。
// 只覆盖本次构建带出的文件，不删除 server/public 里既有的 favicon 与部署文件。
import { cpSync, existsSync, mkdirSync, readdirSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const skippedFiles = new Set(['mockServiceWorker.js']);

export function publishDist(distDir, publicDir) {
  const indexFile = join(distDir, 'index.html');
  if (!existsSync(indexFile)) {
    throw new Error('前端构建产物缺少 index.html，请先执行 vite build');
  }
  mkdirSync(publicDir, { recursive: true });
  let copied = 0;
  for (const entry of readdirSync(distDir, { withFileTypes: true })) {
    if (skippedFiles.has(entry.name)) {
      continue;
    }
    cpSync(join(distDir, entry.name), join(publicDir, entry.name), { recursive: true, force: true });
    copied += 1;
  }
  return copied;
}

function main() {
  const webRoot = fileURLToPath(new URL('..', import.meta.url));
  const distDir = join(webRoot, 'dist');
  const publicDir = join(webRoot, '..', 'server', 'public');
  const copied = publishDist(distDir, publicDir);
  console.log(`publish:dist ${copied} 项 -> ${relative(webRoot, publicDir)}`);
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  main();
}
