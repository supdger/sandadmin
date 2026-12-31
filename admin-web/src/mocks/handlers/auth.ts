import { http, HttpResponse, type HttpHandler } from 'msw';

import { env } from '@/config/env';
import { fail, ok } from './_shared';

const base = env.apiBaseUrl;

const MOCK_PASSWORD = 'Admin@123456';
const CAPTCHA_AFTER_FAILURES = 3;
const LOCK_AFTER_FAILURES = 10;
const LOCK_MINUTES = 15;
const CLICK_TOLERANCE_PX = 40;
const CAPTCHA_WIDTH = 300;
const CAPTCHA_HEIGHT = 160;
const CAPTCHA_CHAR_COUNT = 3;

export interface MockUser {
  username: string;
  nickname: string;
  mustChangePassword: boolean;
  /** Permission strings reported by /me; `['*']` is the admin wildcard. */
  permissions: string[];
  /**
   * Expected password. `undefined` means the account exists but cannot log
   * in — used for demo accounts whose password comes from an env var that
   * may not be configured.
   */
  password?: string;
  // OpenAPI User fields surfaced by /me for the personal domain.
  phone?: string;
  email?: string | null;
  dept_id?: string | null;
  dept_name?: string | null;
  post_id?: string | null;
  post_name?: string | null;
  role_ids?: string[];
  role_names?: string[];
  is_admin?: boolean;
  is_super?: boolean;
}

interface CaptchaEntry {
  /** Flat [x1, y1, x2, y2, x3, y3] character centers in image coordinates. */
  centers: number[];
  verified: boolean;
}

// Demo accounts beyond admin/newbie get their password from env vars so no
// real credential ever lands in the repo. When the var is unset the account
// simply fails login like a wrong password.
const USERS: Record<string, MockUser> = {
  admin: {
    username: 'admin',
    nickname: '管理员',
    mustChangePassword: false,
    // `'*'` 已是通配；带上示例插件权限码让菜单/宿主判定有显式依据。
    permissions: ['*', 'sand_hello:page:read'],
    password: MOCK_PASSWORD,
    phone: '13800000001',
    email: 'admin@example.com',
    // 与 _v1data.mockUsers 的 u-admin 一致：沙盒网络、无岗位、超级管理员。
    dept_id: 'dept-root',
    dept_name: '沙盒网络',
    post_name: null,
    role_ids: ['role-super'],
    role_names: ['超级管理员'],
    is_admin: true,
    is_super: true,
  },
  newbie: {
    username: 'newbie',
    nickname: '新同事',
    mustChangePassword: true,
    permissions: ['*'],
    password: MOCK_PASSWORD,
    phone: '13800000002',
    email: 'newbie@example.com',
    // 与 _v1data.mockUsers 的 u-newbie 一致：前端组、前端工程师、技术负责人。
    dept_id: 'dept-frontend',
    dept_name: '前端组',
    post_id: 'post-2',
    post_name: '前端工程师',
    role_ids: ['role-tech-lead'],
    role_names: ['技术负责人'],
    is_admin: true,
    is_super: false,
  },
  // Read-only demo: menus and pages are visible, every write is denied.
  // The `system:*:index` codes let the v1 `/api/admin/v1` mocks serve list
  // pages while every mutating endpoint still returns PERMISSION_DENIED.
  viewer: {
    username: 'viewer',
    nickname: '只读用户',
    mustChangePassword: false,
    permissions: [
      'system:user:index',
      'system:dept:index',
      'system:post:index',
      'system:role:index',
      'system:menu:index',
      'system:login-log:index',
      'system:audit-log:index',
      'system:dict:index',
      'system:file:index',
      'system:announcement:index',
      'system:task:index',
    ],
    password: env.mockViewerPassword ?? undefined,
    phone: '13800000003',
    email: 'viewer@example.com',
    dept_id: 'dept-ops',
    dept_name: '运营部',
    post_id: 'post-4',
    post_name: '运营专员',
    role_ids: [],
    role_names: [],
    is_admin: false,
    is_super: false,
  },
  // No-permission demo: /me/menus is empty and every protected route 403s.
  guest: {
    username: 'guest',
    nickname: '访客',
    mustChangePassword: false,
    permissions: [],
    password: env.mockGuestPassword ?? undefined,
    phone: '13800000004',
    email: null,
    dept_id: 'dept-product',
    dept_name: '产品部',
    post_name: null,
    role_ids: [],
    role_names: [],
    is_admin: false,
    is_super: false,
  },
};

