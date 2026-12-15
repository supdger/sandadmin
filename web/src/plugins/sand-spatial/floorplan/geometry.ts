import type {
  FloorPlanBinding,
  FloorPlanLayout,
  PlanRegion,
  PlanVertex,
  Point,
  RoomStatus,
} from './types';

export function clampUnit(value: number): number {
  return Math.min(1, Math.max(0, value));
}

export function normalizePoint(point: Point): Point {
  return { x: clampUnit(point.x), y: clampUnit(point.y) };
}

export function distance(left: Point, right: Point): number {
  return Math.hypot(left.x - right.x, left.y - right.y);
}

export function snapToVertex(
  point: Point,
  vertices: PlanVertex[],
  threshold = 0.018,
): PlanVertex | null {
  let best: PlanVertex | null = null;
  let bestDistance = threshold;
  for (const vertex of vertices) {
    const current = distance(point, vertex);
    if (current <= threshold && (best === null || current < bestDistance)) {
      best = vertex;
      bestDistance = current;
    }
  }
  return best;
}

/** 共用顶点只改顶点表；所有引用该 key 的相邻区域自然一起变形。 */
export function moveSharedVertex(
  layout: FloorPlanLayout,
  vertexKey: string,
  point: Point,
): FloorPlanLayout {
  const nextPoint = normalizePoint(point);
  return {
    ...layout,
    vertices: layout.vertices.map((vertex) =>
      vertex.key === vertexKey ? { ...vertex, ...nextPoint } : vertex,
    ),
  };
}

export function vertexMap(layout: FloorPlanLayout): Map<string, PlanVertex> {
  return new Map(layout.vertices.map((vertex) => [vertex.key, vertex]));
}

export function regionPoints(region: PlanRegion, layout: FloorPlanLayout): Point[] {
  const vertices = vertexMap(layout);
  return region.vertex_keys
    .map((key) => vertices.get(key))
    .filter((vertex): vertex is PlanVertex => vertex !== undefined)
    .map((vertex) => ({ x: vertex.x, y: vertex.y }));
}

function signedPolygonArea(points: Point[]): number {
  let sum = 0;
  for (let index = 0; index < points.length; index += 1) {
    const current = points[index];
    const next = points[(index + 1) % points.length];
    sum += current.x * next.y - next.x * current.y;
  }
  return sum / 2;
}

export function polygonArea(points: Point[]): number {
  return Math.abs(signedPolygonArea(points));
}

export function regionArea(region: PlanRegion, layout: FloorPlanLayout): number {
  return polygonArea(regionPoints(region, layout));
}

export function pruneUnusedVertices(layout: FloorPlanLayout): FloorPlanLayout {
  const usedKeys = new Set(layout.regions.flatMap((region) => region.vertex_keys));
  return {
    ...layout,
    vertices: layout.vertices.filter((vertex) => usedKeys.has(vertex.key)),
  };
}

export function regionCentroid(region: PlanRegion, layout: FloorPlanLayout): Point {
  const points = regionPoints(region, layout);
  if (points.length === 0) {
    return { x: 0.5, y: 0.5 };
  }
  return {
    x: points.reduce((sum, point) => sum + point.x, 0) / points.length,
    y: points.reduce((sum, point) => sum + point.y, 0) / points.length,
  };
}

interface DirectedEdge {
  from: string;
  to: string;
}

function undirectedEdgeKey(edge: DirectedEdge): string {
  return [edge.from, edge.to].sort().join('→');
}

function traceBoundary(edges: DirectedEdge[]): string[] {
  const remaining = [...edges];
  const first = remaining.shift();
  if (!first) {
    throw new Error('没有可合并的边界');
  }
  const start = first.from;
  const boundary = [first.from, first.to];
  let end = first.to;
  let guard = edges.length + 1;
  while (end !== start && guard > 0) {
    const index = remaining.findIndex((edge) => edge.from === end);
    if (index < 0) {
      throw new Error('合并后的边界不闭合');
    }
    const [next] = remaining.splice(index, 1);
    end = next.to;
    if (end !== start) {
      boundary.push(end);
    }
    guard -= 1;
  }
  if (end !== start || remaining.length > 0) {
    throw new Error('只能合并共边相邻的区域');
  }
  return boundary;
}

export interface MergeRegionsResult {
  layout: FloorPlanLayout;
  bindings: FloorPlanBinding[];
  unbound_room_node_ids: string[];
}

/**
 * 合并共边区域。被放弃的房间只解除图上绑定，房间业务记录不由本模块触碰。
 */
