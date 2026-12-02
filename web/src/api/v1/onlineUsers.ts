import { adminGet } from '@/lib/adminClient';
import type { Id } from './types';

export type OnlineDeviceType = 'computer' | 'phone' | 'tablet';

export interface OnlineUser {
  id: Id;
  user_id: Id;
  nickname: string;
  location: string;
  device_type: OnlineDeviceType;
  create_time: string;
}

export interface OnlineUserList {
  items: OnlineUser[];
}

export function listOnlineUsers(): Promise<OnlineUserList> {
  return adminGet<OnlineUserList>('/online-users');
}
