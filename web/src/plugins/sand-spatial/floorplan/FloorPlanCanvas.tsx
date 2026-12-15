import { useMemo, useRef, useState } from 'react';
import type { MouseEvent as ReactMouseEvent } from 'react';

import { Button, Card, Tag, Typography } from '@douyinfe/semi-ui';

import {
  mergeRegions,
  moveSharedVertex,
  normalizePoint,
  pruneUnusedVertices,
  regionArea,
  regionCentroid,
  regionPoints,
  roomStatusPresentation,
  snapToVertex,
  splitRegionByChord,
} from './geometry';
import type {
  FloorPlan,
  FloorPlanBinding,
  FloorPlanLayout,
  Point,
  RoomStatusStyle,
  RoomSummary,
} from './types';

const CANVAS_WIDTH = 1000;

export interface FloorPlanCanvasProps {
  value: FloorPlan;
  rooms?: RoomSummary[];
  roomStatusMap?: Record<string, RoomStatusStyle>;
  onRoomClick?: (roomNodeId: string) => void;
  onChange?: (layout: FloorPlanLayout, bindings: FloorPlanBinding[]) => void;
  readOnly?: boolean;
}

type CanvasMode = 'draw' | 'pan' | 'split';

function keyNumber(keys: string[], prefix: string): number {
  let highest = 0;
  for (const key of keys) {
    if (key.startsWith(prefix)) {
      const number = Number(key.slice(prefix.length));
      if (Number.isInteger(number) && number > highest) {
        highest = number;
      }
    }
  }
  return highest + 1;
}

