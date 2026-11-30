#!/bin/bash
# Rebuild the Simplified Chinese Factory copy from the installed original.
# The original app is read-only input; all writes stay in this workspace.
set -euo pipefail

WORK="$HOME/agent-work/assistant/factory-zh"
ORIGINAL="${FACTORY_ORIGINAL:-/Applications/Factory.app}"
APP="$WORK/out/Factory-zh.app"
EXTRACT_ROOT="$WORK/extracted"
EXTRACTED="$EXTRACT_ROOT/app"
PACK="$WORK/pack-final"

if [ "$WORK" != "$HOME/agent-work/assistant/factory-zh" ]; then
  echo "unsafe WORK path: $WORK" >&2
  exit 1
fi
if [ ! -d "$ORIGINAL" ]; then
  echo "original Factory app not found: $ORIGINAL" >&2
  exit 1
fi
BUNDLE_ID=$(/usr/libexec/PlistBuddy -c 'Print :CFBundleIdentifier' "$ORIGINAL/Contents/Info.plist" 2>/dev/null || true)
case "$(printf '%s' "$BUNDLE_ID" | tr '[:upper:]' '[:lower:]')" in
  *factory*|*droid*) ;;
  *) echo "refusing input: bundle id does not look like Factory/Droid: $BUNDLE_ID" >&2; exit 1 ;;
esac

RUNNING=$(python3 -c 'import subprocess,sys; app=sys.argv[1]+"/"; out=subprocess.check_output(["ps","-axo","pid=,args="],text=True,errors="replace"); print(" ".join(line.strip().split(None,1)[0] for line in out.splitlines() if len(line.strip().split(None,1))==2 and line.strip().split(None,1)[1].startswith(app)))' "$APP")
if [ -n "$RUNNING" ]; then
  echo "Factory-zh copy is running (pid: $RUNNING). Quit only that copy, then rerun rezh.sh." >&2
  exit 2
fi

mkdir -p "$WORK/out"
rm -rf "$EXTRACT_ROOT" "$PACK" "$APP"
cp -R "$ORIGINAL" "$APP"
mkdir -p "$EXTRACT_ROOT"

npx --yes @electron/asar extract "$APP/Contents/Resources/app.asar" "$EXTRACTED"

RENDERER=$(python3 -c 'import sys; from pathlib import Path; app=Path(sys.argv[1]); html=(app/".vite/renderer/main_window/index.html").read_text(encoding="utf-8"); marker="assets/index-"; pos=html.index(marker)+len(marker); end=html.index(".js",pos)+3; print(app/".vite/renderer/main_window/assets"/("index-"+html[pos:end]))' "$EXTRACTED")
if [ -z "$RENDERER" ] || [ ! -f "$RENDERER" ]; then
  echo "renderer index asset not found" >&2
  exit 1
fi

MAIN_BUNDLE=$(python3 -c 'import sys; from pathlib import Path; files=sorted((Path(sys.argv[1])/".vite/build").glob("initLifecycle-*.js")); print(files[0] if len(files)==1 else "")' "$EXTRACTED")
if [ -z "$MAIN_BUNDLE" ] || [ ! -f "$MAIN_BUNDLE" ]; then
  echo "expected exactly one initLifecycle bundle" >&2
  exit 1
fi

node "$WORK/tools/extract-en.js" "$RENDERER" > "$WORK/en-resources.json"
node "$WORK/tools/extract-main-en.js" "$MAIN_BUNDLE" > "$WORK/main-en-desktop.json"
if [ ! -s "$WORK/zh-translations.json" ] && [ -s "$WORK/zh-map.json" ]; then
  python3 - "$WORK/zh-map.json" "$WORK/zh-translations.json" <<'PYMAP'
import json,sys
entries=json.load(open(sys.argv[1]))['entries']
cache={}
for entry in entries:
    if entry.get('translation') and entry['original'] not in cache:
        cache[entry['original']]=entry['translation']
