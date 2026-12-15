export interface PlanVertex {
  key: string;
  x: number;
  y: number;
}

export interface PlanRegion {
  key: string;
  vertex_keys: string[];
}

export interface FloorPlanLayout {
  vertices: PlanVertex[];
  regions: PlanRegion[];
}

export interface FloorPlanBinding {
  id?: string;
  floor_plan_id?: string;
  floor_node_id?: string;
  region_key: string;
  room_node_id: string;
  area_ratio: number | null;
}

export interface FloorPlan {
  id: string | null;
  floor_node_id: string;
  bg_file_id: string | null;
  bg_image_url: string | null;
  aspect_ratio: number | null;
  version: number;
  layout: FloorPlanLayout;
  bindings: FloorPlanBinding[];
  update_time?: string | null;
}

export interface FloorPlanRevision {
  id: string;
  floor_plan_id: string;
  version: number;
  bg_file_id: string | null;
  bg_image_url: string | null;
  aspect_ratio: number | null;
  layout: FloorPlanLayout;
  bindings: Array<{
    region_key: string;
    room_node_id: string;
    area_ratio: number | null;
  }>;
  saved_by: string;
  create_time: string;
}

export interface RoomSummary {
  room_node_id: string;
  name: string;
}

export type RoomStatus = 'leased' | 'expiring' | 'vacant' | 'own';

export interface RoomStatusStyle {
  status: RoomStatus;
  label?: string;
  color?: string;
}

export interface Point {
  x: number;
  y: number;
}