export function mergeRegions(
  layout: FloorPlanLayout,
  bindings: FloorPlanBinding[],
  regionKeys: string[],
  keepRoomNodeId?: string,
): MergeRegionsResult {
  const selectedKeys = [...new Set(regionKeys)];
  if (selectedKeys.length < 2) {
    throw new Error('至少选择两个区域才能合并');
  }
  const selected = layout.regions.filter((region) => selectedKeys.includes(region.key));
  if (selected.length !== selectedKeys.length) {
    throw new Error('合并区域不存在');
  }

  const edgeCounts = new Map<string, number>();
  const directed: DirectedEdge[] = [];
  for (const region of selected) {
    const area = signedPolygonArea(regionPoints(region, layout));
    const orderedKeys = area < 0 ? [...region.vertex_keys].reverse() : region.vertex_keys;
    for (let index = 0; index < orderedKeys.length; index += 1) {
      const edge = {
        from: orderedKeys[index],
        to: orderedKeys[(index + 1) % orderedKeys.length],
      };
      directed.push(edge);
      const key = undirectedEdgeKey(edge);
      edgeCounts.set(key, (edgeCounts.get(key) ?? 0) + 1);
    }
  }
  const outside = directed.filter((edge) => edgeCounts.get(undirectedEdgeKey(edge)) === 1);
  const boundaryKeys = traceBoundary(outside);
  const targetKey = selectedKeys[0];
  const mergedRegion: PlanRegion = { key: targetKey, vertex_keys: boundaryKeys };
  const nextLayout: FloorPlanLayout = pruneUnusedVertices({
    vertices: layout.vertices,
    regions: [
      mergedRegion,
      ...layout.regions.filter((region) => !selectedKeys.includes(region.key)),
    ],
  });

  const selectedBindings = bindings.filter((binding) => selectedKeys.includes(binding.region_key));
  const boundRoomIds = [...new Set(selectedBindings.map((binding) => binding.room_node_id))];
  if (boundRoomIds.length > 1 && !keepRoomNodeId) {
    throw new Error('请选择合并后保留哪个房间');
  }
  const keptRoomId = keepRoomNodeId ?? boundRoomIds[0];
  if (keptRoomId && !boundRoomIds.includes(keptRoomId)) {
    throw new Error('保留房间不在被合并区域内');
  }
  const mergedBinding = keptRoomId
    ? [{ region_key: targetKey, room_node_id: keptRoomId, area_ratio: regionArea(mergedRegion, nextLayout) }]
    : [];
  const unboundRoomIds = boundRoomIds.filter((roomId) => roomId !== keptRoomId);

  return {
    layout: nextLayout,
    bindings: [
      ...bindings.filter((binding) => !selectedKeys.includes(binding.region_key)),
      ...mergedBinding,
    ],
    unbound_room_node_ids: unboundRoomIds,
  };
}

const GEOMETRY_EPSILON = 0.000000001;

function crossLength(start: Point, end: Point, point: Point): number {
  return (end.x - start.x) * (point.y - start.y) - (end.y - start.y) * (point.x - start.x);
}

function pointOnSegment(point: Point, start: Point, end: Point): boolean {
  return Math.abs(crossLength(start, end, point)) <= GEOMETRY_EPSILON
    && point.x >= Math.min(start.x, end.x) - GEOMETRY_EPSILON
    && point.x <= Math.max(start.x, end.x) + GEOMETRY_EPSILON
    && point.y >= Math.min(start.y, end.y) - GEOMETRY_EPSILON
    && point.y <= Math.max(start.y, end.y) + GEOMETRY_EPSILON;
}

function pointInPolygon(point: Point, polygon: Point[]): boolean {
  let inside = false;
  for (let index = 0; index < polygon.length; index += 1) {
    const start = polygon[index];
    const end = polygon[(index + 1) % polygon.length];
    if (pointOnSegment(point, start, end)) {
      return true;
    }
    if ((start.y > point.y) !== (end.y > point.y)) {
      const crossX = start.x + ((point.y - start.y) / (end.y - start.y)) * (end.x - start.x);
      if (point.x < crossX) {
        inside = !inside;
      }
    }
  }
  return inside;
}

function segmentIntersection(start: Point, end: Point, edgeStart: Point, edgeEnd: Point): Point | null {
  const denominator = (end.x - start.x) * (edgeEnd.y - edgeStart.y) - (end.y - start.y) * (edgeEnd.x - edgeStart.x);
  if (Math.abs(denominator) <= GEOMETRY_EPSILON) {
    return null;
  }
  const first = ((edgeStart.x - start.x) * (edgeEnd.y - edgeStart.y) - (edgeStart.y - start.y) * (edgeEnd.x - edgeStart.x)) / denominator;
  const second = ((edgeStart.x - start.x) * (end.y - start.y) - (edgeStart.y - start.y) * (end.x - start.x)) / denominator;
  if (
    first < -GEOMETRY_EPSILON || first > 1 + GEOMETRY_EPSILON
    || second < -GEOMETRY_EPSILON || second > 1 + GEOMETRY_EPSILON
  ) {
    return null;
  }
  return {
    x: start.x + first * (end.x - start.x),
    y: start.y + first * (end.y - start.y),
  };
}