/** SVG 楼层平面图画布：共用顶点、吸附、拖拽、合并拆分与绑定面板。 */
export function FloorPlanCanvas({
  value,
  rooms = [],
  roomStatusMap = {},
  onRoomClick,
  onChange,
  readOnly = false,
}: FloorPlanCanvasProps) {
  const layout = value.layout;
  const bindings = value.bindings;
  const [selectedKeys, setSelectedKeys] = useState<string[]>([]);
  const [draftKeys, setDraftKeys] = useState<string[]>([]);
  const [draftCreatedKeys, setDraftCreatedKeys] = useState<string[]>([]);
  const [splitKeys, setSplitKeys] = useState<string[]>([]);
  const [mode, setMode] = useState<CanvasMode>('draw');
  const [zoom, setZoom] = useState(1);
  const [pan, setPan] = useState<Point>({ x: 0, y: 0 });
  const [dragVertexKey, setDragVertexKey] = useState<string | null>(null);
  const [panStart, setPanStart] = useState<{ pointer: Point; pan: Point } | null>(null);
  const [keptRoomId, setKeptRoomId] = useState('');
  const [error, setError] = useState('');
  const [planVersion, setPlanVersion] = useState(value.version);
  const vertexDragMoved = useRef(false);
  if (planVersion !== value.version) {
    setPlanVersion(value.version);
    const vertexKeys = new Set(layout.vertices.map((vertex) => vertex.key));
    const referencedVertexKeys = new Set(layout.regions.flatMap((region) => region.vertex_keys));
    const regionKeys = new Set(layout.regions.map((region) => region.key));
    const canContinueDraft = draftKeys.length > 0
      && draftKeys.every((key) => vertexKeys.has(key) && !referencedVertexKeys.has(key));
    if (!canContinueDraft) {
      setDraftKeys([]);
      setDraftCreatedKeys([]);
    }
    setSelectedKeys(selectedKeys.filter((key) => regionKeys.has(key)));
    setSplitKeys([]);
    setDragVertexKey(null);
    setKeptRoomId('');
    setError('');
  }
  const aspectRatio = value.aspect_ratio && value.aspect_ratio > 0 ? value.aspect_ratio : 1.6;
  const canvasHeight = CANVAS_WIDTH / aspectRatio;
  const verticesByKey = useMemo(
    () => new Map(layout.vertices.map((vertex) => [vertex.key, vertex])),
    [layout.vertices],
  );
  const bindingByRegion = useMemo(
    () => new Map(bindings.map((binding) => [binding.region_key, binding])),
    [bindings],
  );
  const boundRoomIds = useMemo(
    () => new Set(bindings.map((binding) => binding.room_node_id)),
    [bindings],
  );
  const unboundRooms = rooms.filter((room) => !boundRoomIds.has(room.room_node_id));
  const selectedKey = selectedKeys[0] ?? '';
  const selectedBinding = selectedKey ? bindingByRegion.get(selectedKey) : undefined;
  const mergeRoomIds = [
    ...new Set(
      bindings
        .filter((binding) => selectedKeys.includes(binding.region_key))
        .map((binding) => binding.room_node_id),
    ),
  ];
  const keptRoomChoice = mergeRoomIds.includes(keptRoomId) ? keptRoomId : '';

  function commit(nextLayout: FloorPlanLayout, nextBindings = bindings): void {
    const regionByKey = new Map(nextLayout.regions.map((region) => [region.key, region]));
    const measuredBindings = nextBindings.map((binding) => {
      const region = regionByKey.get(binding.region_key);
      return region ? { ...binding, area_ratio: regionArea(region, nextLayout) } : binding;
    });
    onChange?.(nextLayout, measuredBindings);
  }

  function svgPoint(event: ReactMouseEvent<SVGSVGElement>): Point {
    const rect = event.currentTarget.getBoundingClientRect();
    const rawX = ((event.clientX - rect.left) / rect.width) * CANVAS_WIDTH;
    const rawY = ((event.clientY - rect.top) / rect.height) * canvasHeight;
    return normalizePoint({
      x: (rawX - pan.x) / zoom / CANVAS_WIDTH,
      y: (rawY - pan.y) / zoom / canvasHeight,
    });
  }

  function addDraftVertex(vertexKey: string): void {
    if (draftKeys[0] === vertexKey && draftKeys.length >= 3) {
      finishRegion();
      return;
    }
    if (!draftKeys.includes(vertexKey)) {
      setDraftKeys([...draftKeys, vertexKey]);
    }
  }

  function placePoint(point: Point): void {
    const snapped = snapToVertex(point, layout.vertices);
    if (snapped) {
      addDraftVertex(snapped.key);
      return;
    }
    const key = `v${keyNumber(layout.vertices.map((vertex) => vertex.key), 'v')}`;
    const nextLayout = {
      ...layout,
      vertices: [...layout.vertices, { key, x: point.x, y: point.y }],
    };
    commit(nextLayout);
    setDraftKeys([...draftKeys, key]);
    setDraftCreatedKeys([...draftCreatedKeys, key]);
  }

  function finishRegion(): void {
    if (draftKeys.length < 3) {
      return;
    }
    const key = `r${keyNumber(layout.regions.map((region) => region.key), 'r')}`;
    commit({ ...layout, regions: [...layout.regions, { key, vertex_keys: draftKeys }] });
    setDraftKeys([]);
    setDraftCreatedKeys([]);
    setSelectedKeys([key]);
  }

  function cancelDraft(): void {
    const createdKeys = new Set(draftCreatedKeys);
    if (createdKeys.size > 0) {
      commit({
        ...layout,
        vertices: layout.vertices.filter((vertex) => !createdKeys.has(vertex.key)),
      });
    }
    setDraftKeys([]);
    setDraftCreatedKeys([]);
  }

  function handleCanvasMouseDown(event: ReactMouseEvent<SVGSVGElement>): void {
    if (readOnly) {
      return;
    }
    if (mode === 'pan') {
      setPanStart({
        pointer: { x: event.clientX, y: event.clientY },
        pan,
      });
    }
  }

  function handleCanvasClick(event: ReactMouseEvent<SVGSVGElement>): void {
    if (readOnly || mode !== 'draw') {
      return;
    }
    placePoint(svgPoint(event));
  }

  function handleCanvasMove(event: ReactMouseEvent<SVGSVGElement>): void {
    if (dragVertexKey) {
      vertexDragMoved.current = true;
      commit(moveSharedVertex(layout, dragVertexKey, svgPoint(event)));
      return;
    }
    if (panStart) {
      const rect = event.currentTarget.getBoundingClientRect();
      setPan({
        x: panStart.pan.x + ((event.clientX - panStart.pointer.x) / rect.width) * CANVAS_WIDTH,
        y: panStart.pan.y + ((event.clientY - panStart.pointer.y) / rect.height) * canvasHeight,
      });
    }
  }

  function handleVertexClick(event: ReactMouseEvent<SVGCircleElement>, vertexKey: string): void {
    event.stopPropagation();
    if (readOnly) {
      return;
    }
    if (vertexDragMoved.current) {
      vertexDragMoved.current = false;
      return;
    }
    if (mode === 'draw') {
      addDraftVertex(vertexKey);
      return;
    }
    if (mode === 'split') {
      const next = splitKeys.includes(vertexKey) ? splitKeys : [...splitKeys, vertexKey].slice(-2);
      setSplitKeys(next);
    }
  }

  function handleVertexMouseDown(event: ReactMouseEvent<SVGCircleElement>, vertexKey: string): void {
    event.stopPropagation();
    if (!readOnly && mode === 'draw' && draftKeys.length === 0) {
      vertexDragMoved.current = false;
      setDragVertexKey(vertexKey);
    }
  }

  function selectRegion(regionKey: string, additive: boolean): void {
    setSelectedKeys((current) => {
      if (additive) {
        return current.includes(regionKey)
          ? current.filter((key) => key !== regionKey)
          : [...current, regionKey];
      }
      return [regionKey];
    });
    const roomId = bindingByRegion.get(regionKey)?.room_node_id;
    if (roomId) {
      onRoomClick?.(roomId);
    }
  }

  function bindRoom(roomNodeId: string): void {
    if (!selectedKey || bindingByRegion.has(selectedKey)) {
      return;
    }
    commit(layout, [
      ...bindings.filter((binding) => binding.room_node_id !== roomNodeId),
      { region_key: selectedKey, room_node_id: roomNodeId, area_ratio: 1 },
    ]);
  }

  function unbindSelected(): void {
    if (!selectedKey) {
      return;
    }
    commit(
      layout,
      bindings.filter((binding) => binding.region_key !== selectedKey),
    );
  }

  function removeSelected(): void {
    if (selectedKeys.length !== 1) {
      return;
    }
    const regionKey = selectedKeys[0];
    commit(
      pruneUnusedVertices({ ...layout, regions: layout.regions.filter((region) => region.key !== regionKey) }),
      bindings.filter((binding) => binding.region_key !== regionKey),
    );
    setSelectedKeys([]);
  }

  function mergeSelected(): void {
    try {
      const merged = mergeRegions(layout, bindings, selectedKeys, keptRoomChoice || undefined);
      commit(merged.layout, merged.bindings);
      setSelectedKeys([selectedKeys[0]]);
      setKeptRoomId('');
      setError('');
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '合并失败');
    }
  }

  function splitSelected(): void {
    if (!selectedKey || splitKeys.length !== 2) {
      setError('请先在拆分模式下点选同一区域的两个顶点');
      return;
    }
    const splitRegionKey = `r${keyNumber(layout.regions.map((region) => region.key), 'r')}`;
    try {
      const nextLayout = splitRegionByChord(layout, selectedKey, splitKeys[0], splitKeys[1], selectedKey, splitRegionKey);
      commit(nextLayout);
      setSplitKeys([]);
      setSelectedKeys([selectedKey]);
      setError('');
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '拆分失败');
    }
  }

  function pointsFor(regionKey: string): string {
    const region = layout.regions.find((item) => item.key === regionKey);
    if (!region) {
      return '';
    }
    return regionPoints(region, layout)
      .map((point) => `${point.x * CANVAS_WIDTH},${point.y * canvasHeight}`)
      .join(' ');
  }

  function regionStyle(regionKey: string): { fill: string; label: string | null } {
    const binding = bindingByRegion.get(regionKey);
    if (!binding) {
      return { fill: '#94a3b8', label: null };
    }
    const status = roomStatusMap[binding.room_node_id];
    if (!status) {
      return { fill: '#0ea5e9', label: null };
    }
    const fallback = roomStatusPresentation(status.status);
    return {
      fill: status.color ?? fallback.color,
      label: status.label ?? fallback.label,
    };
  }

  return (
    <div className="flex gap-4">
      <div className="min-w-0 flex-1">
        <div className="mb-2 flex flex-wrap items-center gap-2">
          <Button size="small" theme={mode === 'draw' ? 'solid' : 'light'} onClick={() => setMode('draw')}>绘制</Button>
          <Button size="small" theme={mode === 'pan' ? 'solid' : 'light'} onClick={() => setMode('pan')}>平移</Button>
          <Button size="small" theme={mode === 'split' ? 'solid' : 'light'} onClick={() => setMode('split')}>拆分选点</Button>
          <Button size="small" onClick={() => setZoom((value) => Math.max(0.5, value - 0.2))}>缩小</Button>
          <Button size="small" onClick={() => setZoom((value) => Math.min(4, value + 0.2))}>放大</Button>
          <Button size="small" onClick={() => { setPan({ x: 0, y: 0 }); setZoom(1); }}>复位</Button>
          {!readOnly && (
            <>
              <Button size="small" theme="solid" disabled={draftKeys.length < 3} onClick={finishRegion}>完成区域</Button>
              <Button size="small" disabled={draftKeys.length === 0} onClick={cancelDraft}>取消绘制</Button>
            </>
          )}
          <Typography.Text size="small">{Math.round(zoom * 100)}%</Typography.Text>
        </div>
        <svg
          data-testid="floor-plan-canvas"
          role="img"
          aria-label="楼层平面图"
          className="block w-full rounded border border-slate-200 bg-slate-50"
          viewBox={`0 0 ${CANVAS_WIDTH} ${canvasHeight}`}
          onClick={handleCanvasClick}
          onMouseDown={handleCanvasMouseDown}
          onMouseMove={handleCanvasMove}
          onMouseUp={() => { setDragVertexKey(null); setPanStart(null); }}
          onMouseLeave={() => { setDragVertexKey(null); setPanStart(null); }}
        >
          <defs>
            <pattern id="floor-plan-grid" width="50" height="50" patternUnits="userSpaceOnUse">
              <path d="M 50 0 L 0 0 0 50" fill="none" stroke="#cbd5e1" strokeWidth="1" />
            </pattern>
          </defs>
          <g transform={`translate(${pan.x} ${pan.y}) scale(${zoom})`}>
            {value.bg_image_url ? (
              <image href={value.bg_image_url} x="0" y="0" width={CANVAS_WIDTH} height={canvasHeight} preserveAspectRatio="none" opacity="0.9" />
            ) : (
              <>
                <rect x="0" y="0" width={CANVAS_WIDTH} height={canvasHeight} fill="#f8fafc" />
                <rect x="0" y="0" width={CANVAS_WIDTH} height={canvasHeight} fill="url(#floor-plan-grid)" />
              </>
            )}
            {layout.regions.map((region) => {
              const style = regionStyle(region.key);
              const centroid = regionCentroid(region, layout);
              return (
                <g key={region.key}>
                  <polygon
                    data-testid={`region-${region.key}`}
                    points={pointsFor(region.key)}
                    fill={style.fill}
                    fillOpacity={selectedKeys.includes(region.key) ? 0.62 : 0.38}
                    stroke={selectedKeys.includes(region.key) ? '#ef4444' : '#334155'}
                    strokeWidth={selectedKeys.includes(region.key) ? 4 : 2}
                    onClick={(event) => {
                      event.stopPropagation();
                      selectRegion(region.key, event.ctrlKey || event.metaKey);
                    }}
                  />
                  {style.label && (
                    <text
                      x={centroid.x * CANVAS_WIDTH}
                      y={centroid.y * canvasHeight}
                      textAnchor="middle"
                      fontSize="24"
                      fill="#0f172a"
                      pointerEvents="none"
                    >
                      {style.label}
                    </text>
                  )}
                </g>
              );
            })}
            {draftKeys.length > 1 && (
              <polyline
                points={draftKeys
                  .map((key) => verticesByKey.get(key))
                  .filter((vertex) => vertex !== undefined)
                  .map((vertex) => `${vertex.x * CANVAS_WIDTH},${vertex.y * canvasHeight}`)
                  .join(' ')}
                fill="none"
                stroke="#2563eb"
                strokeWidth="4"
                strokeDasharray="8 6"
              />
            )}
            {layout.vertices.map((vertex) => (
              <circle
                key={vertex.key}
                data-testid={`vertex-${vertex.key}`}
                cx={vertex.x * CANVAS_WIDTH}
                cy={vertex.y * canvasHeight}
                r={splitKeys.includes(vertex.key) ? 10 : 7}
                fill={splitKeys.includes(vertex.key) ? '#f97316' : '#ffffff'}
                stroke="#2563eb"
                strokeWidth="3"
                style={{ cursor: readOnly ? 'default' : 'pointer' }}
                onClick={(event) => handleVertexClick(event, vertex.key)}
                onMouseDown={(event) => handleVertexMouseDown(event, vertex.key)}
              />
            ))}
          </g>
        </svg>
        {error && <Typography.Text type="danger">{error}</Typography.Text>}
      </div>

      <Card className="w-80 shrink-0" title="房间绑定">
        <div className="space-y-3">
          <div>
            <Typography.Text strong>已选区域</Typography.Text>
            <div className="mt-1 flex flex-wrap gap-1">
              {selectedKeys.length === 0 ? <Typography.Text type="tertiary">点击画布区域选择</Typography.Text> : selectedKeys.map((key) => <Tag key={key}>{key}</Tag>)}
            </div>
          </div>
          {selectedBinding && (
            <div className="rounded bg-slate-50 p-2">
              <Typography.Text>已绑定房间：{rooms.find((room) => room.room_node_id === selectedBinding.room_node_id)?.name ?? selectedBinding.room_node_id}</Typography.Text>
              {!readOnly && <Button className="ml-2" size="small" type="warning" onClick={unbindSelected}>解绑</Button>}
            </div>
          )}
          {!readOnly && (
            <div className="space-y-2">
              <Typography.Text strong>本层未圈选房间</Typography.Text>
              {unboundRooms.length === 0 && <Typography.Text type="tertiary">暂无未圈选房间</Typography.Text>}
              {unboundRooms.map((room) => (
                <div key={room.room_node_id} className="flex items-center justify-between rounded border border-slate-100 px-2 py-1">
                  <span>{room.name}</span>
                  <Button size="small" disabled={!selectedKey || Boolean(selectedBinding)} onClick={() => bindRoom(room.room_node_id)}>绑定</Button>
                </div>
              ))}
              <div className="border-t border-slate-100 pt-2">
                <Typography.Text strong>合并 / 拆分</Typography.Text>
                {mergeRoomIds.length > 1 && (
                  <select
                    aria-label="选择合并后保留的房间"
                    className="mt-2 w-full rounded border border-slate-200 px-2 py-1"
                    value={keptRoomChoice}
                    onChange={(event) => setKeptRoomId(event.target.value)}
                  >
                    <option value="">选择合并后保留的房间</option>
                    {mergeRoomIds.map((roomId) => (
                      <option key={roomId} value={roomId}>{rooms.find((room) => room.room_node_id === roomId)?.name ?? roomId}</option>
                    ))}
                  </select>
                )}
                <div className="mt-2 flex flex-wrap gap-2">
                  <Button size="small" disabled={selectedKeys.length < 2 || (mergeRoomIds.length > 1 && !keptRoomChoice)} onClick={mergeSelected}>合并选中区域</Button>
                  <Button size="small" disabled={!selectedKey || splitKeys.length !== 2} onClick={splitSelected}>按两顶点拆分</Button>
                  <Button size="small" type="danger" disabled={selectedKeys.length !== 1} onClick={removeSelected}>删除图形</Button>
                </div>
                <Typography.Text size="small" type="tertiary">删除、合并、拆分只改图形和绑定，不改房间业务记录。</Typography.Text>
              </div>
            </div>
          )}
        </div>
      </Card>
    </div>
  );
}

export default FloorPlanCanvas;
