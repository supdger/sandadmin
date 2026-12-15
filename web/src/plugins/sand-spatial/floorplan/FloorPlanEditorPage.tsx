import { useState } from 'react';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Card, Input, SideSheet, Space, Toast, Typography } from '@douyinfe/semi-ui';
import { useNavigate, useParams } from 'react-router';

import { uploadFile } from '@/api/v1/files';
import { env } from '@/config/env';
import { useCan } from '@/hooks/useCan';

import {
  FloorPlanError,
  getFloorPlan,
  listFloorPlanRevisions,
  restoreFloorPlanRevision,
  saveFloorPlan,
} from './api';
import FloorPlanCanvas from './FloorPlanCanvas';
import { regionPoints } from './geometry';
import type {
  FloorPlan,
  FloorPlanBinding,
  FloorPlanLayout,
  FloorPlanRevision,
  RoomStatusStyle,
  RoomSummary,
} from './types';

export interface FloorPlanEditorPageProps {
  rooms?: RoomSummary[];
  roomStatusMap?: Record<string, RoomStatusStyle>;
  onRoomClick?: (roomNodeId: string) => void;
}

function fileDownloadUrl(fileId: string): string {
  return `${env.apiBaseUrl.replace(/\/+$/, '')}/admin/v1/files/${encodeURIComponent(fileId)}/download`;
}

function RevisionPreview({ revision }: { revision: FloorPlanRevision }) {
  const width = 480;
  const height = 300;
  return (
    <svg className="mt-2 w-full rounded border border-slate-200 bg-slate-50" viewBox={`0 0 ${width} ${height}`}>
      {revision.bg_image_url && <image href={revision.bg_image_url} width={width} height={height} preserveAspectRatio="none" opacity="0.7" />}
      {revision.layout.regions.map((region) => (
        <polygon
          key={region.key}
          points={regionPoints(region, revision.layout)
            .map((point) => `${point.x * width},${point.y * height}`)
            .join(' ')}
          fill="#38bdf8"
          fillOpacity="0.35"
          stroke="#334155"
        />
      ))}
    </svg>
  );
}

