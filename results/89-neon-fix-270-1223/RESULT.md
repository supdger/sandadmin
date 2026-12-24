# Gemini 4 Neon 定点收口 PR #270 结果（第 89 批）

- Neon 退出码：3
- 推送状态：skipped

warning: Invalid "unsandboxed" permission rules found; they are ignored and grant nothing:
  ~/.gemini/config/config.json:
    • unsandboxed(python3 -c "
import os, glob

paths = glob.glob(os.path.expanduser('~/Library/Application Support/*Antigravity*/**'), recursive=True)
for p in paths:
    if any(k in os.path.basename(p).lower() for k in ['locale', 'argv', 'settings', 'user']):
        print(p)

print('--- dotfiles ---')
dotpaths = glob.glob(os.path.expanduser('~/.antigravity*/**'), recursive=True)
for p in dotpaths:
    if any(k in os.path.basename(p).lower() for k in ['locale', 'argv', 'settings']):
        print(p)
")
    • unsandboxed(python3 -c "
import os, json

for path in ['~/.antigravity/argv.json', '~/.antigravity-ide/argv.json', '~/Library/Application Support/Antigravity/User/settings.json', '~/Library/Application Support/Antigravity/User/locale.json', '~/Library/Application Support/Antigravity IDE/User/settings.json', '~/Library/Application Support/Antigravity IDE/User/locale.json']:
    p = os.path.expanduser(path)
    if os.path.exists(p):
        print('=== ' + p + ' ===')
        try:
            with open(p, 'r') as f:
                print(f.read())
        except Exception as e:
            print(e)
")
    • unsandboxed(python3 -c "
import os, glob
print('Extensions in ~/.antigravity/extensions:', len(glob.glob(os.path.expanduser('~/.antigravity/extensions/*'))))
for ext in glob.glob(os.path.expanduser('~/.antigravity*/extensions/*zh-hans*')):
    print(ext)
for ext in glob.glob(os.path.expanduser('~/.vscode*/extensions/*zh-hans*')):
    print(ext)
")
    • unsandboxed(python3 -c "
import os
print(os.listdir(os.path.expanduser('~/.antigravity-ide')) if os.path.exists(os.path.expanduser('~/.antigravity-ide')) else 'None')
")
    • unsandboxed(python3 -c "
import json
with open('/Applications/Antigravity IDE.app/Contents/Resources/app/product.json') as f:
    d = json.load(f)
print('nameShort:', d.get('nameShort'))
print('dataFolderName:', d.get('dataFolderName'))
print('applicationName:', d.get('applicationName'))
")
    ... and 36 more

Fix: replace "unsandboxed" with "command" (e.g. command(git status)), or remove the rule. Edit the file directly or use /permissions.
root agent idle; waiting up to 10m0s for 1 background task(s)
Testing baseline `tests/Perf` in progress, waiting for the run to complete.
[agy] print timeout after 10m0s with turn in progress; returning partial output
error: print timeout after 10m0s with the turn still in progress; the response is partial
AGY_ERROR: {"short_error":"print timeout after 10m0s with the turn still in progress; the response is partial","status":"DEADLINE_EXCEEDED","retryable":false,"reason":"print_timeout"}

=== RUN COMPLETE ===
