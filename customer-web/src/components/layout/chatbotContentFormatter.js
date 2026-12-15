// Presentation only. Keep the original message for copying; never generate facts or steps.
export function displayText(value) {
  if (value == null) return '';
  if (typeof value !== 'object') return String(value);
  return 'Chi tiết này chưa có định dạng hiển thị. Vui lòng mở trang liên quan hoặc liên hệ nhân viên.';
}

export function formatMessageBlocks(value) {
  const text = displayText(value).replace(/\r\n?/g, '\n');
  const lines = text.split('\n');
  const blocks = [];
  let paragraph = [];
  const pushParagraph = () => {
    if (!paragraph.length) return;
    const content = paragraph.join('\n');
    // Sentence boundaries improve dense legacy prose without inventing a summary.
    const parts = content.length > 280 ? content.split(/(?<=[.!?;])\s+(?=\p{Lu})/u) : [content];
    for (const part of parts) {
      const note = part.match(/^(Lưu ý|Ghi chú|Ví dụ|Cảnh báo|Quan trọng|Note|Warning):\s*(.*)$/iu);
      const section = !note && part.length > 90 && part.match(/^(\p{L}[^:\n.!?]{2,44}):\s+(.+)$/u);
      if (section) blocks.push({ type: 'heading', text: section[1] }, { type: 'paragraph', text: section[2] });
      else blocks.push(note ? { type: /cảnh báo|quan trọng|warning/iu.test(note[1]) ? 'warning' : 'note', title: note[1], text: note[2] } : { type: 'paragraph', text: part });
    }
    paragraph = [];
  };
  lines.forEach((line, index) => {
    const trimmed = line.trim();
    if (!trimmed) { pushParagraph(); return; }
    const tableCells = row => row.trim().replace(/^\||\|$/g, '').split('|').map(cell => cell.trim());
    const separator = row => /^\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)+\|?$/.test(row.trim());
    if (separator(line) && index > 0 && blocks.at(-1)?.type === 'table') return;
    if (trimmed.includes('|') && separator(lines[index + 1] || '')) {
      pushParagraph(); blocks.push({ type: 'table', headers: tableCells(line), rows: [] }); return;
    }
    if (trimmed.includes('|') && blocks.at(-1)?.type === 'table' && lines[index - 1]?.trim()) {
      blocks.at(-1).rows.push(tableCells(line)); return;
    }
    const heading = trimmed.match(/^#{1,4}\s+(.+?)\s*#*$/);
    const note = trimmed.match(/^(Lưu ý|Ghi chú|Ví dụ|Cảnh báo|Quan trọng|Note|Warning):\s*(.*)$/iu);
    const item = trimmed.match(/^(?:([-•*])\s+|(\d{1,3})[.)]\s+)(.+)$/);
    const firstTitle = index === 0 && /\p{L}/u.test(trimmed) && lines.slice(1).some(l => l.trim()) && trimmed.length <= 85 && !/[.!?]$/.test(trimmed) && !item && !note;
    if (heading || firstTitle) { pushParagraph(); blocks.push({ type: 'heading', text: heading ? heading[1] : trimmed.replace(/:$/, '') }); return; }
    if (note) { pushParagraph(); blocks.push({ type: /cảnh báo|quan trọng|warning/iu.test(note[1]) ? 'warning' : 'note', title: note[1], text: note[2] }); return; }
    if (item) {
      pushParagraph();
      const type = item[2] ? 'ordered' : 'bullet';
      const last = blocks.at(-1);
      const number = Number(item[2]);
      if (last?.type === type && (type !== 'ordered' || number === last.start + last.items.length)) last.items.push(item[3]);
      else blocks.push({ type, ...(type === 'ordered' ? { start: number } : {}), items: [item[3]] });
      return;
    }
    paragraph.push(line);
  });
  pushParagraph();
  return blocks;
}

export function messageCopyText(message = {}) {
  const pieces = [displayText(message.text)];
  for (const card of Array.isArray(message.cards) ? message.cards : []) {
    if (!card || typeof card !== 'object') continue;
    pieces.push(displayText(card.title));
    if (card.fields && typeof card.fields === 'object' && !Array.isArray(card.fields)) {
      pieces.push(...Object.entries(card.fields).map(([label, value]) => `${label}: ${displayText(value)}`));
    } else pieces.push(displayText(card.fields));
    if (typeof card.url === 'string') pieces.push(card.url);
  }
  for (const source of Array.isArray(message.sources) ? message.sources : []) {
    if (source && typeof source.url === 'string') pieces.push(`${displayText(source.title)}: ${source.url}`);
  }
  return pieces.filter(Boolean).join('\n\n');
}
