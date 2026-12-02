import type { HttpHandler } from 'msw';

type HandlerModule = { default: HttpHandler[] };

// Each domain contributes one file exporting `default: HttpHandler[]`.
// This file is skipped explicitly; helpers like _shared.ts export [].
const modules = import.meta.glob<HandlerModule>('./*.ts', { eager: true });

const writeBoundary = modules['./_batch1aWriteBoundary.ts']?.default ?? [];

export const handlers: HttpHandler[] = [
  ...writeBoundary,
  ...Object.entries(modules)
    .filter(([path]) => path !== './index.ts' && path !== './_batch1aWriteBoundary.ts')
    .flatMap(([, mod]) => mod.default),
];
