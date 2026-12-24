declare module '/src/mocks/browser.ts' {
  export const worker: {
    use: (...handlers: unknown[]) => void;
  };
}

declare module '/node_modules/.vite/deps/msw.js' {
  export const http: unknown;
  export const HttpResponse: unknown;
}
