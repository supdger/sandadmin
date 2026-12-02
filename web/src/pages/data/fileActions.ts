import { downloadFile, type FileObject } from '@/api/v1/files';

const DB_NAME = 'sandadmin-batch1b-files';
const DB_VERSION = 1;
const BLOB_STORE = 'blobs';
const META_STORAGE_KEY = 'sandadmin.mock.batch1b.files';
const LOCAL_FILE_PREFIX = 'local-file-';

interface StoredFiles {
  uploaded: FileObject[];
  deleted_ids: string[];
}

const memoryBlobs = new Map<string, Blob>();

/** 把 Blob 存成文件下载。 */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  // 给浏览器一点时间开始下载再回收。
  setTimeout(() => URL.revokeObjectURL(url), 10_000);
}

/** 把 Blob 转成可预览的本地地址；调用方负责 revoke。 */
export function blobObjectUrl(blob: Blob): string {
  return URL.createObjectURL(blob);
}

/** 新标签页打开 PDF 等可直接渲染的内容。 */
export function openBlobTab(blob: Blob): void {
  const url = blobObjectUrl(blob);
  window.open(url, '_blank', 'noopener');
  // 新页签加载完成前不能回收；留给浏览器自行管理。
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

export interface PreviewTarget {
  fileId: string;
  name: string;
  mediaType: string;
  kind: string;
}

/** 判断文件是否可以在新页签里直接打开（PDF）。 */
export function isPdfPreview(target: PreviewTarget): boolean {
  return target.mediaType === 'application/pdf' || /\.pdf$/i.test(target.name);
}

function storage(): Storage | null {
  if (typeof window === 'undefined') return null;
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isFileObject(value: unknown): value is FileObject {
  if (!isObject(value)) return false;
  const item = value as Partial<FileObject>;
  return (
    typeof item.id === 'string' &&
    typeof item.original_name === 'string' &&
    typeof item.media_type === 'string' &&
    typeof item.size_bytes === 'number' &&
    typeof item.create_time === 'string'
  );
}

function readStoredFiles(): StoredFiles {
  const raw = storage()?.getItem(META_STORAGE_KEY);
  if (!raw) return { uploaded: [], deleted_ids: [] };
  try {
    const parsed = JSON.parse(raw) as unknown;
    if (!isObject(parsed)) return { uploaded: [], deleted_ids: [] };
    const uploaded = Array.isArray(parsed.uploaded) ? parsed.uploaded.filter(isFileObject) : [];
    const deleted = Array.isArray(parsed.deleted_ids)
      ? parsed.deleted_ids.filter((id): id is string => typeof id === 'string')
      : [];
    return { uploaded, deleted_ids: [...new Set(deleted)] };
  } catch {
    return { uploaded: [], deleted_ids: [] };
  }
}

function writeStoredFiles(next: StoredFiles): void {
  try {
    storage()?.setItem(META_STORAGE_KEY, JSON.stringify(next));
  } catch {
    // 浏览器拒绝写入时退化为当页内存态，不阻断页面上传流程。
  }
}

function openBlobDb(): Promise<IDBDatabase | null> {
  if (typeof indexedDB === 'undefined') return Promise.resolve(null);
  return new Promise((resolve) => {
    const request = indexedDB.open(DB_NAME, DB_VERSION);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(BLOB_STORE)) {
        db.createObjectStore(BLOB_STORE);
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => resolve(null);
    request.onblocked = () => resolve(null);
  });
}

async function putBlob(fileId: string, blob: Blob): Promise<void> {
  const db = await openBlobDb();
  if (!db) {
    memoryBlobs.set(fileId, blob);
    return;
  }
  try {
    await new Promise<void>((resolve, reject) => {
      const transaction = db.transaction(BLOB_STORE, 'readwrite');
      transaction.objectStore(BLOB_STORE).put(blob, fileId);
      transaction.oncomplete = () => resolve();
      transaction.onerror = () => reject(transaction.error ?? new Error('write failed'));
      transaction.onabort = () => reject(transaction.error ?? new Error('write aborted'));
    });
  } finally {
    db.close();
  }
}

async function readBlob(fileId: string): Promise<Blob | null> {
  const memory = memoryBlobs.get(fileId);
  if (memory) return memory;
  const db = await openBlobDb();
  if (!db) return null;
  try {
    return await new Promise<Blob | null>((resolve) => {
      const transaction = db.transaction(BLOB_STORE, 'readonly');
      const request = transaction.objectStore(BLOB_STORE).get(fileId);
      request.onsuccess = () => {
        resolve(request.result instanceof Blob ? request.result : null);
      };
      request.onerror = () => resolve(null);
    });
  } finally {
    db.close();
  }
}

async function removeBlob(fileId: string): Promise<void> {
  memoryBlobs.delete(fileId);
  const db = await openBlobDb();
  if (!db) return;
  try {
    await new Promise<void>((resolve) => {
      const transaction = db.transaction(BLOB_STORE, 'readwrite');
      transaction.objectStore(BLOB_STORE).delete(fileId);
      transaction.oncomplete = () => resolve();
      transaction.onerror = () => resolve();
      transaction.onabort = () => resolve();
    });
  } finally {
    db.close();
  }
}

const KIND_BY_EXT: Record<string, FileObject['kind']> = {
  jpg: 'image', jpeg: 'image', png: 'image', gif: 'image', webp: 'image', svg: 'image',
  pdf: 'document', doc: 'document', docx: 'document', txt: 'document', md: 'document', ppt: 'document', pptx: 'document',
  xls: 'sheet', xlsx: 'sheet', csv: 'sheet',
  zip: 'archive', rar: 'archive', '7z': 'archive', tar: 'archive', gz: 'archive',
};

function kindOfName(name: string): FileObject['kind'] {
  const ext = name.split('.').pop()?.toLowerCase() ?? '';
  return KIND_BY_EXT[ext] ?? 'other';
}

function mediaOfName(name: string, fallback: string): string {
  const ext = name.split('.').pop()?.toLowerCase() ?? '';
  const table: Record<string, string> = {
    pdf: 'application/pdf',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    zip: 'application/zip',
    png: 'image/png',
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
  };
  return table[ext] ?? fallback;
}

function randomSuffix(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return Math.random().toString(36).slice(2);
}

/** 本批演示上传的本地记录用这种前缀，避免和 mock 种子文件或真实后端 id 混淆。 */
export function isMockLocalFile(fileId: string): boolean {
  return fileId.startsWith(LOCAL_FILE_PREFIX);
}

export function listMockUploadedFiles(): FileObject[] {
  return readStoredFiles().uploaded;
}

export function readDeletedFileIds(): string[] {
  return readStoredFiles().deleted_ids;
}

/** 记录种子文件已在演示里删除；刷新后仍从列表隐藏。 */
export function markMockFileDeleted(fileId: string): void {
  const stored = readStoredFiles();
  if (stored.deleted_ids.includes(fileId)) return;
  writeStoredFiles({
    uploaded: stored.uploaded,
    deleted_ids: [fileId, ...stored.deleted_ids],
  });
}

/** 保存演示上传：元数据进 localStorage，内容进 IndexedDB。 */
export async function saveMockUploadedFile(file: File): Promise<FileObject> {
  const id = `${LOCAL_FILE_PREFIX}${Date.now().toString(36)}-${randomSuffix()}`;
  const record: FileObject = {
    id,
    original_name: file.name || '未命名文件',
    kind: kindOfName(file.name),
    media_type: mediaOfName(file.name, file.type || 'application/octet-stream'),
    size_bytes: file.size,
    usage_state: 'unused',
    usage_label: null,
    visibility: 'private',
    purpose: 'attachment',
    uploader_id: 'local-demo-user',
    uploader_name: '当前账号',
    create_time: new Date().toISOString(),
  };
  await putBlob(id, file);
  const stored = readStoredFiles();
  writeStoredFiles({
    uploaded: [record, ...stored.uploaded.filter((item) => item.id !== id)],
    deleted_ids: stored.deleted_ids,
  });
  return record;
}

/** 删除演示上传的元数据和内容。 */
export async function removeMockUploadedFile(fileId: string): Promise<void> {
  const stored = readStoredFiles();
  writeStoredFiles({
    uploaded: stored.uploaded.filter((item) => item.id !== fileId),
    deleted_ids: stored.deleted_ids,
  });
  await removeBlob(fileId);
}

export async function readMockFileBlob(fileId: string): Promise<Blob | null> {
  return readBlob(fileId);
}

/** 拉取文件内容：本批演示上传先读本地持久化内容，其余走契约下载。 */
export async function fetchFileBlob(file: FileObject): Promise<Blob> {
  if (isMockLocalFile(file.id)) {
    const blob = await readBlob(file.id);
    if (blob) return blob;
    throw new Error('local file content missing');
  }
  const downloaded = await downloadFile(file.id);
  return downloaded.blob;
}
