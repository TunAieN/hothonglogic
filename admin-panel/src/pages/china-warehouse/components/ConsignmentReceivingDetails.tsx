import { useEffect, useState } from "react";
import { Alert, Button, Modal, Space, Typography } from "antd";
import { Link } from "react-router";
import { consignmentProductImage } from "../../consignments/api";
import type { ExpectedProduct } from "../types";

type Props = {
  orderId: string;
  orderCode?: string | null;
  customerCode?: string | null;
  products: ExpectedProduct[];
};

export function ConsignmentReceivingDetails({ orderId, orderCode, customerCode, products }: Props) {
  const [photo, setPhoto] = useState<string>();
  const [error, setError] = useState<string>();
  const [item, setItem] = useState<ExpectedProduct>();

  useEffect(() => {
    if (!item) return;
    let active = true;
    let url: string | undefined;
    consignmentProductImage(Number(orderId), Number(item.id)).then(result => {
      if (active) {
        url = result;
        setPhoto(result);
      } else URL.revokeObjectURL(result);
    }).catch(reason => { if (active) setError(reason.message); });
    return () => {
      active = false;
      if (url) URL.revokeObjectURL(url);
    };
  }, [orderId, item]);

  return <Space orientation="vertical" size="small" style={{ display: "flex" }}>
    <div>Đơn ký gửi <Link to={`/orders/show/${orderId}`}>{orderCode || orderId}</Link>
      {customerCode && <> · Mã khách hàng {customerCode}</>}
    </div>
    {products.map(product => <div key={product.id}>
      <Typography.Text strong>{product.name} · SL dự kiến {product.quantity}</Typography.Text>
      {product.has_image && <Button type="link" size="small" onClick={() => {
        setError(undefined);
        setPhoto(undefined);
        setItem(product);
      }}>Xem ảnh</Button>}
      <div>{[product.sku && `SKU ${product.sku}`, product.color, product.size, product.category].filter(Boolean).join(" · ")}</div>
      {!!product.services?.length && <div>Dịch vụ đã đăng ký · {product.services.join(", ")}</div>}
    </div>)}
    <Modal open={!!item} title={item?.name} footer={null} onCancel={() => { setItem(undefined); setPhoto(undefined); }}>
      {error ? <Alert type="error" title={error} /> : photo
        ? <img src={photo} alt={item?.name} style={{ display: "block", maxWidth: "100%", margin: "auto" }} />
        : <Typography.Text>Đang tải ảnh…</Typography.Text>}
    </Modal>
  </Space>;
}
