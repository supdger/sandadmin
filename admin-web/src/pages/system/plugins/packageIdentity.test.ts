import JSZip from 'jszip';
import { describe, expect, it } from 'vitest';

import { pluginCodeFromPackage } from './packageIdentity';

async function packageFile(manifest: unknown, name = 'sand-ai-1.0.0.zip'): Promise<File> {
  const zip = new JSZip();
  zip.file('manifest.json', JSON.stringify(manifest));
  zip.file('server/index.php', '<?php // fixture');
  const bytes = await zip.generateAsync({ type: 'arraybuffer' });
  return new File([bytes], name);
}

describe('pluginCodeFromPackage', () => {
  it('版本化文件名也能按包内清单得到真实插件编码', async () => {
    const file = await packageFile({ app: 'sand-ai' });

    await expect(pluginCodeFromPackage(file)).resolves.toBe('sand-ai');
  });

  it('缺清单或编码非法时拒绝继续上传', async () => {
    await expect(pluginCodeFromPackage(await packageFile({ app: 'Bad_App' }))).resolves.toBeNull();
    await expect(pluginCodeFromPackage(new File(['not-a-zip'], 'bad.zip'))).resolves.toBeNull();
  });
});
