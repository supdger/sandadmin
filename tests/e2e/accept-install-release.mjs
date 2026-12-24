#!/usr/bin/env node
// 1.x 成品包端到端验收入口：构建签名前发布 tar 包、解压到隔离目录，
// 用受控 Docker PostgreSQL 与真实 Chromium 走完「安装向导 → 登录 → 全站菜单」。
// 默认清理全部临时目录、容器、进程与 Playwright 输出；失败时也只把脱敏日志尾部打印到终端。

import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { randomBytes, randomInt } from 'node:crypto';
import net from 'node:net';

const scriptDir = fileURLToPath(new URL('.', import.meta.url));
const repoRoot = resolve(scriptDir, '../..');
const adminWebRoot = join(repoRoot, 'admin-web');
const releaseVersion = '1.0.0-e2e';
const serverPort = 8791;
const baseURL = `http://127.0.0.1:${serverPort}`;

function run(command, args, options = {}) {
  const result = spawnSync(command, args, {
    cwd: options.cwd,
    env: options.env ?? process.env,
    stdio: 'inherit',
  });
  if (result.error) {
    throw result.error;
  }
  if (result.status !== 0) {
    throw new Error(`${options.label ?? command} 失败，退出码 ${result.status ?? '未知'}`);
  }
}

function capture(command, args, options = {}) {
  return execFileSync(command, args, {
    cwd: options.cwd,
    env: options.env ?? process.env,
    encoding: 'utf8',
    maxBuffer: 10 * 1024 * 1024,
  });
}

function captureAllowFailure(command, args, options = {}) {
  const result = spawnSync(command, args, {
    cwd: options.cwd,
    env: options.env ?? process.env,
    encoding: 'utf8',
    maxBuffer: 1024 * 1024,
  });
  return { status: result.status ?? 1, stdout: result.stdout ?? '', stderr: result.stderr ?? '' };
}

function sleep(ms) {
  return new Promise((resolvePromise) => setTimeout(resolvePromise, ms));
}

async function freePort() {
  return new Promise((resolvePromise, rejectPromise) => {
    const server = net.createServer();
    server.once('error', rejectPromise);
    server.listen(0, '127.0.0.1', () => {
      const address = server.address();
      const port = typeof address === 'object' && address !== null ? address.port : 0;
      server.close(() => resolvePromise(port));
    });
  });
}

async function assertPortFree(port) {
  const usable = await new Promise((resolvePromise) => {
    const server = net.createServer();
    server.once('error', () => resolvePromise(false));
    server.listen(port, '127.0.0.1', () => {
      server.close(() => resolvePromise(true));
    });
  });
  if (!usable) {
    throw new Error(`本机 ${port} 端口已被占用；成品包验收必须使用文档默认端口 8791`);
  }
}

async function waitHttp200(url, timeoutMs, label) {
  const deadline = Date.now() + timeoutMs;
  let last = '尚未请求';
  while (Date.now() < deadline) {
    try {
      const response = await fetch(url, { cache: 'no-store' });
      last = `HTTP ${response.status}`;
      if (response.status === 200) {
        return;
      }
    } catch (error) {
      last = error instanceof Error ? error.message : String(error);
    }
    await sleep(500);
  }
  throw new Error(`${label} 未在 ${Math.round(timeoutMs / 1000)} 秒内就绪：${last}`);
}

async function waitForFile(file, timeoutMs, label) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    if (existsSync(file)) {
      return;
    }
    await sleep(300);
  }
  throw new Error(`${label} 未在 ${Math.round(timeoutMs / 1000)} 秒内生成`);
}

async function waitPostgres(container, user, database) {
  const deadline = Date.now() + 45_000;
  let last = '尚未探测';
  while (Date.now() < deadline) {
    const result = captureAllowFailure('docker', ['exec', container, 'pg_isready', '-U', user, '-d', database]);
    last = `${result.stdout.trim()} ${result.stderr.trim()}`.trim();
    if (result.status === 0) {
      return;
    }
    await sleep(700);
  }
  throw new Error(`PostgreSQL 容器未就绪：${last}`);
}

