import { useGetIdentity } from '@refinedev/core';
import { Button } from 'antd';
import { SendOutlined } from '@ant-design/icons';
import type { User } from '../../shared/types';
import { hasPermission } from '../../shared/auth/permissions';

export type MessageContextHint = { kind: string; id: string };
export function ContextMessageButton({ kind, id }: MessageContextHint) {
  const { data: user } = useGetIdentity<User>();
  if (!hasPermission(user, 'customer_notifications.send')) return null;
  return <Button icon={<SendOutlined />} onClick={() => window.dispatchEvent(new CustomEvent('customer-notification:compose', { detail: { context: { kind, id } } }))}>Gửi thông báo</Button>;
}
