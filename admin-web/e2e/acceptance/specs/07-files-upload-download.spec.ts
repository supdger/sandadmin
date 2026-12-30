import { FilesPage } from '../page-objects/FilesPage';
import { installStaticMockResponses, loginAsAdmin, watchPageProblems } from '../support/browser';
import { expect, test } from '../support/test';

test.describe('@core 文件上传与下载', () => {
  test('合法文件可上传、列表可见、可下载，非法文件有中文提示', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    const files = new FilesPage(page);
    await files.open();

    const legalName = `验收说明-${Date.now().toString(36)}.txt`;
    await files.uploadFile(legalName, 'text/plain', 'SandAdmin S14 acceptance file');
    await files.expectUploadDone(legalName);
    await expect(page.getByText(legalName).first()).toBeVisible();

    const downloadPromise = page.waitForEvent('download', { timeout: 10_000 });
    await files.downloadFirstVisibleFile();
    const download = await downloadPromise;
    expect(download.suggestedFilename().length).toBeGreaterThan(0);

    if (process.env.SAND_ACCEPTANCE_REAL !== '1') {
      await installStaticMockResponses(page, [
        {
          method: 'post',
          path: '/api/admin/v1/files',
          status: 422,
          body: {
            code: 'FILE_TYPE_FORBIDDEN',
            message: '此类型文件不允许上传，请换成图片、文档或压缩包',
            request_id: 'file-type-acceptance',
          },
        },
      ]);
    }
    const badName = `evil-${Date.now().toString(36)}.exe`;
    await files.uploadFile(badName, 'application/x-msdownload', 'bad');
    await files.expectUploadFailed(badName);
    await expect(page.getByText(/此类型文件不允许上传|文件类型|格式不支持/).first()).toBeVisible();

    const tooLarge = Buffer.alloc(100 * 1024 * 1024 + 1, 1);
    await page.locator('input[type="file"]').setInputFiles({
      name: 'too-large.bin',
      mimeType: 'application/octet-stream',
      buffer: tooLarge,
    });
    await expect(page.getByText('这个文件超过 100 MB，传不上去')).toBeVisible();
    assertNoProblems();
  });
});