// Browser dev defaults to available so the one-click entry can be tried
// locally; tests flip it through __authMock. Production never runs MSW.
let devLoginAvailable = true;
const DEV_LOGIN_USERNAME = 'admin';

const failures = new Map<string, number>();
const lockedUntil = new Map<string, number>();
const captchas = new Map<string, CaptchaEntry>();
const SEED_TOKENS: ReadonlyArray<readonly [string, MockUser]> = [
  ['mock-admin-token', USERS.admin],
  ['mock-newbie-token', USERS.newbie],
  ['mock-viewer-token', USERS.viewer],
  ['mock-guest-token', USERS.guest],
];
const tokenToUser = new Map<string, MockUser>(SEED_TOKENS);
const seedUserStates = new Map(
  Object.values(USERS).map((user) => [
    user.username,
    { password: user.password, mustChangePassword: user.mustChangePassword },
  ]),
);
// v1 mock 用内存 + 浏览器本地标记模拟 Cookie；本地标记只在 mock 内使用，不进生产包。
const MOCK_SESSION_STORAGE_KEY = 'sandadmin.mockSessionUser';
let sessionUser: MockUser | undefined;
const loginTickets = new Map<string, string>();
let loginTicketSeq = 0;

interface MockSudoChallenge {
  challenge_id: string;
  operation: string;
  plugin_code: string;
  target_version: string | null;
  package_sha256: string | null;
  request_hash: string;
}

const sudoChallenges = new Map<string, MockSudoChallenge>();

let captchaSeq = 0;

const CHAR_POOL = '安装验证后台管理数据安全用户系统时间沙盒';
const INK_COLORS = [
  'rgb(22,93,255)',
  'rgb(60,120,40)',
  'rgb(180,80,40)',
  'rgb(120,60,160)',
  'rgb(30,30,30)',
];

