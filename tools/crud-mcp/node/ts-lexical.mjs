#!/usr/bin/env node
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(new URL('../../../admin-web/package.json', import.meta.url));
const ts = require('typescript');

function scan(source, symbol, fileName = 'candidate.tsx') {
  if (symbol === '') {
    throw new Error('查找符号不能为空');
  }
  const kind = fileName.endsWith('.ts') && !fileName.endsWith('.tsx')
    ? ts.ScriptKind.TS
    : ts.ScriptKind.TSX;
  const tree = ts.createSourceFile(fileName, source, ts.ScriptTarget.Latest, true, kind);
  const hits = [];

  function visit(node) {
    if (ts.isIdentifier(node) && node.text === symbol) {
      hits.push({ kind: 'identifier', start: node.getStart(tree), end: node.getEnd() });
    } else if (ts.isStringLiteral(node) && node.text === symbol) {
      const start = node.getStart(tree) + 1;
      hits.push({ kind: 'string_content', start, end: start + symbol.length });
    } else if (ts.isNoSubstitutionTemplateLiteral(node) && node.text === symbol) {
      const start = node.getStart(tree) + 1;
      hits.push({ kind: 'template_content', start, end: start + symbol.length });
    }
    ts.forEachChild(node, visit);
  }

  visit(tree);
  hits.sort((a, b) => a.start - b.start || a.end - b.end);
  return hits;
}

function replace(source, symbol, replacement, occurrence) {
  if (symbol === replacement) {
    throw new Error('替换前后内容相同，拒绝空操作');
  }
  const hits = scan(source, symbol);
  if (hits.length === 0) {
    throw new Error('词法扫描未找到目标符号');
  }
  let index;
  let allowed;
  if (occurrence === null || occurrence === undefined) {
    if (hits.length !== 1) {
      throw new Error(`目标符号出现 ${hits.length} 次，必须显式指定第几次出现`);
    }
    index = 0;
    allowed = 0;
  } else {
    index = occurrence - 1;
    if (index < 0 || index >= hits.length) {
      throw new Error('指定符号出现次序不存在');
    }
    allowed = hits.length - 1;
  }
  const hit = hits[index];
  const output = source.slice(0, hit.start) + replacement + source.slice(hit.end);
  const rest = scan(output, symbol).length;
  if (rest !== allowed) {
    throw new Error(`替换后目标符号残留数量不符合预期：期望 ${allowed}，实际 ${rest}`);
  }
  return { content: output, replaced: 1, remaining: rest, kind: hit.kind };
}

function syntaxTree(source, fileName = 'candidate.tsx') {
  const kind = fileName.endsWith('.ts') && !fileName.endsWith('.tsx')
    ? ts.ScriptKind.TS
    : ts.ScriptKind.TSX;
  return ts.createSourceFile(fileName, source, ts.ScriptTarget.Latest, true, kind);
}

