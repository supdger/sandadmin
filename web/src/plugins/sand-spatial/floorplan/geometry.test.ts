import { describe, expect, it } from 'vitest';

import {
  mergeRegions,
  moveSharedVertex,
  polygonArea,
  regionArea,
  roomStatusPresentation,
  snapToVertex,
  splitRegionByChord,
} from './geometry';
import type { FloorPlanBinding, FloorPlanLayout } from './types';

function adjacentLayout(): FloorPlanLayout {
  return {
    vertices: [
      { key: 'v1', x: 0, y: 0 },
      { key: 'v2', x: 0.5, y: 0 },
      { key: 'v3', x: 1, y: 0 },
      { key: 'v4', x: 1, y: 1 },
      { key: 'v5', x: 0.5, y: 1 },
      { key: 'v6', x: 0, y: 1 },
    ],
    regions: [
      { key: 'r1', vertex_keys: ['v1', 'v2', 'v5', 'v6'] },
      { key: 'r2', vertex_keys: ['v2', 'v3', 'v4', 'v5'] },
    ],
  };
}

describe('floorplan geometry', () => {
  it('吸附到已有共用顶点', () => {
    const layout = adjacentLayout();
    const hit = snapToVertex({ x: 0.505, y: 0.004 }, layout.vertices, 0.01);
    expect(hit?.key).toBe('v2');
    expect(snapToVertex({ x: 0.2, y: 0.2 }, layout.vertices, 0.01)).toBeNull();
  });

  it('拖拽共用顶点后相邻区域共用同一坐标', () => {
    const moved = moveSharedVertex(adjacentLayout(), 'v2', { x: 0.45, y: 0.02 });
    const vertex = moved.vertices.find((item) => item.key === 'v2');
    expect(vertex).toMatchObject({ x: 0.45, y: 0.02 });
    expect(moved.regions[0].vertex_keys).toContain('v2');
    expect(moved.regions[1].vertex_keys).toContain('v2');
  });

  it('合并相邻区域时保留选中房间并解绑未选中房间', () => {
    const bindings: FloorPlanBinding[] = [
      { region_key: 'r1', room_node_id: '101', area_ratio: 0.5 },
      { region_key: 'r2', room_node_id: '102', area_ratio: 0.5 },
    ];
    const merged = mergeRegions(adjacentLayout(), bindings, ['r1', 'r2'], '101');

    expect(merged.layout.regions).toHaveLength(1);
    expect(merged.layout.regions[0].vertex_keys).toEqual(['v1', 'v2', 'v3', 'v4', 'v5', 'v6']);
    expect(merged.bindings).toEqual([{ region_key: 'r1', room_node_id: '101', area_ratio: 1 }]);
    expect(merged.unbound_room_node_ids).toEqual(['102']);
    expect(regionArea(merged.layout.regions[0], merged.layout)).toBeCloseTo(1);
  });

  it('两个区域绘制方向相反时也能合并共边区域', () => {
    const source = adjacentLayout();
    const reversed: FloorPlanLayout = {
      ...source,
      regions: source.regions.map((region) =>
        region.key === 'r2' ? { ...region, vertex_keys: [...region.vertex_keys].reverse() } : region,
      ),
    };
    const merged = mergeRegions(reversed, [], ['r1', 'r2']);
    expect(regionArea(merged.layout.regions[0], merged.layout)).toBeCloseTo(1);
  });

  it('没有选保留房间时拒绝合并多房间区域', () => {
    const bindings: FloorPlanBinding[] = [
      { region_key: 'r1', room_node_id: '101', area_ratio: 0.5 },
      { region_key: 'r2', room_node_id: '102', area_ratio: 0.5 },
    ];
    expect(() => mergeRegions(adjacentLayout(), bindings, ['r1', 'r2'])).toThrow('保留哪个房间');
  });

  it('按两个已有顶点拆分区域且面积相加不变', () => {
    const split = splitRegionByChord(adjacentLayout(), 'r1', 'v1', 'v5', 'r1', 'r3');
    const first = split.regions.find((region) => region.key === 'r1');
    const second = split.regions.find((region) => region.key === 'r3');
    expect(first?.vertex_keys).toEqual(['v1', 'v2', 'v5']);
    expect(second?.vertex_keys).toEqual(['v5', 'v6', 'v1']);
    expect((first ? regionArea(first, split) : 0) + (second ? regionArea(second, split) : 0)).toBeCloseTo(0.5);
  });

  it('穿过凹形缺口的拆分线会被拒绝', () => {
    const uShape: FloorPlanLayout = {
      vertices: [
        { key: 'v1', x: 0, y: 0 },
        { key: 'v2', x: 1, y: 0 },
        { key: 'v3', x: 1, y: 1 },
        { key: 'v4', x: 0.7, y: 1 },
        { key: 'v5', x: 0.7, y: 0.4 },
        { key: 'v6', x: 0.3, y: 0.4 },
        { key: 'v7', x: 0.3, y: 1 },
        { key: 'v8', x: 0, y: 1 },
      ],
      regions: [{ key: 'r1', vertex_keys: ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8'] }],
    };

    expect(() => splitRegionByChord(uShape, 'r1', 'v4', 'v7', 'r1', 'r2')).toThrow('区域内部');
  });

  it('roomStatusMap 四种状态都有固定颜色和中文标签', () => {
    expect(roomStatusPresentation('leased')).toMatchObject({ label: '在租' });
    expect(roomStatusPresentation('expiring')).toMatchObject({ label: '即将到期' });
    expect(roomStatusPresentation('vacant')).toMatchObject({ label: '空置' });
    expect(roomStatusPresentation('own')).toMatchObject({ label: '自用' });
  });

  it('比例坐标面积计算使用 0 到 1 坐标系', () => {
    expect(polygonArea([
      { x: 0, y: 0 },
      { x: 1, y: 0 },
      { x: 1, y: 1 },
      { x: 0, y: 1 },
    ])).toBeCloseTo(1);
  });
});