/** Tiny deterministic PRNG so a captcha's layout is stable per id. */
function mulberry32(seed: number): () => number {
  let a = seed >>> 0;
  return () => {
    a += 0x6d2b79f5;
    let t = a;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

function hashId(id: string): number {
  let hash = 0;
  for (let i = 0; i < id.length; i += 1) {
    hash = (Math.imul(hash, 31) + id.charCodeAt(i)) >>> 0;
  }
  return hash;
}

function createCaptcha(): { captchaId: string; imageDataUrl: string } {
  captchaSeq += 1;
  const captchaId = `mock-captcha-${captchaSeq}`;
  const rand = mulberry32(hashId(captchaId));

  const centers: number[] = [];
  const chars: string[] = [];
  const usedX: number[] = [];
  for (let i = 0; i < CAPTCHA_CHAR_COUNT; i += 1) {
    // Spread characters across the canvas so centers stay tappable.
    let x = 0;
    for (let attempt = 0; attempt < 10; attempt += 1) {
      x = Math.round(50 + rand() * (CAPTCHA_WIDTH - 100));
      if (usedX.every((prev) => Math.abs(prev - x) > 70)) break;
    }
    usedX.push(x);
    const y = Math.round(60 + rand() * (CAPTCHA_HEIGHT - 110));
    centers.push(x, y);
    chars.push(CHAR_POOL[Math.floor(rand() * CHAR_POOL.length)]);
  }
  captchas.set(captchaId, { centers, verified: false });

  const noise = Array.from({ length: 14 }, () => {
    const cx = Math.round(rand() * CAPTCHA_WIDTH);
    const cy = Math.round(rand() * CAPTCHA_HEIGHT);
    const radius = Math.round(2 + rand() * 4);
    return `<circle cx="${cx}" cy="${cy}" r="${radius}" fill="rgb(200,205,215)"/>`;
  }).join('');

  const glyphs = chars
    .map((ch, i) => {
      const cx = centers[i * 2];
      const cy = centers[i * 2 + 1];
      const rotate = Math.round(rand() * 40 - 20);
      const fill = INK_COLORS[i % INK_COLORS.length];
      return `<text x="${cx}" y="${cy + 12}" text-anchor="middle" font-size="34" font-family="sans-serif" font-weight="600" fill="${fill}" transform="rotate(${rotate} ${cx} ${cy})">${ch}</text>`;
    })
    .join('');

  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${CAPTCHA_WIDTH}" height="${CAPTCHA_HEIGHT}"><rect width="${CAPTCHA_WIDTH}" height="${CAPTCHA_HEIGHT}" fill="rgb(247,248,250)"/>${noise}${glyphs}</svg>`;
  return { captchaId, imageDataUrl: `data:image/svg+xml;utf8,${encodeURIComponent(svg)}` };
}

function lockMinutesLeft(username: string, now: number): number {
  const until = lockedUntil.get(username) ?? 0;
  return Math.max(1, Math.ceil((until - now) / 60_000));
}

function bumpFailure(username: string): { count: number; justLocked: boolean } {
  const count = (failures.get(username) ?? 0) + 1;
  failures.set(username, count);
  if (count >= LOCK_AFTER_FAILURES) {
    lockedUntil.set(username, Date.now() + LOCK_MINUTES * 60_000);
    return { count, justLocked: true };
  }
  return { count, justLocked: false };
}

// 与真后端发牌接口的响应 data 同形：snake_case 令牌字段 + must_change_password。
function issueTokenPayload(token: string, mustChangePassword: boolean) {
  return {
    token_type: 'Bearer',
    expires_in: 3 * 3600,
    access_token: token,
    refresh_token: `${token}-refresh`,
    must_change_password: mustChangePassword,
  };
}

const v1AuthBase = `${base}/admin/v1`;

function authRequestId(): string {
  return `v1-auth-${Math.random().toString(36).slice(2, 10)}`;
}

function okAuthV1<T>(data: T, headers?: Record<string, string>) {
  return HttpResponse.json(
    { code: 'OK', message: '操作成功', data, request_id: authRequestId() },
    { headers },
  );
}

function failAuthV1(status: number, code: string, message: string) {
  return HttpResponse.json(
    { code, message, request_id: authRequestId() },
    { status },
  );
}

function loginUserPayload(user: MockUser) {
  return {
    user: {
      id: `user-${user.username}`,
      username: user.username,
      nickname: user.nickname,
      must_change_password: user.mustChangePassword,
    },
    must_change_password: user.mustChangePassword,
    first_setup: false,
  };
}

export default [
  http.get(`${v1AuthBase}/auth/captcha`, () => {
    const captcha = createCaptcha();
    return okAuthV1({
      captcha_id: captcha.captchaId,
      image_data_url: captcha.imageDataUrl,
    });
  }),

  http.post(`${v1AuthBase}/auth/captcha/verify`, async ({ request }) => {
    const body = (await request.json()) as { captcha_id?: string; points?: number[] };
    const captchaId = body.captcha_id ?? '';
    const entry = captchas.get(captchaId);
    const points = body.points ?? [];
    const withinTolerance =
      entry !== undefined &&
      points.length === CAPTCHA_CHAR_COUNT * 2 &&
      entry.centers.every((expected, i) => {
        if (i % 2 === 1) return true;
        const dx = points[i] - expected;
        const dy = points[i + 1] - entry.centers[i + 1];
        return Math.hypot(dx, dy) <= CLICK_TOLERANCE_PX;
      });

    if (!withinTolerance) {
      captchas.delete(captchaId);
      return failAuthV1(400, 'CAPTCHA_INVALID', '点的位置不对，请换一张重新点选');
    }
    entry.verified = true;
    loginTicketSeq += 1;
    const ticket = `mock-login-ticket-${loginTicketSeq}`;
    loginTickets.set(ticket, captchaId);
    return okAuthV1({ login_ticket: ticket });
  }),

  http.post(`${v1AuthBase}/auth/login`, async ({ request }) => {
    const body = (await request.json()) as {
      username?: string;
      password?: string;
      login_ticket?: string;
    };
    const username = body.username ?? '';
    const now = Date.now();

    const until = lockedUntil.get(username);
    if (until && until > now) {
      return failAuthV1(
        429,
        'RATE_LIMITED',
        `失败次数太多，账号已临时锁定，请 ${lockMinutesLeft(username, now)} 分钟后再试`,
      );
    }

    const ticket = body.login_ticket ?? '';
    const ticketCaptchaId = ticket ? loginTickets.get(ticket) : undefined;
    const captchaOk = Boolean(ticketCaptchaId && captchas.get(ticketCaptchaId)?.verified);
    if (ticket) {
      loginTickets.delete(ticket);
      if (ticketCaptchaId) {
        captchas.delete(ticketCaptchaId);
      }
    }

    if ((failures.get(username) ?? 0) >= CAPTCHA_AFTER_FAILURES && !captchaOk) {
      const bump = bumpFailure(username);
      if (bump.justLocked) {
        return failAuthV1(429, 'RATE_LIMITED', `失败次数太多，账号已锁定 ${LOCK_MINUTES} 分钟，请稍后再试`);
      }
      return failAuthV1(400, 'CAPTCHA_REQUIRED', '失败次数较多，请先完成下方验证再登录');
    }

    const user = USERS[username];
    if (user && user.password !== undefined && body.password === user.password) {
      failures.delete(username);
      const token = `mock-${username}-token`;
      tokenToUser.set(token, user);
      sessionUser = user;
      globalThis.localStorage?.setItem(MOCK_SESSION_STORAGE_KEY, user.username);
      return okAuthV1(loginUserPayload(user));
    }

    const bump = bumpFailure(username);
    if (bump.justLocked) {
      return failAuthV1(429, 'RATE_LIMITED', `失败次数太多，账号已锁定 ${LOCK_MINUTES} 分钟，请稍后再试`);
    }
    if (bump.count >= CAPTCHA_AFTER_FAILURES) {
      return failAuthV1(400, 'CAPTCHA_REQUIRED', '用户名或密码不正确，请先完成下方验证再登录');
    }
    return failAuthV1(401, 'LOGIN_FAILED', '用户名或密码不正确');
  }),

  http.post(`${v1AuthBase}/sudo/confirm`, async ({ request }) => {
    const user = mockUserForRequest(request);
    const body = (await request.json()) as { password?: string };
    if (!user) {
      return failAuthV1(401, 'UNAUTHENTICATED', '登录状态已失效，请重新登录');
    }
    if (user.password === undefined || body.password !== user.password) {
      return failAuthV1(401, 'CREDENTIAL_INVALID', '密码不正确，请检查后再试');
    }
    return okAuthV1({
      sudo_until_time: new Date(Date.now() + 10 * 60 * 1000).toISOString(),
      expires_in: 600,
    });
  }),

  http.post(`${v1AuthBase}/security/sudo/challenges`, async ({ request }) => {
    const user = mockUserForRequest(request);
    if (!user) {
      return failAuthV1(401, 'UNAUTHENTICATED', '登录状态已失效，请重新登录');
    }
    const body = (await request.json()) as {
      operation?: string;
      plugin_code?: string;
      target_version?: string | null;
      package_sha256?: string | null;
      request_hash?: string;
    };
    const challenge = {
      challenge_id: `mock-challenge-${crypto.randomUUID()}`,
      operation: body.operation ?? 'plugin_uninstall',
      plugin_code: body.plugin_code ?? '',
      target_version: body.target_version ?? null,
      package_sha256: body.package_sha256 ?? null,
      request_hash: body.request_hash ?? '',
    };
    sudoChallenges.set(challenge.challenge_id, challenge);
    return okAuthV1({
      challenge_id: challenge.challenge_id,
      methods: ['password'],
      expires_at: new Date(Date.now() + 5 * 60 * 1000).toISOString(),
    });
  }),

  http.post(`${v1AuthBase}/security/sudo/verify`, async ({ request }) => {
    const user = mockUserForRequest(request);
    const body = (await request.json()) as { challenge_id?: string; method?: string; credential?: string };
    if (!user) {
      return failAuthV1(401, 'UNAUTHENTICATED', '登录状态已失效，请重新登录');
    }
    const challenge = sudoChallenges.get(body.challenge_id ?? '');
    if (!challenge) {
      return failAuthV1(422, 'SUDO_CHALLENGE_INVALID', '二次验证凭据无效、已过期或与本次操作不匹配');
    }
    if (user.password === undefined || body.credential !== user.password) {
      return failAuthV1(401, 'CREDENTIAL_INVALID', '密码不正确，请检查后再试');
    }
    sudoChallenges.delete(challenge.challenge_id);
    return okAuthV1({
      approval_id: `mock-approval-${crypto.randomUUID()}`,
      sudo_token: `mock-sudo-${crypto.randomUUID()}`,
      expires_at: new Date(Date.now() + 5 * 60 * 1000).toISOString(),
    });
  }),

  http.post(`${v1AuthBase}/auth/logout`, () => {
    sessionUser = undefined;
    globalThis.localStorage?.removeItem(MOCK_SESSION_STORAGE_KEY);
    return okAuthV1(null);
  }),

  http.post(`${base}/auth/login`, async ({ request }) => {
    const body = (await request.json()) as {
      username?: string;
      password?: string;
      captchaId?: string;
      captchaAnswer?: number[];
    };
    const username = body.username ?? '';
    const now = Date.now();

    const until = lockedUntil.get(username);
    if (until && until > now) {
      return fail(4009, `失败次数太多，账号已临时锁定，请 ${lockMinutesLeft(username, now)} 分钟后再试`);
    }

    const failed = failures.get(username) ?? 0;
    const entry = body.captchaId ? captchas.get(body.captchaId) : undefined;
    const captchaOk = Boolean(entry?.verified);

    if (failed >= CAPTCHA_AFTER_FAILURES && !captchaOk) {
      const bump = bumpFailure(username);
      if (bump.justLocked) {
        return fail(4009, `失败次数太多，账号已锁定 ${LOCK_MINUTES} 分钟，请稍后再试`);
      }
      return fail(4001, '失败次数较多，请先完成下方验证再登录');
    }

    // The captcha is single-use: consume it whatever the outcome.
    if (body.captchaId) {
      captchas.delete(body.captchaId);
    }

    const user = USERS[username];
    if (user && user.password !== undefined && body.password === user.password) {
      failures.delete(username);
      const token = `mock-${username}-token`;
      tokenToUser.set(token, user);
      // 与真后端 JwtToken::generateToken 同形（snake_case），不做 case 转换。
      return ok(issueTokenPayload(token, user.mustChangePassword), '登录成功');
    }

    const bump = bumpFailure(username);
    if (bump.justLocked) {
      return fail(4009, `失败次数太多，账号已锁定 ${LOCK_MINUTES} 分钟，请稍后再试`);
    }
    if (bump.count >= CAPTCHA_AFTER_FAILURES) {
      return fail(4001, '用户名或密码不正确，请先完成下方验证再登录');
    }
    return fail(4002, '用户名或密码不正确');
  }),

  http.get(`${base}/auth/dev-login/available`, () =>
    devLoginAvailable
      ? ok({ available: true, username: DEV_LOGIN_USERNAME }, 'ok')
      : ok({ available: false }, 'ok'),
  ),

  http.post(`${base}/auth/dev-login`, () => {
    // Contract: an unavailable endpoint answers a bare 404, not an envelope.
    if (!devLoginAvailable) {
      return new HttpResponse(null, { status: 404 });
    }
    const user = USERS[DEV_LOGIN_USERNAME];
    const token = `mock-${user.username}-token`;
    tokenToUser.set(token, user);
    return ok(issueTokenPayload(token, user.mustChangePassword), '登录成功');
  }),

  http.post(`${base}/auth/logout`, () => ok(null)),

  http.get(`${base}/auth/captcha`, () => ok(createCaptcha())),

  http.post(`${base}/auth/captcha/verify`, async ({ request }) => {
    const body = (await request.json()) as { captchaId?: string; points?: number[] };
    const entry = body.captchaId ? captchas.get(body.captchaId) : undefined;
    const points = body.points ?? [];

    const withinTolerance =
      entry !== undefined &&
      points.length === CAPTCHA_CHAR_COUNT * 2 &&
      entry.centers.every((expected, i) => {
        // Compare pairwise (x, y) — order matters.
        if (i % 2 === 1) return true;
        const dx = points[i] - expected;
        const dy = points[i + 1] - entry.centers[i + 1];
        return Math.hypot(dx, dy) <= CLICK_TOLERANCE_PX;
      });

    if (withinTolerance) {
      entry.verified = true;
      return ok(true);
    }
    // Force the client to fetch a fresh image after a miss.
    if (body.captchaId) {
      captchas.delete(body.captchaId);
    }
    return fail(4004, '点的位置不对，请换一张重新点选');
  }),

  http.get(`${base}/auth/password/policy`, () =>
    ok({
      minLength: 8,
      requireMixedCase: true,
      requireDigit: true,
      requireSymbol: true,
      historyCheckCount: 3,
    }),
  ),

  http.post(`${base}/auth/password/force-change`, async ({ request }) => {
    const auth = request.headers.get('authorization') ?? '';
    if (!auth.replace(/^Bearer\s+/i, '')) {
      return fail(4010, '请先登录');
    }
    const body = (await request.json()) as { oldPassword?: string; newPassword?: string };
    if (body.oldPassword !== MOCK_PASSWORD) {
      return fail(4003, '当前密码不正确');
    }
    return ok(null, '密码已修改');
  }),

  http.get(`${base}/me`, ({ request }) => {
    const auth = request.headers.get('authorization') ?? '';
    const token = auth.replace(/^Bearer\s+/i, '');
    const user = tokenToUser.get(token);
    if (!user) {
      return fail(4010, '登录已过期，请重新登录');
    }
    return ok({
      id: `user-${user.username}`,
      username: user.username,
      nickname: user.nickname,
      mustChangePassword: user.mustChangePassword,
      permissions: [...user.permissions],
      phone: user.phone,
      email: user.email ?? null,
      dept_id: user.dept_id ?? null,
      dept_name: user.dept_name ?? null,
      post_id: user.post_id ?? null,
      post_name: user.post_name ?? null,
      role_ids: user.role_ids ?? [],
      role_names: user.role_names ?? [],
      is_admin: user.is_admin ?? false,
      is_super: user.is_super ?? false,
    });
  }),
] satisfies HttpHandler[];

/** Resolve a bearer token to its mock user; shared by sibling handlers. */
export function mockUserForToken(token: string): MockUser | undefined {
  return token ? tokenToUser.get(token) : sessionUser;
}

export function mockUserForRequest(request: Request): MockUser | undefined {
  const bearer = (request.headers.get('authorization') ?? '').replace(/^Bearer\s+/i, '');
  const user = mockUserForToken(bearer);
  if (user) {
    return user;
  }
  // 浏览器整页跳转会重建内存会话；仅从 mock 专用本地标记恢复演示用户名。
  const username = globalThis.localStorage?.getItem(MOCK_SESSION_STORAGE_KEY) ?? undefined;
  return username ? USERS[username] : undefined;
}

/** Test hooks: deterministic access to the mock's internal state. */
export const __authMock = {
  reset(): void {
    failures.clear();
    lockedUntil.clear();
    captchas.clear();
    captchaSeq = 0;
    sessionUser = undefined;
    globalThis.localStorage?.removeItem(MOCK_SESSION_STORAGE_KEY);
    loginTickets.clear();
    loginTicketSeq = 0;
    devLoginAvailable = true;
    for (const user of Object.values(USERS)) {
      const seed = seedUserStates.get(user.username);
      if (seed) {
        user.password = seed.password;
        user.mustChangePassword = seed.mustChangePassword;
      }
    }
    tokenToUser.clear();
    for (const [token, user] of SEED_TOKENS) {
      tokenToUser.set(token, user);
    }
  },
  setDevLoginAvailable(available: boolean): void {
    devLoginAvailable = available;
  },
  captchaCenters(captchaId: string): number[] | null {
    return captchas.get(captchaId)?.centers ?? null;
  },
};