/** 楼层平面图编辑页；外部插件可复用本页或只复用 FloorPlanCanvas。 */
export default function FloorPlanEditorPage({
  rooms = [],
  roomStatusMap,
  onRoomClick,
}: FloorPlanEditorPageProps) {
  const params = useParams();
  const floorNodeId = params.floorNodeId ?? '';
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const canUpdate = useCan('sand_spatial:floor_plan:update');
  const [floorInput, setFloorInput] = useState('1');
  const [draft, setDraft] = useState<FloorPlan | null>(null);
  const [saving, setSaving] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [historyOpen, setHistoryOpen] = useState(false);
  const [preview, setPreview] = useState<FloorPlanRevision | null>(null);
  const [canvasResetKey, setCanvasResetKey] = useState(0);

  const planQuery = useQuery({
    queryKey: ['sand-spatial-floor-plan', floorNodeId],
    queryFn: () => getFloorPlan(floorNodeId),
    enabled: floorNodeId !== '',
  });
  const revisionsQuery = useQuery({
    queryKey: ['sand-spatial-floor-plan-revisions', floorNodeId],
    queryFn: () => listFloorPlanRevisions(floorNodeId),
    enabled: historyOpen && floorNodeId !== '',
  });

  const [loadedPlan, setLoadedPlan] = useState(planQuery.data);
  if (planQuery.data && planQuery.data !== loadedPlan) {
    setLoadedPlan(planQuery.data);
    setDraft(planQuery.data);
  }

  if (floorNodeId === '') {
    return (
      <Card title="楼层平面图">
        <Space vertical align="start">
          <Typography.Text>输入楼层节点编号后进入画图页面。</Typography.Text>
          <Input value={floorInput} onChange={setFloorInput} style={{ width: 240 }} placeholder="楼层节点编号" />
          <Button theme="solid" onClick={() => navigate(`/plugin/sand-spatial/floorplan/${encodeURIComponent(floorInput)}`)}>
            进入画图
          </Button>
        </Space>
      </Card>
    );
  }

  function updateDraft(patch: Partial<FloorPlan>): void {
    setDraft((current) => (current ? { ...current, ...patch } : current));
  }

  function handleCanvasChange(layout: FloorPlanLayout, bindings: FloorPlanBinding[]): void {
    setDraft((current) => (current ? { ...current, layout, bindings } : current));
  }

  async function refreshAfterConflict(): Promise<void> {
    const result = await planQuery.refetch();
    if (result.data) {
      setDraft(result.data);
      setCanvasResetKey((value) => value + 1);
    }
  }

  async function save(): Promise<void> {
    if (!draft || !canUpdate) {
      return;
    }
    setSaving(true);
    try {
      const saved = await saveFloorPlan(floorNodeId, {
        expected_version: draft.version,
        bg_file_id: draft.bg_file_id,
        bg_image_url: draft.bg_image_url,
        aspect_ratio: draft.aspect_ratio,
        layout: draft.layout,
        bindings: draft.bindings,
      });
      setDraft(saved);
      await queryClient.invalidateQueries({ queryKey: ['sand-spatial-floor-plan', floorNodeId] });
      await queryClient.invalidateQueries({ queryKey: ['sand-spatial-floor-plan-revisions', floorNodeId] });
      Toast.success('楼层平面图已保存');
    } catch (error) {
      if (error instanceof FloorPlanError && error.status === 409) {
        Toast.warning('平面图刚被别人改过，已为你刷新最新内容');
        await refreshAfterConflict();
      } else {
        Toast.error(error instanceof Error ? error.message : '保存失败');
      }
    } finally {
      setSaving(false);
    }
  }

  async function uploadBackground(file: File): Promise<void> {
    setUploading(true);
    try {
      // 宿主文件用途授权扩展尚未开放；带 usage 反而会让下载全部被拒。
      const uploaded = await uploadFile(file, { visibility: 'public' });
      updateDraft({ bg_file_id: uploaded.id, bg_image_url: fileDownloadUrl(uploaded.id) });
      Toast.success('底图已上传，保存后生效');
    } catch (error) {
      Toast.error(error instanceof Error ? error.message : '底图上传失败，也可以直接填写图片地址');
    } finally {
      setUploading(false);
    }
  }

  async function restore(revision: FloorPlanRevision): Promise<void> {
    if (!draft || !canUpdate) {
      return;
    }
    try {
      const restored = await restoreFloorPlanRevision(floorNodeId, revision.id, draft.version);
      setDraft(restored);
      setCanvasResetKey((value) => value + 1);
      setPreview(null);
      await queryClient.invalidateQueries({ queryKey: ['sand-spatial-floor-plan', floorNodeId] });
      await queryClient.invalidateQueries({ queryKey: ['sand-spatial-floor-plan-revisions', floorNodeId] });
      Toast.success(`已恢复到第 ${revision.version} 版，并保存为新版本`);
    } catch (error) {
      if (error instanceof FloorPlanError && error.status === 409) {
        Toast.warning('恢复失败：平面图刚被别人改过，请刷新历史后再试');
        await refreshAfterConflict();
      } else {
        Toast.error(error instanceof Error ? error.message : '恢复失败');
      }
    }
  }

  if (planQuery.isError) {
    return <Card title="楼层平面图"><Typography.Text type="danger">平面图加载失败，请稍后刷新重试。</Typography.Text></Card>;
  }
  if (planQuery.isPending || !draft) {
    return <Card title="楼层平面图"><Typography.Text>正在加载…</Typography.Text></Card>;
  }

  return (
    <div className="space-y-4">
      <Card>
        <div className="flex flex-wrap items-end gap-3">
          <div>
            <Typography.Text strong>楼层节点</Typography.Text>
            <div>{draft.floor_node_id}</div>
          </div>
          <div>
            <Typography.Text strong>当前版本</Typography.Text>
            <div>{draft.version === 0 ? '尚未保存' : `第 ${draft.version} 版`}</div>
          </div>
          <label className="block">
            <Typography.Text strong>底图上传</Typography.Text>
            <input
              aria-label="上传底图"
              className="mt-1 block text-sm"
              type="file"
              accept="image/*"
              disabled={uploading || !canUpdate}
              onChange={(event) => {
                const file = event.target.files?.[0];
                if (file) {
                  void uploadBackground(file);
                }
                event.currentTarget.value = '';
              }}
            />
          </label>
          <Input
            style={{ width: 300 }}
            value={draft.bg_image_url ?? ''}
            disabled={!canUpdate}
            onChange={(value) => updateDraft({ bg_image_url: value || null, bg_file_id: null })}
            placeholder="也可以直接填写底图 URL"
          />
          <label>
            <Typography.Text strong>宽高比</Typography.Text>
            <input
              aria-label="画布宽高比"
              className="mt-1 block w-24 rounded border border-slate-200 px-2 py-1"
              type="number"
              min="0.1"
              step="0.1"
              value={draft.aspect_ratio ?? 1.6}
              disabled={!canUpdate}
              onChange={(event) => updateDraft({ aspect_ratio: Number(event.target.value) || 1.6 })}
            />
          </label>
          <Button theme="solid" loading={saving} disabled={!canUpdate} onClick={() => void save()}>保存整层</Button>
          <Button onClick={() => setHistoryOpen(true)}>历史版本</Button>
          {!canUpdate && <Typography.Text size="small" type="tertiary">当前账号只有查看权限</Typography.Text>}
        </div>
      </Card>

      <FloorPlanCanvas
        key={`${draft.floor_node_id}:${canvasResetKey}`}
        value={draft}
        rooms={rooms}
        roomStatusMap={roomStatusMap}
        onRoomClick={onRoomClick}
        onChange={handleCanvasChange}
        readOnly={!canUpdate}
      />

      <SideSheet title="最近 20 版历史" visible={historyOpen} onCancel={() => { setHistoryOpen(false); setPreview(null); }} width={520}>
        {revisionsQuery.isPending && <Typography.Text>正在读取历史…</Typography.Text>}
        {revisionsQuery.isError && <Typography.Text type="danger">历史版本读取失败。</Typography.Text>}
        <div className="space-y-3">
          {(revisionsQuery.data ?? []).map((revision) => (
            <div key={revision.id} className="rounded border border-slate-100 p-3">
              <div className="flex items-center justify-between">
                <Typography.Text strong>第 {revision.version} 版</Typography.Text>
                <Space>
                  <Button size="small" onClick={() => setPreview(preview?.id === revision.id ? null : revision)}>预览</Button>
                  <Button size="small" theme="solid" disabled={!canUpdate} onClick={() => void restore(revision)}>恢复</Button>
                </Space>
              </div>
              <Typography.Text size="small" type="tertiary">{revision.create_time} · 保存人 {revision.saved_by}</Typography.Text>
              {preview?.id === revision.id && <RevisionPreview revision={revision} />}
            </div>
          ))}
          {(revisionsQuery.data ?? []).length === 0 && !revisionsQuery.isPending && (
            <Typography.Text type="tertiary">还没有保存历史。</Typography.Text>
          )}
        </div>
      </SideSheet>
    </div>
  );
}
