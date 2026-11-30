import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { Dept } from '@/api/v1/depts';
import type { DictItem, DictType } from '@/api/v1/dict';
import { failV1, okV1, requirePermission, v1Base } from './_v1';
import { flattenDepts, mockDepts, mockPosts, mockUsers, persistOrgMock } from './_v1data';
import { mockRecycleItems, removeRecycleRecord, persistRecycleMock } from './_recycleData';
import { restoreDictItemRecord, restoreDictTypeRecord } from './data';

const RECYCLE_PERMS = {
  index: 'system:recycle:index',
  write: 'system:recycle:update',
} as const;

function insertDept(nodes: Dept[], dept: Dept): void {
  const parent = dept.parent_id ? flattenDepts(nodes).find((item) => item.id === dept.parent_id) : undefined;
  if (parent) {
    parent.children.push(dept);
    parent.children.sort((a, b) => a.sort - b.sort);
    return;
  }
  nodes.push(dept);
  nodes.sort((a, b) => a.sort - b.sort);
}

function dictTypeRecordOf(type: DictType) {
  return {
    id: type.id,
    name: type.name,
    code: type.code,
    remark: type.remark,
    is_system: type.is_system,
    source: type.source,
    extension_key: type.extension_key ?? null,
  };
}

function dictItemRecordOf(item: DictItem) {
  return {
    id: item.id,
    type_id: item.type_id,
    label: item.label,
    value: item.value,
    color: item.color,
    is_default: item.is_default,
    is_system: item.is_system,
    sort: item.sort,
    status: item.status,
    used: item.used,
    create_time: item.create_time,
  };
}

export default [
  http.get(`${v1Base}/recycle-bin/items`, ({ request }) => {
    const auth = requirePermission(request, RECYCLE_PERMS.index);
    if ('response' in auth) return auth.response;
    const items = [...mockRecycleItems].sort(
      (a, b) => Date.parse(b.delete_time) - Date.parse(a.delete_time),
    );
    return okV1({ items });
  }),

  http.post(`${v1Base}/recycle-bin/items/:itemId/restore`, ({ request, params }) => {
    const auth = requirePermission(request, RECYCLE_PERMS.write);
    if ('response' in auth) return auth.response;
    const id = String(params.itemId);
    const item = mockRecycleItems.find((row) => row.id === id);
    if (!item) {
      return failV1(404, 'RECYCLE_ITEM_NOT_FOUND', '这条记录不存在，可能已经被处理');
    }

    if (item.kind === 'dept') {
      if (flattenDepts(mockDepts).some((dept) => dept.id === item.dept.id)) {
        return failV1(409, 'RECYCLE_RESTORE_CONFLICT', '原位置已经有同名记录，不能恢复');
      }
      insertDept(mockDepts, structuredClone(item.dept));
      persistOrgMock();
    } else if (item.kind === 'post') {
      if (mockPosts.some((post) => post.id === item.post.id)) {
        return failV1(409, 'RECYCLE_RESTORE_CONFLICT', '原位置已经有同名记录，不能恢复');
      }
      mockPosts.push(structuredClone(item.post));
      mockPosts.sort((a, b) => a.sort - b.sort);
      for (const user of mockUsers) {
        if (item.user_ids.includes(user.id) && user.post_id === null) {
          user.post_id = item.post.id;
          user.post_name = item.post.name;
        }
      }
      persistOrgMock();
    } else if (item.kind === 'dict_type') {
      const restored = restoreDictTypeRecord(
        dictTypeRecordOf(item.dict_type),
        item.items.map(dictItemRecordOf),
      );
      if (!restored) {
        return failV1(409, 'RECYCLE_RESTORE_CONFLICT', '原位置已经有同名记录，不能恢复');
      }
    } else {
      const restored = restoreDictItemRecord(dictItemRecordOf(item.dict_item));
      if (!restored) {
        return failV1(409, 'RECYCLE_RESTORE_CONFLICT', '原来的选项组不存在，不能恢复这一条选项');
      }
    }

    removeRecycleRecord(id);
    return okV1({});
  }),

  http.delete(`${v1Base}/recycle-bin/items/:itemId`, ({ request, params }) => {
    const auth = requirePermission(request, RECYCLE_PERMS.write);
    if ('response' in auth) return auth.response;
    const removed = removeRecycleRecord(String(params.itemId));
    if (!removed) {
      return failV1(404, 'RECYCLE_ITEM_NOT_FOUND', '这条记录不存在，可能已经被处理');
    }
    persistRecycleMock();
    return okV1({});
  }),
] satisfies HttpHandler[];