function ensureCleanWorktree() {
  const status = capture('git', ['status', '--porcelain'], { cwd: repoRoot }).trim();
  if (status !== '') {
    throw new Error(
      '成品包必须从已提交 HEAD 可重复构建；请先提交或清理当前改动：\n' + status,
    );
  }
}

function readTail(file, secrets) {
  if (!existsSync(file)) {
    return '';
  }
  let content = readFileSync(file, 'utf8');
  for (const secret of secrets) {
    if (secret) {
      content = content.split(secret).join('***');
    }
  }
  return content.split('\n').slice(-30).join('\n').trim();
}

async function main() {
  ensureCleanWorktree();
  await assertPortFree(serverPort);

  const temporaryRoot = mkdtempSync(join(tmpdir(), 'sandadmin-install-e2e-'));
  const sourceRoot = join(temporaryRoot, 'source');
  const packageRoot = join(temporaryRoot, 'package');
  const container = `sandadmin-e2e-pg-${randomBytes(4).toString('hex')}`;
  const dbPassword = `Pg${randomBytes(18).toString('base64url')}9`;
  const dbUser = 'sandadmin';
  const dbName = 'sandadmin';
  const adminPassword = `E2e${randomBytes(15).toString('base64url')}9`;
  const adminPhone = `139${String(randomInt(10_000_000, 99_999_999))}`;
  let serverRoot = '';
  let setupToken = '';
  let serverStarted = false;
  let dockerStarted = false;
  let worktreeAdded = false;
  let exitError = null;

  const cleanup = () => {
    if (serverStarted && serverRoot) {
      captureAllowFailure('php', ['start.php', 'stop'], { cwd: serverRoot });
      const pidFile = join(serverRoot, 'runtime', 'webman.pid');
      if (existsSync(pidFile)) {
        const pid = Number(readFileSync(pidFile, 'utf8').trim());
        if (Number.isInteger(pid) && pid > 0) {
          try {
            process.kill(pid, 'SIGTERM');
          } catch {
            // 进程已退出时忽略。
          }
        }
      }
    }
    if (dockerStarted) {
      captureAllowFailure('docker', ['rm', '-f', container]);
    }
    if (worktreeAdded) {
      captureAllowFailure('git', ['worktree', 'remove', '--force', sourceRoot], { cwd: repoRoot });
      captureAllowFailure('git', ['worktree', 'prune'], { cwd: repoRoot });
    }
    rmSync(temporaryRoot, { recursive: true, force: true });
  };

  try {
    console.log('1/6 创建隔离源码副本并构建 1.x 成品包');
    run('git', ['worktree', 'add', '--detach', sourceRoot, 'HEAD'], {
      cwd: repoRoot,
      label: '创建隔离源码副本',
    });
    worktreeAdded = true;
    run('bash', ['tools/build-release.sh', releaseVersion], {
      cwd: sourceRoot,
      label: '构建 1.x 成品包',
    });

    console.log('2/6 解压成品包到隔离目录');
    mkdirSync(packageRoot, { recursive: true });
    const artifact = join(sourceRoot, 'dist', `sandadmin-${releaseVersion}.tar.gz`);
    if (!existsSync(artifact)) {
      throw new Error(`成品包不存在：${artifact}`);
    }
    run('tar', ['-xzf', artifact, '-C', packageRoot], { label: '解压成品包' });
    const extracted = readdirSync(packageRoot).map((name) => join(packageRoot, name)).find((path) => {
      return existsSync(join(path, 'server', 'start.php'));
    });
    if (!extracted) {
      throw new Error('解压结果里找不到 server/start.php');
    }
    serverRoot = join(extracted, 'server');

    console.log('3/6 启动受控 PostgreSQL 测试容器');
    const dbPort = await freePort();
    run('docker', [
      'run',
      '-d',
      '--name',
      container,
      '-e',
      'POSTGRES_USER=sandadmin',
      '-e',
      `POSTGRES_PASSWORD=${dbPassword}`,
      '-e',
      'POSTGRES_DB=sandadmin',
      '-p',
      `127.0.0.1:${dbPort}:5432`,
      'postgres:16-alpine',
    ], { label: '启动 PostgreSQL 测试容器' });
    dockerStarted = true;
    await waitPostgres(container, dbUser, dbName);

    console.log('4/6 未安装状态启动成品包服务并读取一次性安装令牌');
    run('php', ['start.php', 'start', '-d'], {
      cwd: serverRoot,
      env: { ...process.env, SANDADMIN_WEB_WORKERS: '1' },
      label: '启动成品包服务',
    });
    serverStarted = true;
    await waitHttp200(`${baseURL}/health/live`, 30_000, '/health/live');
    const tokenPath = join(serverRoot, 'runtime', 'setup.token');
    await waitForFile(tokenPath, 20_000, 'server/runtime/setup.token');
    setupToken = readFileSync(tokenPath, 'utf8').trim();
    if (!/^[0-9a-f]{64}$/.test(setupToken)) {
      throw new Error('一次性安装令牌形状非法');
    }

    console.log('5/6 准备 Playwright 依赖与浏览器');
    if (!existsSync(join(adminWebRoot, 'node_modules', '.bin', 'playwright'))) {
      run('pnpm', ['install', '--frozen-lockfile'], {
        cwd: adminWebRoot,
        label: '安装 admin-web 依赖',
      });
    }
    run('pnpm', ['exec', 'playwright', 'install', 'chromium'], {
      cwd: adminWebRoot,
      label: '准备 Playwright Chromium',
    });

    console.log('6/6 真实浏览器执行安装、登录与全站巡检');
    const result = spawnSync(
      process.execPath,
      [
        join(adminWebRoot, 'e2e', 'run-sandai-playwright.mjs'),
        '--config=e2e/install-release.config.ts',
        'install-release.e2e.ts',
      ],
      {
        cwd: adminWebRoot,
        stdio: 'inherit',
        env: {
          ...process.env,
          SAND_E2E_BASE_URL: baseURL,
          SAND_E2E_SETUP_TOKEN: setupToken,
          SAND_E2E_PACKAGE_SERVER: serverRoot,
          SAND_E2E_PG_CONTAINER: container,
          SAND_E2E_DB_HOST: '127.0.0.1',
          SAND_E2E_DB_PORT: String(dbPort),
          SAND_E2E_DB_NAME: dbName,
          SAND_E2E_DB_USER: dbUser,
          SAND_E2E_DB_PASSWORD: dbPassword,
          SAND_E2E_ADMIN_USERNAME: 'admin',
          SAND_E2E_ADMIN_PASSWORD: adminPassword,
          SAND_E2E_ADMIN_PHONE: adminPhone,
          SAND_E2E_ADMIN_NICKNAME: '验收管理员',
        },
      },
    );
    if (result.error) {
      throw result.error;
    }
    if (result.status !== 0) {
      throw new Error(`真实浏览器验收失败，退出码 ${result.status ?? '未知'}`);
    }
    console.log('OK 成品包安装到 SandAI 全站端到端验收通过');
  } catch (error) {
    exitError = error;
    const secrets = [setupToken, dbPassword, adminPassword];
    if (serverRoot) {
      for (const file of [
        join(serverRoot, 'runtime', 'logs', 'stdout.log'),
        join(serverRoot, 'runtime', 'logs', 'workerman.log'),
      ]) {
        const tail = readTail(file, secrets);
        if (tail) {
          console.error(`\n--- ${file} 尾部（已脱敏）---\n${tail}`);
        }
      }
    }
  } finally {
    cleanup();
  }

  if (exitError) {
    throw exitError;
  }
}

try {
  await main();
} catch (error) {
  console.error(error instanceof Error ? `FAIL ${error.message}` : `FAIL ${String(error)}`);
  process.exitCode = 1;
}
