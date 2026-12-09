import { Button, Tag } from 'antd';
import { CompressOutlined, CustomerServiceOutlined, ExpandOutlined, ShoppingCartOutlined, UserOutlined } from '@ant-design/icons';
import { colors, statuses, type CaseDetail } from './api';

export function SupportCaseHeader({ value: c, expanded, onExpand, actorId }: { value?: CaseDetail; expanded: boolean; onExpand: () => void; actorId?: number }) {
  return <header className="csr-header"><span className="csr-header-icon"><CustomerServiceOutlined aria-hidden /></span><div className="csr-header-copy"><p>CHI TIẾT HỒ SƠ HỖ TRỢ · {c?.code || 'ĐANG TẢI'}</p><h2>{c?.title || 'Yêu cầu hỗ trợ'}</h2>{c && <div className="csr-header-meta"><Tag color={colors[c.status]}>{statuses[c.status]}</Tag><span><UserOutlined aria-hidden /> Khách: {c.customer?.name || 'Chưa xác định'}</span><span className="csr-header-order"><ShoppingCartOutlined aria-hidden /> Đơn: {c.order?.order_code || 'Không liên kết'}</span><span className="csr-header-owner"><CustomerServiceOutlined aria-hidden /> CSKH: {c.assignee?.name || 'Chưa tiếp nhận'}{c.assignee && c.assignee.id === actorId ? ' (Bạn)' : ''}</span></div>}</div><Button className="csr-expand" aria-label={expanded ? 'Thu gọn không gian xử lý' : 'Phóng lớn không gian xử lý'} icon={expanded ? <CompressOutlined aria-hidden /> : <ExpandOutlined aria-hidden />} onClick={onExpand} /></header>;
}
