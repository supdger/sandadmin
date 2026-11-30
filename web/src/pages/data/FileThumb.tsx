import { useMemo } from 'react';

import { IconFile, IconImage } from '@douyinfe/semi-icons';
import { useQuery } from '@tanstack/react-query';

import type { FileObject } from '@/api/v1/files';
import { blobObjectUrl, fetchFileBlob } from './fileActions';

const KIND_ICON: Record<FileObject['kind'], typeof IconFile> = {
  image: IconImage,
  document: IconFile,
  sheet: IconFile,
  archive: IconFile,
  other: IconFile,
};

interface FileThumbProps {
  file: FileObject;
  size?: number;
}

/**
 * 文件缩略图：图片懒加载真实内容，其余类型显示类型图标。
 * 缩略图 blob 地址保留给浏览器会话复用，避免行删除或分页时正在加载的图片报错。
 */
export function FileThumb({ file, size = 32 }: FileThumbProps) {
  const isImage = file.kind === 'image';

  const imageBlob = useQuery({
    queryKey: ['file-blob', file.id],
    queryFn: () => fetchFileBlob(file).then((blob) => ({ blob })),
    enabled: isImage,
    staleTime: 5 * 60_000,
    retry: false,
  });

  // 个别环境（如测试 DOM）没有 createObjectURL，退回类型图标而不是让整页崩掉。
  const objectUrl = useMemo(() => {
    if (!isImage || !imageBlob.data) return null;
    try {
      return blobObjectUrl(imageBlob.data.blob);
    } catch {
      return null;
    }
  }, [isImage, imageBlob.data]);
  if (objectUrl) {
    return (
      <img
        src={objectUrl}
        alt={file.original_name}
        className="rounded border border-[var(--semi-color-border)] object-cover"
        style={{ width: size, height: size }}
      />
    );
  }

  const Icon = KIND_ICON[file.kind] ?? IconFile;
  return (
    <span
      className="inline-flex items-center justify-center rounded border border-[var(--semi-color-border)] bg-[var(--semi-color-fill-0)] text-[var(--semi-color-text-2)]"
      style={{ width: size, height: size }}
    >
      <Icon size="small" />
    </span>
  );
}
