import { useState } from "react";
import { Image as ImageIcon } from "lucide-react";
import styles from "./ProductThumbnail.module.css";

export default function ProductThumbnail({ src, alt = "Ảnh sản phẩm", size = "medium", eager = false, className = "" }) {
  const [failedSrc, setFailedSrc] = useState(null);
  const failed = Boolean(src && failedSrc === src);
  // Public alicdn product images return 403 with a localhost Referer (captured
  // on 2026-12-12), and 200 image/jpeg with no Referer. No proxy/auth spoofing.
  const referrerPolicy = (() => { try { return /(^|\.)alicdn\.com$/.test(new URL(src).hostname) ? 'no-referrer' : undefined; } catch { return undefined; } })();

  return <span className={`${styles.thumbnail} ${styles[size] || styles.medium} ${className}`}>
    {src && !failed
      ? <img src={src} referrerPolicy={referrerPolicy} alt={alt} loading={eager ? "eager" : "lazy"} onError={() => setFailedSrc(src)} />
      : <span className={styles.fallback} role="img" aria-label="Chưa có ảnh sản phẩm"><ImageIcon aria-hidden="true" /></span>}
  </span>;
}

