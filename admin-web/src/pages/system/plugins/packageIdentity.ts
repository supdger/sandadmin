import JSZip from 'jszip';

const PLUGIN_CODE_PATTERN = /^[a-z0-9]+(-[a-z0-9]+)*$/;

/** 只读取 zip 根清单里的插件标识，不执行或落地包内任何内容。 */
export async function pluginCodeFromPackage(file: File): Promise<string | null> {
  try {
    const zip = await JSZip.loadAsync(file);
    const entry = zip.file('manifest.json');
    if (!entry) return null;
    const parsed: unknown = JSON.parse(await entry.async('string'));
    if (typeof parsed !== 'object' || parsed === null) return null;
    const app = (parsed as { app?: unknown }).app;
    if (typeof app !== 'string' || !PLUGIN_CODE_PATTERN.test(app)) return null;
    return app;
  } catch {
    return null;
  }
}
