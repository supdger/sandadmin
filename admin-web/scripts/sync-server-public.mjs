// 生产单端口托管：把 dist 并入 server/public，普通人构建后无需再手工复制。
// 只清理 Vite 哈希资产目录；server/public 固有静态文件（favicon.ico、security.txt 等）保留。
import { cpSync, existsSync, mkdirSync, rmSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const webRoot = fileURLToPath(new URL('..', import.meta.url));
const distDir = join(webRoot, 'dist');
const publicDir = join(webRoot, '..', 'server', 'public');

if (!existsSync(distDir) || !statSync(distDir).isDirectory()) {
  throw new Error('admin-web/dist 不存在，请先完成 vite build');
}
if (!existsSync(publicDir) || !statSync(publicDir).isDirectory()) {
  throw new Error('server/public 不存在；admin-web 必须放在 SandAdmin 仓库内构建');
}

rmSync(join(publicDir, 'assets'), { recursive: true, force: true });
mkdirSync(publicDir, { recursive: true });
cpSync(distDir, publicDir, { recursive: true, force: true });
console.log(`sync:public ${relative(webRoot, distDir)} -> ${relative(webRoot, publicDir)}`);