with open(sys.argv[2],'w',encoding='utf-8') as f:
    json.dump(cache,f,ensure_ascii=False,indent=2,sort_keys=True)
    f.write('\n')
print('rebuilt zh-translations.json from zh-map.json:',len(cache),'entries')
PYMAP
fi
python3 "$WORK/tools/postprocess_cache.py" >/dev/null
python3 "$WORK/tools/build_zh.py"

node - "$EXTRACTED" <<'JS'
const fs=require('fs'),path=require('path'),acorn=require('acorn');
const app=process.argv[2];
const html=fs.readFileSync(path.join(app,'.vite/renderer/main_window/index.html'),'utf8');
const asset=html.match(/assets\/(index-[^"']+\.js)/)[1];
const files=[
 path.join(app,'.vite/renderer/main_window/assets/resources-zh-CN.js'),
 path.join(app,'.vite/renderer/main_window/assets',asset),
 fs.readdirSync(path.join(app,'.vite/build')).find(x=>x.startsWith('initLifecycle-')&&x.endsWith('.js'))
].map((f,i)=>i===2?path.join(app,'.vite/build',f):f);
for(const file of files){
  acorn.parse(fs.readFileSync(file,'utf8'),{ecmaVersion:'latest',sourceType:'module'});
  console.log('syntax ok',path.basename(file));
}
JS

chmod +x "$EXTRACTED/node_modules/keytar/build/Release/keytar.node" 2>/dev/null || true
mkdir -p "$PACK"
npx --yes @electron/asar pack "$EXTRACTED" "$PACK/app.asar" --unpack "*.node"
rm -rf "$APP/Contents/Resources/app.asar" "$APP/Contents/Resources/app.asar.unpacked"
cp "$PACK/app.asar" "$APP/Contents/Resources/app.asar"
if [ -d "$PACK/app.asar.unpacked" ]; then
  cp -R "$PACK/app.asar.unpacked" "$APP/Contents/Resources/app.asar.unpacked"
  chmod +x "$APP/Contents/Resources/app.asar.unpacked/node_modules/keytar/build/Release/keytar.node" 2>/dev/null || true
fi

python3 - "$APP" <<'PY'
import hashlib,struct,subprocess,sys
from pathlib import Path
app=Path(sys.argv[1])
asar=app/'Contents/Resources/app.asar'
plist=app/'Contents/Info.plist'
probe=subprocess.run(['/usr/libexec/PlistBuddy','-c','Print :ElectronAsarIntegrity:Resources/app.asar:hash',str(plist)],text=True,capture_output=True)
if probe.returncode==0:
    data=asar.read_bytes()
    strlen=struct.unpack('<I',data[12:16])[0]
    digest=hashlib.sha256(data[16:16+strlen]).hexdigest()
    subprocess.run(['/usr/libexec/PlistBuddy','-c',f'Set :ElectronAsarIntegrity:Resources/app.asar:hash {digest}',str(plist)],check=True)
    subprocess.run(['/usr/libexec/PlistBuddy','-c','Set :ElectronAsarIntegrity:Resources/app.asar:algorithm SHA256',str(plist)],check=True)
    print('updated ElectronAsarIntegrity',digest)
else:
    print('ElectronAsarIntegrity not present; no hash update needed')
PY

codesign --force --deep --sign - "$APP"
xattr -cr "$APP" 2>/dev/null || true
codesign --verify --deep --strict "$APP"

python3 - "$WORK/patch-report.json" <<'PY'
import json,sys
r=json.load(open(sys.argv[1]))
print('rezh complete: entries=%s translated_renderer=%s translated_main=%s unmatched=%s' % (
 r['entries'],r['rendererLeafStrings']['translated'],r['mainLeafStrings']['translated'],r['unmatchedEntries']))
if r['unmatchedEntries']:
 print('unmatched originals listed in unmatched-originals.json')
PY
