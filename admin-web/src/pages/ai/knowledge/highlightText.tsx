import type { ReactNode } from 'react';

/** 与内置 database 检索相近地提取关键词：中文整词与相邻两字、拉丁字母数字整词。 */
export function keywordTerms(query: string): string[] {
  const matches = query.toLowerCase().match(/[\p{Script=Han}]+|[a-z0-9]+/gu) ?? [];
  const terms: string[] = [];
  for (const token of matches) {
    if (/^\p{Script=Han}+$/u.test(token)) {
      if (token.length <= 4) {
        terms.push(token);
      }
      for (let index = 0; index < token.length - 1; index += 1) {
        terms.push(token.slice(index, index + 2));
      }
    } else if (token.length >= 2) {
      terms.push(token);
    }
  }

  return Array.from(new Set(terms)).sort((a, b) => b.length - a.length).slice(0, 12);
}

/** 纯 React 文本高亮，不经过 HTML 字符串，命中词用 mark 标签标出。 */
export function highlightKeywords(text: string, query: string): ReactNode {
  const terms = keywordTerms(query);
  if (text === '' || terms.length === 0) {
    return text;
  }
  const lower = text.toLowerCase();
  const parts: ReactNode[] = [];
  let cursor = 0;
  let key = 0;
  while (cursor < text.length) {
    let hitIndex = -1;
    let hitTerm = '';
    for (const term of terms) {
      const index = lower.indexOf(term, cursor);
      if (index >= 0 && (hitIndex < 0 || index < hitIndex || (index === hitIndex && term.length > hitTerm.length))) {
        hitIndex = index;
        hitTerm = term;
      }
    }
    if (hitIndex < 0) {
      break;
    }
    if (hitIndex > cursor) {
      parts.push(text.slice(cursor, hitIndex));
    }
    key += 1;
    parts.push(
      <mark key={key} className="rounded bg-[var(--semi-color-warning-light-hover)] px-0.5 text-inherit">
        {text.slice(hitIndex, hitIndex + hitTerm.length)}
      </mark>,
    );
    cursor = hitIndex + hitTerm.length;
  }
  parts.push(text.slice(cursor));

  return parts;
}
