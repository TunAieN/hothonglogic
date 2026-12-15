import type { ReactNode } from 'react';
import { Modal } from 'antd';
import { TruckOutlined } from '@ant-design/icons';
import '../tracking-manager-modal.css';

export function OrderTrackingModalFrame({ orderCode, open, onClose, footer, children }: {
  orderCode?: string;
  open: boolean;
  onClose: () => void;
  footer: ReactNode;
  children: ReactNode;
}) {
  return <Modal open={open} onCancel={onClose} width={1200} destroyOnHidden={false} centered
    title={null} className="tracking-manager-modal" footer={footer}>
    <header className="tracking-manager-modal__header">
      <span className="tracking-manager-modal__header-icon"><TruckOutlined /></span>
      <h2 title={orderCode}>Quản lý mã vận đơn - Đơn hàng {orderCode ?? '-'}</h2>
    </header>
    <div className="tracking-manager-modal__body">{children}</div>
  </Modal>;
}
