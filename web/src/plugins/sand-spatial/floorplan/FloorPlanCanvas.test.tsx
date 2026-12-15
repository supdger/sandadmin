import { useState } from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import FloorPlanCanvas from './FloorPlanCanvas';
import type { FloorPlan, FloorPlanLayout } from './types';

function plan(): FloorPlan {
  return {
    id: '1',
    floor_node_id: '11',
    bg_file_id: null,
    bg_image_url: null,
    aspect_ratio: 2,
    version: 1,
    layout: {
      vertices: [
        { key: 'v1', x: 0, y: 0 },
        { key: 'v2', x: 1, y: 0 },
        { key: 'v3', x: 1, y: 1 },
        { key: 'v4', x: 0, y: 1 },
      ],
      regions: [{ key: 'r1', vertex_keys: ['v1', 'v2', 'v3', 'v4'] }],
    },
    bindings: [{ region_key: 'r1', room_node_id: '101', area_ratio: 1 }],
  };
}

function ControlledCanvas() {
  const [value, setValue] = useState(plan());
  return (
    <FloorPlanCanvas
      value={value}
      onChange={(layout, bindings) => setValue({ ...value, layout, bindings })}
    />
  );
}

function SavedCanvas() {
  const [value, setValue] = useState(plan());
  return (
    <>
      <button
        type="button"
        onClick={() => setValue((current) => ({ ...current, version: current.version + 1 }))}
      >
        模拟保存
      </button>
      <FloorPlanCanvas
        value={value}
        onChange={(layout, bindings) => setValue({ ...value, layout, bindings })}
      />
    </>
  );
}

function RestoredCanvas() {
  const [value, setValue] = useState(plan());
  const [resetKey, setResetKey] = useState(0);
  return (
    <>
      <button
        type="button"
        onClick={() => {
          setValue((current) => ({
            ...current,
            version: current.version + 1,
            layout: {
              vertices: [...current.layout.vertices, { key: 'v5', x: 0.2, y: 0.2 }],
              regions: [{ key: 'r1', vertex_keys: ['v1', 'v2', 'v3', 'v4'] }],
            },
          }));
          setResetKey((current) => current + 1);
        }}
      >
        模拟恢复
      </button>
      <FloorPlanCanvas
        key={resetKey}
        value={value}
        onChange={(layout, bindings) => setValue({ ...value, layout, bindings })}
      />
    </>
  );
}

afterEach(() => {
  vi.restoreAllMocks();
});

