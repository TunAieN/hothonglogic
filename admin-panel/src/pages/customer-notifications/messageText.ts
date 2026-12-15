/** Validate staff-supplied text; template placeholders are never fabricated. */
export function messageTextError(value: unknown, label: 'tiêu đề' | 'nội dung'): string | undefined {
  if (typeof value !== 'string' || !value.trim()) return undefined;
  if (/<[^>]*>/su.test(value)) return `Vui lòng nhập ${label} bằng văn bản thuần, không dùng thẻ HTML.`;
  if (/\{\{.*?\}\}|\[[A-Z_]{2,}\]/su.test(value)) {
    const requirement = value.includes('{{chi_tiet}}') ? 'thay {{chi_tiet}} bằng chi tiết thực tế' : 'điền đầy đủ các biến';
    return `Vui lòng ${requirement} trong ${label} trước khi xem trước.`;
  }
  return undefined;
}