function insertText(source, insertion, text, guard) {
  const tree = syntaxTree(source);
  if (guard && guardPresent(tree, guard)) {
    return { content: source, replaced: 0, remaining: 0, kind: 'already_present' };
  }
  let position = -1;
  let listNode = null;
  if (insertion.kind === 'after_imports') {
    for (const statement of tree.statements) {
      if (ts.isImportDeclaration(statement)) {
        position = statement.getEnd();
      }
    }
  } else if (insertion.kind === 'array_end') {
    function visit(node) {
      if (ts.isVariableDeclaration(node)
        && ts.isIdentifier(node.name)
        && node.name.text === insertion.target
        && node.initializer
        && ts.isArrayLiteralExpression(node.initializer)) {
        position = node.initializer.end - 1;
        listNode = node.initializer;
      }
      ts.forEachChild(node, visit);
    }
    visit(tree);
    if (position === -1) {
      for (const statement of tree.statements) {
        if (!ts.isExportAssignment(statement)) {
          continue;
        }
        let exported = statement.expression;
        if (ts.isSatisfiesExpression(exported)) {
          exported = exported.expression;
        }
        if (ts.isParenthesizedExpression(exported)) {
          exported = exported.expression;
        }
        if (ts.isArrayLiteralExpression(exported)) {
          position = exported.end - 1;
          listNode = exported;
          break;
        }
      }
    }
  } else if (insertion.kind === 'object_end') {
    for (const statement of tree.statements) {
      if (ts.isExportAssignment(statement) && ts.isObjectLiteralExpression(statement.expression)) {
        position = statement.expression.end - 1;
        listNode = statement.expression;
        break;
      }
    }
    if (position === -1) {
      function visit(node) {
        if (ts.isObjectLiteralExpression(node) && position === -1) {
          position = node.end - 1;
          listNode = node;
        }
        ts.forEachChild(node, visit);
      }
      visit(tree);
    }
  }
  if (position < 0) {
    throw new Error('词法插入锚点不存在，拒绝盲目拼接');
  }
  let output = `${source.slice(0, position)}${text}${source.slice(position)}`;
  const entries = listNode && (ts.isArrayLiteralExpression(listNode) ? listNode.elements : listNode.properties);
  if (entries && entries.length > 0 && !entries.hasTrailingComma) {
    const lastEnd = entries[entries.length - 1].end;
    const close = listNode.end - 1;
    output = `${source.slice(0, lastEnd)},${source.slice(lastEnd, close)}${text}${source.slice(close)}`;
  }
  if (guard && !guardPresent(syntaxTree(output), guard)) {
    throw new Error('词法插入后目标片段缺失');
  }
  return { content: output, replaced: position === 0 ? 0 : 1, remaining: 0, kind: insertion.kind };
}

function guardPresent(tree, guard) {
  const importMatch = /from\s*(['"])(.*?)\1/.exec(guard);
  if (importMatch) {
    let found = false;
    function visitImport(node) {
      if (ts.isImportDeclaration(node)
        && ts.isStringLiteral(node.moduleSpecifier)
        && node.moduleSpecifier.text === importMatch[2]) {
        found = true;
      }
      ts.forEachChild(node, visitImport);
    }
    visitImport(tree);
    return found;
  }

  const pathMatch = /path\s*:\s*(['"])(.*?)\1/.exec(guard);
  if (pathMatch) {
    let found = false;
    function visitPath(node) {
      if (ts.isPropertyAssignment(node)
        && ts.isIdentifier(node.name)
        && node.name.text === 'path'
        && ts.isStringLiteral(node.initializer)
        && node.initializer.text === pathMatch[2]) {
        found = true;
      }
      ts.forEachChild(node, visitPath);
    }
    visitPath(tree);
    return found;
  }

  const keyMatch = /^\s*([A-Za-z_$][A-Za-z0-9_$]*)\s*:\s*$/.exec(guard);
  if (keyMatch) {
    let found = false;
    function visitKey(node) {
      if (ts.isPropertyAssignment(node)) {
        const name = node.name;
        if ((ts.isIdentifier(name) || ts.isStringLiteral(name)) && name.text === keyMatch[1]) {
          found = true;
        }
      }
      ts.forEachChild(node, visitKey);
    }
    visitKey(tree);
    return found;
  }

  return tree.getFullText().includes(guard);
}

async function main() {
  const chunks = [];
  for await (const chunk of process.stdin) {
    chunks.push(chunk);
  }
  const input = JSON.parse(Buffer.concat(chunks).toString('utf8'));
  const result = input.insert
    ? insertText(
      String(input.source ?? ''),
      input.insert,
      String(input.text ?? ''),
      input.guard === undefined ? '' : String(input.guard),
    )
    : replace(
      String(input.source ?? ''),
      String(input.symbol ?? ''),
      String(input.replacement ?? ''),
      input.occurrence === undefined ? null : Number(input.occurrence),
    );
  process.stdout.write(`${JSON.stringify(result)}\n`);
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main().catch((error) => {
    process.stderr.write(`${error instanceof Error ? error.message : String(error)}\n`);
    process.exitCode = 1;
  });
}

export { insertText, replace, scan };