function segmentsCollinearlyOverlap(start: Point, end: Point, edgeStart: Point, edgeEnd: Point): boolean {
  if (Math.abs(crossLength(start, end, edgeStart)) > GEOMETRY_EPSILON || Math.abs(crossLength(start, end, edgeEnd)) > GEOMETRY_EPSILON) {
    return false;
  }
  const lengthSquared = (end.x - start.x) ** 2 + (end.y - start.y) ** 2;
  if (lengthSquared <= GEOMETRY_EPSILON) {
    return true;
  }
  const parameter = (point: Point) => ((point.x - start.x) * (end.x - start.x) + (point.y - start.y) * (end.y - start.y)) / lengthSquared;
  const first = parameter(edgeStart);
  const second = parameter(edgeEnd);
  const overlapStart = Math.max(0, Math.min(first, second));
  const overlapEnd = Math.min(1, Math.max(first, second));
  return overlapEnd - overlapStart > GEOMETRY_EPSILON;
}

function assertChordInsidePolygon(points: Point[], firstIndex: number, secondIndex: number): void {
  const start = points[firstIndex];
  const end = points[secondIndex];
  const count = points.length;
  for (let index = 0; index < count; index += 1) {
    const edgeStart = points[index];
    const edgeEnd = points[(index + 1) % count];
    if (segmentsCollinearlyOverlap(start, end, edgeStart, edgeEnd)) {
      throw new Error('拆分线必须穿过区域内部，不能贴着边墙');
    }
    const intersection = segmentIntersection(start, end, edgeStart, edgeEnd);
    if (!intersection) {
      continue;
    }
    const atStart = distance(intersection, start) <= GEOMETRY_EPSILON;
    const atEnd = distance(intersection, end) <= GEOMETRY_EPSILON;
    const startEdge = index === firstIndex || index === (firstIndex + count - 1) % count;
    const endEdge = index === secondIndex || index === (secondIndex + count - 1) % count;
    if ((!atStart && !atEnd) || (atStart && !startEdge) || (atEnd && !endEdge)) {
      throw new Error('拆分线不能穿出区域后再穿回来');
    }
  }
  const midpoint = { x: (start.x + end.x) / 2, y: (start.y + end.y) / 2 };
  if (!pointInPolygon(midpoint, points)) {
    throw new Error('拆分线必须穿过区域内部');
  }
}

/** 沿两个已有顶点之间的弦拆分区域，两条链各自至少有三个顶点。 */
export function splitRegionByChord(
  layout: FloorPlanLayout,
  regionKey: string,
  firstVertexKey: string,
  secondVertexKey: string,
  firstRegionKey: string,
  secondRegionKey: string,
): FloorPlanLayout {
  const region = layout.regions.find((item) => item.key === regionKey);
  if (!region) {
    throw new Error('要拆分的区域不存在');
  }
  const firstIndex = region.vertex_keys.indexOf(firstVertexKey);
  const secondIndex = region.vertex_keys.indexOf(secondVertexKey);
  if (firstIndex < 0 || secondIndex < 0 || firstIndex === secondIndex) {
    throw new Error('拆分顶点必须在同一区域内且不能相同');
  }
  assertChordInsidePolygon(regionPoints(region, layout), firstIndex, secondIndex);
  const chain = (start: number, end: number): string[] => {
    const keys = [region.vertex_keys[start]];
    let cursor = start;
    while (cursor !== end) {
      cursor = (cursor + 1) % region.vertex_keys.length;
      keys.push(region.vertex_keys[cursor]);
    }
    return keys;
  };
  const firstKeys = chain(firstIndex, secondIndex);
  const secondKeys = chain(secondIndex, firstIndex);
  if (firstKeys.length < 3 || secondKeys.length < 3) {
    throw new Error('拆分线不能把顶点留在只有一边的区域里');
  }
  if (firstRegionKey === secondRegionKey) {
    throw new Error('拆分后的区域编号不能相同');
  }
  const regions = layout.regions.flatMap((item) => {
    if (item.key !== regionKey) {
      return [item];
    }
    return [
      { key: firstRegionKey, vertex_keys: firstKeys },
      { key: secondRegionKey, vertex_keys: secondKeys },
    ];
  });
  return { ...layout, regions };
}

export function roomStatusPresentation(status: RoomStatus): { color: string; label: string } {
  switch (status) {
    case 'leased':
      return { color: '#3b82f6', label: '在租' };
    case 'expiring':
      return { color: '#f59e0b', label: '即将到期' };
    case 'own':
      return { color: '#8b5cf6', label: '自用' };
    case 'vacant':
    default:
      return { color: '#22c55e', label: '空置' };
  }
}