describe('FloorPlanCanvas', () => {
  it('按 roomStatusMap 给区域上色并显示状态标签', () => {
    render(
      <FloorPlanCanvas
        value={plan()}
        rooms={[{ room_node_id: '101', name: '101 室' }]}
        roomStatusMap={{ '101': { status: 'expiring' } }}
      />,
    );

    expect(screen.getByTestId('region-r1')).toHaveAttribute('fill', '#f59e0b');
    expect(screen.getByText('即将到期')).toBeInTheDocument();
  });

  it('点击已绑定区域时触发外部 onRoomClick 回调', () => {
    const onRoomClick = vi.fn();
    render(<FloorPlanCanvas value={plan()} onRoomClick={onRoomClick} />);

    fireEvent.click(screen.getByTestId('region-r1'));

    expect(onRoomClick).toHaveBeenCalledWith('101');
  });

  it('取消绘制会移除本次新增的草稿顶点', () => {
    vi.spyOn(SVGElement.prototype, 'getBoundingClientRect').mockReturnValue({
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: 1000,
      bottom: 500,
      width: 1000,
      height: 500,
      toJSON: () => ({}),
    } as DOMRect);
    render(<ControlledCanvas />);

    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 200, clientY: 100 });
    expect(screen.getByTestId('vertex-v5')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: '取消绘制' }));

    expect(screen.queryByTestId('vertex-v5')).not.toBeInTheDocument();
  });

  it('未完成区域的顶点只留在画布草稿里，完成时才提交布局', () => {
    vi.spyOn(SVGElement.prototype, 'getBoundingClientRect').mockReturnValue({
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: 1000,
      bottom: 500,
      width: 1000,
      height: 500,
      toJSON: () => ({}),
    } as DOMRect);
    const onChange = vi.fn();
    render(<FloorPlanCanvas value={plan()} onChange={onChange} />);

    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 200, clientY: 100 });
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 400, clientY: 100 });
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 200, clientY: 200 });
    expect(onChange).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole('button', { name: '完成区域' }));

    expect(onChange).toHaveBeenCalledTimes(1);
    const nextLayout = onChange.mock.calls[0][0] as FloorPlanLayout;
    expect(nextLayout.vertices).toHaveLength(7);
    expect(nextLayout.regions.find((region) => region.key === 'r2')?.vertex_keys).toEqual(['v5', 'v6', 'v7']);
  });

  it('保存只递增版本时保留未完成草稿，仍可取消并移除草稿顶点', () => {
    vi.spyOn(SVGElement.prototype, 'getBoundingClientRect').mockReturnValue({
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: 1000,
      bottom: 500,
      width: 1000,
      height: 500,
      toJSON: () => ({}),
    } as DOMRect);
    render(<SavedCanvas />);

    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 200, clientY: 100 });
    fireEvent.click(screen.getByRole('button', { name: '模拟保存' }));

    expect(screen.getByRole('button', { name: '取消绘制' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: '取消绘制' }));
    expect(screen.queryByTestId('vertex-v5')).not.toBeInTheDocument();
  });

  it('等距吸附时优先扩展草稿，不误触发闭合', () => {
    vi.spyOn(SVGElement.prototype, 'getBoundingClientRect').mockReturnValue({
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: 1000,
      bottom: 500,
      width: 1000,
      height: 500,
      toJSON: () => ({}),
    } as DOMRect);
    const closePlan = plan();
    closePlan.layout = {
      vertices: [
        { key: 'v1', x: 0, y: 0 },
        { key: 'v2', x: 0.02, y: 0 },
      ],
      regions: [],
    };
    closePlan.bindings = [];
    const onChange = vi.fn();
    render(<FloorPlanCanvas value={closePlan} onChange={onChange} />);

    fireEvent.click(screen.getByTestId('vertex-v1'));
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 600, clientY: 100 });
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 600, clientY: 300 });
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 10, clientY: 0 });
    fireEvent.click(screen.getByRole('button', { name: '完成区域' }));

    const nextLayout = onChange.mock.calls[0][0] as FloorPlanLayout;
    expect(nextLayout.regions[0]?.vertex_keys).toEqual(['v1', 'v3', 'v4', 'v2']);
  });

  it('草稿已引用的共享顶点被删后，完成区域仍会带回该顶点', () => {
    vi.spyOn(SVGElement.prototype, 'getBoundingClientRect').mockReturnValue({
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: 1000,
      bottom: 500,
      width: 1000,
      height: 500,
      toJSON: () => ({}),
    } as DOMRect);
    const onChange = vi.fn();
    function DeletingCanvas() {
      const [value, setValue] = useState(plan());
      return (
        <FloorPlanCanvas
          value={value}
          onChange={(layout, bindings) => {
            onChange(layout, bindings);
            setValue((current) => ({ ...current, layout, bindings }));
          }}
        />
      );
    }
    render(<DeletingCanvas />);

    fireEvent.click(screen.getByTestId('vertex-v1'));
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 200, clientY: 100 });
    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 400, clientY: 100 });
    fireEvent.click(screen.getByTestId('region-r1'));
    fireEvent.click(screen.getByRole('button', { name: '删除图形' }));
    fireEvent.click(screen.getByRole('button', { name: '完成区域' }));

    const completedLayout = onChange.mock.calls[onChange.mock.calls.length - 1][0] as FloorPlanLayout;
    const finished = completedLayout.regions.find((region) => region.vertex_keys.includes('v5'));
    expect(finished?.vertex_keys).toEqual(['v1', 'v5', 'v6']);
    expect(completedLayout.vertices.some((vertex) => vertex.key === 'v1')).toBe(true);
  });

  it('恢复时通过重置键清空草稿，取消绘制不会误删快照顶点', () => {
    vi.spyOn(SVGElement.prototype, 'getBoundingClientRect').mockReturnValue({
      x: 0,
      y: 0,
      left: 0,
      top: 0,
      right: 1000,
      bottom: 500,
      width: 1000,
      height: 500,
      toJSON: () => ({}),
    } as DOMRect);
    render(<RestoredCanvas />);

    fireEvent.click(screen.getByTestId('floor-plan-canvas'), { clientX: 200, clientY: 100 });
    expect(screen.getByTestId('vertex-v5')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: '模拟恢复' }));

    expect(screen.getByRole('button', { name: '取消绘制' })).toBeDisabled();
    expect(screen.getByTestId('vertex-v5')).toBeInTheDocument();
  });

  it('未圈选房间只提供绑定入口，不提供房间增删改表单', () => {
    render(
      <FloorPlanCanvas
        value={{ ...plan(), bindings: [] }}
        rooms={[{ room_node_id: '102', name: '102 室' }]}
      />,
    );

    expect(screen.getByText('102 室')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '绑定' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '新建房间' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '修改房间' })).not.toBeInTheDocument();
  });
});
