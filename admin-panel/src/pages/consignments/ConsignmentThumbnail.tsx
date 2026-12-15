import { useEffect, useRef, useState } from 'react';
import { ShoppingOutlined } from '@ant-design/icons';
import { consignmentProductImage } from './api';

export function ConsignmentThumbnail({ orderId, itemId, className }: {
  orderId: number;
  itemId: number;
  className: string;
}) {
  const element = useRef<HTMLSpanElement>(null);
  const [photo, setPhoto] = useState<string>();

  useEffect(() => {
    const target = element.current;
    if (!target) return;
    let active = true;
    let url: string | undefined;
    const load = () => void consignmentProductImage(orderId, itemId).then(result => {
      if (active) { url = result; setPhoto(result); }
      else URL.revokeObjectURL(result);
    }).catch(() => undefined);
    const observer = typeof IntersectionObserver !== 'undefined' ? new IntersectionObserver(entries => {
      if (entries.some(entry => entry.isIntersecting)) {
        observer?.disconnect();
        load();
      }
    }) : undefined;
    if (observer) observer.observe(target);
    else load();
    return () => {
      active = false;
      observer?.disconnect();
      if (url) URL.revokeObjectURL(url);
    };
  }, [orderId, itemId]);

  return <span className={className} ref={element}>{photo
    ? <img src={photo} alt="" style={{ width: '100%', height: '100%', objectFit: 'cover' }} />
    : <ShoppingOutlined />}</span>;
}
