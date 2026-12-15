let latest = null;
let refreshTask = null;
const get = (id) => document.getElementById(id);
const statuses = { queued: 'Đang xếp hàng', running: 'Đang kiểm tra', completed: 'Đã hoàn tất lượt kiểm tra', failed: 'Lượt kiểm tra bị dừng/lỗi', timed_out: 'Lượt kiểm tra hết thời gian' };
function refresh() {
  if (refreshTask) return refreshTask;
  refreshTask = (async () => {
    latest = await chrome.runtime.sendMessage({ type: 'GET_DIAGNOSTICS' });
    if (!latest?.ok) throw new Error('Không đọc được background. Hãy Reload Extension.');
    get('build').textContent = `Extension ${latest.extension_id} · ${latest.build.version} · Build ${latest.build.build_id}. Thư mục build dự kiến: ${latest.build.expected_directory}`;
    const pending = latest.export_summary.incomplete_runs.length;
    const count = latest.records.length;
    get('active-tab').textContent = latest.active_tab?.is_1688_product ? `Tab hiện tại: offer ${latest.active_tab.offer_id} · SKU trong URL: ${latest.active_tab.selected_sku_id || 'không có trong URL'}. Giữ tab hiển thị đến khi kiểm tra kết thúc.` : 'Mở trực tiếp tab sản phẩm detail.1688.com rồi mở popup này.';
    get('summary').textContent = `${count - pending}/${count} lượt đã kết thúc. ${pending ? `Còn ${pending} lượt chưa hoàn tất; chưa được kết luận kết quả sản phẩm của các lượt này.` : 'Có thể xuất kết quả cuối.'}`;
    get('run').disabled = Boolean(pending) || !latest.active_tab?.is_1688_product;
    get('export').disabled = Boolean(pending) || !count;
    get('export-partial').hidden = !pending;
    get('records').replaceChildren();
    for (const record of [...latest.records].reverse()) {
      const article = document.createElement('article');
      const heading = document.createElement('strong');
      heading.textContent = `Offer ${record.offer_id || '?'} · ${statuses[record.run_status] || record.run_status || record.phase}`;
      const details = document.createElement('small');
      details.textContent = `SKU yêu cầu: ${record.requested_sku_id || 'không chỉ định'} · Build ${record.build?.build_id || '?'} · ${record.started_at || record.queued_at || ''}`;
      const fields = document.createElement('p');
      const terminal = ['completed', 'failed', 'timed_out'].includes(record.run_status);
      fields.textContent = terminal && record.product ? `Kết quả dữ liệu: ${record.outcome} · Ảnh: ${record.product.images.length} · SKU: ${record.product.sku_count ?? record.product.skus.length} · Giá: ${record.product.price_cny ?? 'chưa xác định'} CNY · MOQ: ${record.product.minimum_quantity ?? 'chưa xác định'}` : terminal ? `Bước dừng: ${record.phase}. Chưa có kết luận về dữ liệu sản phẩm.` : `Bước: ${record.phase}. Kết quả chưa hoàn tất.`;
      if (terminal && record.product?.data_quality) fields.textContent += ` · Giá SKU chưa xác định: ${record.product.data_quality.missing_sku_prices}. Số ảnh trên là URL thu thập, chưa phải số ảnh Customer tải thành công.`;
      if (record.image_checks?.images) fields.textContent += ` Kiểm tra ảnh công khai trên tab nguồn: ${record.image_checks.images.filter((image) => image.probe?.status === 'loaded').length} tham chiếu tải được (không thay nghiệm thu Customer).`;
      const reason = document.createElement('small');
      reason.textContent = [...(record.environment_limitations || []), ...(record.extraction?.wait?.settled === false ? ['Dữ liệu chưa ổn định khi hết thời gian chờ; chưa chứng minh trường không tồn tại'] : []), record.error_code || record.status_reason || '', record.isolated_error?.message || record.isolated_error?.code || '', ...(record.isolated_error?.source_frames || []), ...Object.entries(record.extraction?.missing_reasons || {}).map(([field, code]) => `${field}: ${code}`)].filter(Boolean).join(' · ');
      article.append(heading, details, fields, reason); get('records').append(article);
    }
  })().finally(() => { refreshTask = null; });
  return refreshTask;
}
get('run').addEventListener('click', async () => {
  get('run').disabled = true;
  try {
    const result = await chrome.runtime.sendMessage({ type: 'RUN_CURRENT_TAB' });
    get('notice').textContent = result?.ok ? 'Đã xếp lịch kiểm tra đúng tab hiện tại. Giữ tab 1688 đang hiển thị, không chuyển offer/SKU trong lúc kiểm tra. Không mở thêm tab nền.' : `Không bắt đầu được: ${result?.error?.code || 'kiểm tra Extension'}`;
    await refresh();
  } catch { get('notice').textContent = 'Mất kết nối background. Hãy Reload Extension.'; }
});
async function exportReport(allowIncomplete) {
  try {
    await refresh();
    if (!latest.export_summary.complete && !allowIncomplete) {
      get('notice').textContent = 'Chưa thể xuất kết quả cuối: còn lượt đang chạy. Chờ hoàn tất hoặc chọn nút Xuất tạm có cảnh báo.';
      return;
    }
    const report = { schema_version: 2, exported_at: new Date().toISOString(), export_mode: allowIncomplete ? 'partial_with_warning' : 'final', ...latest };
    const blob = new Blob([JSON.stringify(report, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a'); link.href = url; link.download = `viettrung-1688-diagnostics-v2-${Date.now()}.json`; link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    get('notice').textContent = latest.export_summary.complete ? 'Đã xuất các lượt đã kết thúc. Gửi JSON để phân tích dữ liệu thực tế.' : 'Đã xuất tạm: JSON đánh dấu rõ các lượt CHƯA HOÀN TẤT. Không dùng các lượt đó để kết luận sản phẩm thất bại.';
  } catch { get('notice').textContent = 'Không xuất được. Hãy Reload Extension và thử lại.'; }
}
get('export').addEventListener('click', () => void exportReport(false));
get('export-partial').addEventListener('click', () => void exportReport(true));
void refresh().catch((error) => { get('notice').textContent = error.message; });
setInterval(() => void refresh().catch(() => {}), 2000);
