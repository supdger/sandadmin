/** Semi DatePicker 回调值归一化成 YYYY-MM-DD；无法解析返回 undefined。 */
export function toDateOnly(value: unknown): string | undefined {
  if (value == null || value === '') return undefined;
  if (value instanceof Date) {
    if (Number.isNaN(value.getTime())) return undefined;
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${value.getFullYear()}-${pad(value.getMonth() + 1)}-${pad(value.getDate())}`;
  }
  const match = String(value).match(/^(\d{4}-\d{2}-\d{2})/);
  return match?.[1];
}

/** 选中的本地日期开始时刻，输出带时区的 ISO；后端按绝对时间过滤。 */
export function toDayStartIso(value: unknown): string | undefined {
  const date = toDateOnly(value);
  if (!date) return undefined;
  return new Date(`${date}T00:00:00`).toISOString();
}

/** 选中的本地日期结束时刻，输出带时区的 ISO。 */
export function toDayEndIso(value: unknown): string | undefined {
  const date = toDateOnly(value);
  if (!date) return undefined;
  return new Date(`${date}T23:59:59.999`).toISOString();
}
