// Deliberate public allowlist. Do not import drafts, internal docs or legacy tracking guidance.
import { services } from '../src/data/services.js';
import { serviceProcess } from '../src/data/servicePage.js';
import { guides } from '../src/data/helpContent.js';
import { createHash } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { readFileSync } from 'node:fs';
import { verifiedChatGuidance, verifiedMarketSources, verifiedChatSummaries } from './verified-chat-guidance.mjs';
import { staffPurchaseGuidance } from './staff-purchase-knowledge.mjs';
const documents = [];
const add = (id, title, content, source, category, file) => documents.push({
  document_id: id, title, category, content, source,
  source_version: createHash('sha256').update(content).digest('hex'),
  source_file: file, visibility: 'public', publication_status: 'published',
  effective_from: '2026-12-08T00:00:00+07:00', effective_to: null,
  last_verified_at: '2026-12-12', content_hash: createHash('sha256').update(content).digest('hex'),
});
add('services-overview', 'Dịch vụ VietTrung Order', services.map(s => `${s.title}: ${s.description}`).join('\n'), '/dich-vu', 'dịch vụ nhập hàng mua hộ ký gửi vận chuyển', 'customer-web/src/data/services.js');
documents.at(-1).topic = 'services';
for (const s of services) {
  add(`service-${s.id}`, s.title, `${s.description} ${s.benefits.join('. ')}.`, `/dich-vu#service-${s.id}`, 'dịch vụ', 'customer-web/src/data/services.js');
  documents.at(-1).topic = {ordering:'purchase','china-warehouse':'warehouse',payments:'payments',shipping:'delivery'}[s.id];
}
add('ordering-process', 'Quy trình đặt hàng', serviceProcess.map((s, i) => `${i + 1}. ${s.title}: ${s.description}`).join('\n'), '/dich-vu', 'mua hộ quy trình đặt hàng', 'customer-web/src/data/servicePage.js');
documents.at(-1).topic = 'purchase';
// The legacy extension article omits the current 1688 web intake and is intentionally excluded.
for (const guide of guides.filter(g => ['purchase-request'].includes(g.id) && g.status === 'published')) {
  add(guide.id, guide.title, guide.steps.filter(s => s.status === 'published').map(s => `${s.title}: ${s.description}`).join('\n'), `/huong-dan/${guide.slug}`, guide.category, 'customer-web/src/data/helpContent.js');
  documents.at(-1).topic = 'purchase';
}
add('supported-web-sources', 'Nguồn hàng hỗ trợ trên Customer Web', 'Form tạo yêu cầu mua hộ trên Customer Web hỗ trợ link Taobao, Tmall và 1688. Khách kiểm tra sản phẩm, thuộc tính và số lượng trước khi gửi. Phạm vi gửi yêu cầu trên website khác với khả năng thu thập sản phẩm của tiện ích trình duyệt. Chưa có căn cứ công bố hỗ trợ mọi nguồn hàng khác.', '/tai-khoan/tao-don', 'nguồn hàng website 1688 Taobao Tmall mua hộ', 'customer-web/src/pages/customer/RealPurchasePages.jsx; logistics-backend/app/Http/Controllers/CustomerPurchaseController.php:submitPurchaseRequest platform validation');
documents.at(-1).topic = 'purchase';
const target = fileURLToPath(new URL('../../logistics-backend/resources/ai/', import.meta.url));
for (const [topic, title, url, content, file] of [...verifiedChatGuidance, ...staffPurchaseGuidance]) {
  add(`guide-${topic}`, title, content, url, `${topic} hướng dẫn thao tác khách hàng`, file);
  documents.at(-1).topic = topic;
  if (topic === 'purchase' || staffPurchaseGuidance.some(row => row[0] === topic)) documents.at(-1).last_verified_at = '2026-12-13';
  if (verifiedChatSummaries[topic]) { documents.at(-1).summary = verifiedChatSummaries[topic]; documents.at(-1).summary_hash = createHash('sha256').update(verifiedChatSummaries[topic]).digest('hex'); }
  if (topic === 'purchase') documents.at(-1).verified_external_sources = verifiedMarketSources;
}
add('cost-components', 'Các khoản chi phí mua hộ và ký gửi', 'Chi phí mua hộ gồm tiền hàng, phí mua hộ, vận chuyển nội địa Trung Quốc, vận chuyển Trung Quốc – Việt Nam, giao hàng tại Việt Nam và dịch vụ bổ sung nếu có. Ký gửi là khách tự mua, VietTrung tiếp nhận và vận chuyển. Đặt cọc là khoản thanh toán trước được đối trừ, không cộng thêm vào tổng chi phí. Tỷ giá, biểu phí mua hộ, cước và điều kiện thanh toán phải lấy từ công cụ hiện hành, không dùng số liệu tài chính trong tài liệu tĩnh.', '/bang-gia', 'chi phí phí bên mình tính phí mua hộ ký gửi đặt cọc', 'logistics-backend/app/Services/Shipping/CustomerPricingQuote.php; logistics-backend/app/Services/Fees/PurchaseFeeService.php; logistics-backend/app/Services/Orders/OrderPricingService.php');
documents.at(-1).topic = 'pricing';
const contacts = JSON.parse(readFileSync(new URL('../../config/support-channels.json', import.meta.url), 'utf8'));
add('official-contacts', 'Liên hệ nhân viên qua Zalo và Telegram', `Mở VietTrung Support hoặc Liên hệ nhân viên. Zalo chính thức: ${contacts.zalo}. Telegram chính thức: ${contacts.telegram}. Hai nút mở tab mới an toàn; thiết bị có thể chuyển sang ứng dụng theo hỗ trợ của hệ điều hành. Không thay bằng bản nháp Support Center khi khách muốn nhắn trực tiếp.`, '/#ho-tro', 'liên hệ zalo telegram nhân viên hỗ trợ', 'config/support-channels.json; customer-web/src/config/supportChannels.js');
documents.at(-1).topic = 'contacts';
for (const doc of documents) doc.passages = doc.content.split(/(?<=[.!?])\s+(?=\p{Lu})/u).map((text, index) => ({ id: index, text }));
mkdirSync(target, { recursive: true });
writeFileSync(`${target}/knowledge.json`, `${JSON.stringify(documents, null, 2)}\n`);
console.log(`Indexed ${documents.length} public knowledge chunks. No internal or draft documents imported.`);
