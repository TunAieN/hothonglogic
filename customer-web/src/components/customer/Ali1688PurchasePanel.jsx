import { useCallback, useEffect, useId, useRef, useState } from "react";
import { createPortal } from "react-dom";
import {
  Bookmark,
  Check,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Copy,
  ExternalLink,
  FileText,
  Image as ImageIcon,
  Info,
  Layers3,
  LoaderCircle,
  LockKeyhole,
  Maximize2,
  Package,
  Pencil,
  Plus,
  ShoppingCart,
  Store,
  X,
} from "lucide-react";
import ProductThumbnail from "./ProductThumbnail.jsx";
import { skuMatchesSelection } from "../../services/skuSelection.js";
import {
  cnyUnits,
  formatCny,
  quote1688,
  wholesaleCartPayloads,
  skuDisplayLabel,
  salesUnitLabel,
} from "../../services/ali1688Wholesale.js";
import { getPublicPricing } from "../../api/publicPricing.js";
import s from "./Ali1688PurchasePanel.module.css";

const REFERENCE_PRICE =
  "Giá có thể thay đổi theo số lượng, phân loại và điều kiện nhà bán. Nhân viên sẽ xác nhận trước khi mua.";
const priceLabel = (row) =>
  row?.priceStatus === "manual"
    ? "Giá nhập tay"
    : row?.units != null
      ? "Giá tham khảo"
      : "Cần báo giá";
const tierRange = (tier, tiers) => {
  const index = tiers.indexOf(tier);
  const upper =
    tier.maximum_quantity ??
    (tiers[index + 1]?.minimum_quantity > tier.minimum_quantity
      ? tiers[index + 1].minimum_quantity - 1
      : null);
  return upper != null
    ? `${tier.minimum_quantity}–${upper}`
    : `Từ ${tier.minimum_quantity}`;
};

function InfoTip({ label = "Thông tin giá", children }) {
  const id = useId();
  return (
    <span className={s.infoTip}>
      <button
        type="button"
        aria-label={label}
        aria-describedby={id}
        title={typeof children === "string" ? children : undefined}
      >
        <Info size={14} />
      </button>
      <span id={id} role="tooltip">
        {children}
      </span>
    </span>
  );
}

function ImageViewer({ src, images, name, onClose }) {
  const [current, setCurrent] = useState(src);
  const closeButton = useRef(null);
  const dialog = useRef(null);
  const collection = [
    ...new Set(
      (images.includes(src) ? images : [src, ...images]).filter(Boolean),
    ),
  ];
  const index = Math.max(0, collection.indexOf(current));
  const navigate = (step) =>
    setCurrent(
      collection[(index + step + collection.length) % collection.length],
    );
  useEffect(() => {
    const previousFocus = document.activeElement;
    const overflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    closeButton.current?.focus();
    return () => {
      document.body.style.overflow = overflow;
      previousFocus?.focus?.();
    };
  }, []);
  return createPortal(
    <div
      className={s.viewerBackdrop}
      onClick={(event) => {
        if (event.target === event.currentTarget) onClose();
      }}
    >
      <div
        ref={dialog}
        className={s.viewer}
        role="dialog"
        aria-modal="true"
        aria-label="Xem ảnh sản phẩm"
        onKeyDown={(event) => {
          if (event.key === "Escape") onClose();
          if (event.key === "ArrowLeft" && collection.length > 1) navigate(-1);
          if (event.key === "ArrowRight" && collection.length > 1) navigate(1);
          if (event.key === "Tab") {
            const buttons = [
              ...dialog.current.querySelectorAll("button:not(:disabled)"),
            ];
            const first = buttons[0],
              last = buttons[buttons.length - 1];
            if (event.shiftKey && document.activeElement === first) {
              event.preventDefault();
              last?.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
              event.preventDefault();
              first?.focus();
            }
          }
        }}
      >
        <header>
          <span>
            {name || "Ảnh sản phẩm"}{" "}
            <small>
              {index + 1}/{collection.length}
            </small>
          </span>
          <button
            ref={closeButton}
            type="button"
            aria-label="Đóng ảnh lớn"
            onClick={onClose}
          >
            <X size={22} />
          </button>
        </header>
        <div className={s.viewerImage}>
          {collection.length > 1 && (
            <button
              type="button"
              aria-label="Ảnh trước"
              onClick={() => navigate(-1)}
            >
              <ChevronLeft />
            </button>
          )}
          <img
            referrerPolicy="no-referrer"
            src={current}
            alt={name || "Ảnh sản phẩm"}
          />
          {collection.length > 1 && (
            <button
              type="button"
              aria-label="Ảnh tiếp theo"
              onClick={() => navigate(1)}
            >
              <ChevronRight />
            </button>
          )}
        </div>
      </div>
    </div>,
    document.body,
  );
}

export default function Ali1688PurchasePanel({
  product,
  cart,
  routes,
  onFieldChange,
}) {
  const extensionLocked = product.metadataSource === "extension";
  const [drafts, setDrafts] = useState({});
  const [manualRows, setManualRows] = useState([]);
  const [filters, setFilters] = useState({});
  const [preview, setPreview] = useState("");
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [priceEditors, setPriceEditors] = useState({});
  const [activeTab, setActiveTab] = useState("info");
  const [editTitle, setEditTitle] = useState(false);
  const [zoomImage, setZoomImage] = useState(null);
  const [copyStatus, setCopyStatus] = useState("");
  const [action, setAction] = useState("");
  const [exchangeRate, setExchangeRate] = useState(null);
  const adding = useRef(false);
  const noteId = useId();
  const tabId = useId();
  const closeViewer = useCallback(() => setZoomImage(null), []);

  // Read the existing approved pricing catalogue. Never use rates from the demo.
  useEffect(() => {
    let controller;
    const loadRate = () => {
      controller?.abort();
      controller = new AbortController();
      const signal = controller.signal;
      getPublicPricing(signal)
        .then((data) => {
          if (signal.aborted) return;
          const rate = data?.exchange_rate;
          setExchangeRate(
            !data?.demo &&
              Number(rate?.rate) > 0 &&
              Number.isFinite(Number(rate.rate)) &&
              cnyUnits(rate.rate) != null
              ? rate
              : null,
          );
        })
        .catch(() => {
          if (!signal.aborted) setExchangeRate(null);
        });
    };
    loadRate();
    const interval = window.setInterval(loadRate, 60000);
    window.addEventListener("focus", loadRate);
    return () => {
      controller?.abort();
      window.clearInterval(interval);
      window.removeEventListener("focus", loadRate);
    };
  }, []);

  const sourceUrl = new URL(product.product_link);
  const supplierHref = (() => {
    try {
      const url = new URL(product.shop_source?.shop_url || product.seller_url);
      return ["http:", "https:"].includes(url.protocol) &&
        (url.hostname === "1688.com" || url.hostname.endsWith(".1688.com"))
        ? url.href
        : null;
    } catch {
      return null;
    }
  })();
  const offerId =
    sourceUrl.pathname.match(/\/offer\/(\d+)/)?.[1] || "Chưa xác định";
  const requestedSku =
    product.requested_sku_id ||
    sourceUrl.searchParams.get("eSkuId") ||
    sourceUrl.searchParams.get("hotSaleSkuId") ||
    sourceUrl.searchParams.get("skuId");
  const skus = product.skus || [];
  const simple =
    product.sku_extraction_complete && !product.has_variants && !skus.length;
  const fallbackRows =
    !skus.length ||
    drafts.unresolved?.quantity > 0 ||
    drafts.unresolved?.label ||
    drafts.unresolved?.manualPrice
      ? [
          {
            key: "unresolved",
            label: simple ? "Sản phẩm không có biến thể (đã xác minh)" : "",
            manual: !simple,
          },
        ]
      : [];
  const candidates = [
    ...skus.map((sku) => ({
      key: sku.sku_id,
      sku,
      label: skuDisplayLabel(sku),
    })),
    ...fallbackRows,
    ...manualRows,
  ];
  const rows = candidates.map((row) => ({
    ...row,
    quantity: 0,
    manualPrice: "",
    ...drafts[row.key],
  }));
  const quote = quote1688(product, rows);
  const visibleRows = rows.filter(
    (row) => !row.sku || skuMatchesSelection(row.sku, filters),
  );
  const pricedSkuCount = skus.filter((sku) => sku.price_cny != null).length;
  const activeFilterCount = Object.values(filters).filter(Boolean).length;
  useEffect(() => {
    if (!extensionLocked) return;
    console.debug("[viettrung-1688-checkpoint]", {
      stage: "wholesale_table",
      sku_count: skus.length,
      priced_skus: pricedSkuCount,
      visible_rows: visibleRows.length,
      active_filter_count: activeFilterCount,
      selected_quantity: quote.totalQuantity,
    });
  }, [
    extensionLocked,
    skus.length,
    pricedSkuCount,
    visibleRows.length,
    activeFilterCount,
    quote.totalQuantity,
  ]);
  const tiers = product.quantity_price_tiers || [];
  // Only a verified quote may visually mark an applicable tier. Provisional rows
  // retain their per-row estimate without making the offer-wide card look confirmed.
  const appliedTiers = [
    ...new Set(
      quote.rows
        .filter((row) => row.priceStatus === "verified" && row.tier)
        .map((row) =>
          tiers.find(
            (tier) =>
              tier.minimum_quantity === row.tier.minimum_quantity &&
              tier.maximum_quantity === row.tier.maximum_quantity &&
              cnyUnits(tier.price_cny) === cnyUnits(row.tier.price_cny),
          ),
        )
        .filter(Boolean),
    ),
  ];
  const unit = salesUnitLabel(product.sales_unit);
  const gallery = product.images || [];
  const details = product.detail_images || [];
  const heroImage = preview || product.product_image || gallery[0];
  const conditions = [
    ...new Set(quote.rows.map((row) => row.explanation).filter(Boolean)),
  ];
  const hasConditionalPrice = tiers.some((tier) =>
    ["conditional_unverified", "account", "promotion"].includes(
      tier.eligibility,
    ),
  );
  const converted =
    quote.total != null && exchangeRate
      ? (quote.total * cnyUnits(exchangeRate.rate) + 500000000000n) /
        1000000000000n
      : null;
  const missing = [
    !product.product_name && "tên sản phẩm",
    !product.sku_extraction_complete && "phân loại",
    !gallery.length && "gallery",
  ].filter(Boolean);
  const ready =
    !action && product.metadataStatus !== "loading" && quote.rows.length > 0;

  const change = (row, patch) => {
    setMessage("");
    setError("");
    setDrafts((current) => ({
      ...current,
      [row.key]: { ...current[row.key], ...patch },
    }));
  };
  const changeQuantity = (row, value) => {
    const limit = Math.min(
      100000,
      row.sku?.stock == null ? 100000 : Number(row.sku.stock),
    );
    change(row, {
      quantity: Math.max(0, Math.min(limit, Number.parseInt(value, 10) || 0)),
    });
    if (row.sku?.image) setPreview(row.sku.image);
  };
  const commit = async (kind) => {
    if (adding.current) return;
    adding.current = true;
    setAction(kind);
    setError("");
    setMessage("");
    try {
      if (quote.rows.some((row) => row.manual && !row.label?.trim()))
        throw new Error("Nhập mô tả phân loại thủ công cho từng dòng đã chọn.");
      if (
        quote.rows.some(
          (row) =>
            row.sku && !skuDisplayLabel(row.sku) && !row.labelOverride?.trim(),
        )
      )
        throw new Error(
          "Chưa lấy được tên quy cách của SKU đã chọn. Hãy bổ sung tên hoặc kiểm tra lại nguồn.",
        );
      const payloads = wholesaleCartPayloads(product, quote);
      if (kind === "draft") {
        await cart.saveDraft(payloads, "", product.product_name);
        setMessage(`Đã lưu bản nháp gồm ${payloads.length} dòng phân loại.`);
      } else {
        await cart.addManyItems(payloads);
        setDrafts({});
        setManualRows([]);
        setMessage(`Đã thêm ${payloads.length} dòng vào giỏ hàng hiện tại.`);
      }
    } catch (reason) {
      setError(reason.message);
    } finally {
      adding.current = false;
      setAction("");
    }
  };
  const copyOffer = async () => {
    try {
      await navigator.clipboard.writeText(offerId);
      setCopyStatus("Đã sao chép mã offer");
    } catch {
      setCopyStatus(`Mã offer: ${offerId}`);
    }
  };
  const tabs = [
    { key: "info", label: "Thông tin sản phẩm", icon: Info },
    {
      key: "images",
      label: `Hình ảnh mô tả (${details.length})`,
      icon: ImageIcon,
    },
    { key: "specs", label: "Thông số", icon: Layers3 },
  ];
  const title = product.product_name || "Sản phẩm mua sỉ từ 1688";

  return (
    <div
      className={s.layout}
      data-testid="ali1688-purchase-panel"
      onErrorCapture={(event) => {
        if (!extensionLocked || event.target.tagName !== "IMG") return;
        try {
          const asset = new URL(event.target.currentSrc || event.target.src);
          console.debug("[viettrung-1688-checkpoint]", {
            stage: "customer_image_load",
            outcome: "failed",
            source_host: /(^|\.)alicdn\.com$/.test(asset.hostname)
              ? asset.hostname
              : "other",
            has_query: Boolean(asset.search),
            http_status: "not_available_from_image_event",
          });
        } catch {
          /* Never log arbitrary URLs or error messages. */
        }
      }}
    >
      <div className={s.main}>
        <section
          className={`${s.card} ${s.overview}`}
          aria-label="Thông tin sản phẩm 1688"
        >
          <div className={s.product}>
            <div className={s.visual}>
              <div className={s.gallery} aria-label="Gallery sản phẩm">
                {gallery.map((src, index) => (
                  <button
                    type="button"
                    key={src}
                    className={heroImage === src ? s.activeThumb : ""}
                    aria-pressed={heroImage === src}
                    onClick={() => setPreview(src)}
                    aria-label={`Ảnh gallery ${index + 1}`}
                  >
                    <ProductThumbnail src={src} size="small" alt="" />
                  </button>
                ))}
              </div>
              <button
                type="button"
                className={s.hero}
                disabled={!heroImage}
                aria-label="Xem ảnh sản phẩm lớn"
                onClick={() => setZoomImage(heroImage)}
              >
                <ProductThumbnail
                  size="large"
                  eager
                  src={heroImage}
                  alt={title}
                />
                <span className={s.zoomIcon}>
                  <Maximize2 size={17} />
                </span>
              </button>
            </div>
            <div className={s.productInfo}>
              <div className={s.productTopline}>
                <span className={s.badge}>1688 · Mua sỉ</span>
                <span className={s.sourceStatus}>
                  {product.metadataStatus === "loading"
                    ? "Đang lấy dữ liệu…"
                    : product.metadataSource === "extension"
                      ? "Dữ liệu Extension"
                      : "Thông tin tham khảo"}
                </span>
              </div>
              <h2>{title}</h2>
              <div className={s.meta}>
                <p>
                  <Store size={16} />
                  <span>
                    Nhà cung cấp:{" "}
                    <strong>{product.seller || "Chưa có thông tin"}</strong>
                  </span>
                  {supplierHref && (
                    <a
                      href={supplierHref}
                      target="_blank"
                      rel="noreferrer"
                      aria-label="Xem nhà cung cấp"
                    >
                      <ExternalLink size={13} />
                    </a>
                  )}
                </p>
                <p>
                  <Package size={16} />
                  <span>
                    Mã offer: <strong>{offerId}</strong>
                  </span>
                  <button
                    type="button"
                    className={s.iconButton}
                    aria-label="Sao chép mã offer"
                    onClick={copyOffer}
                  >
                    <Copy size={13} />
                  </button>
                  {product.sales_unit && (
                    <span className={s.unit}>Đơn vị: {unit}</span>
                  )}
                </p>
                <a
                  className={s.sourceLink}
                  href={product.product_link}
                  target="_blank"
                  rel="noreferrer"
                >
                  Xem trên 1688 <ExternalLink size={13} />
                </a>
              </div>
              {copyStatus && (
                <span className={s.srOnly} role="status">
                  {copyStatus}
                </span>
              )}
              <div className={s.facts}>
                {skus.length > 0 && <span>{skus.length} phân loại</span>}
                {product.minimum_quantity != null && (
                  <span>
                    MOQ: {product.minimum_quantity} {unit}
                  </span>
                )}
                {gallery.length > 0 && (
                  <span>{gallery.length} ảnh gallery</span>
                )}
              </div>
              <div
                className={s.tabs}
                role="tablist"
                aria-label="Thông tin chi tiết sản phẩm"
              >
                {tabs.map(({ key, label, icon: Icon }) => (
                  <button
                    key={key}
                    id={`${tabId}-${key}`}
                    type="button"
                    role="tab"
                    aria-selected={activeTab === key}
                    aria-controls={`${tabId}-panel`}
                    onClick={() => setActiveTab(key)}
                  >
                    <Icon size={15} />
                    {label}
                  </button>
                ))}
              </div>
            </div>
          </div>
          <div
            id={`${tabId}-panel`}
            role="tabpanel"
            aria-labelledby={`${tabId}-${activeTab}`}
            className={activeTab === "info" ? s.infoPanel : s.tabPanel}
          >
            {activeTab === "info" && (
              <>
                <span className={missing.length ? s.pending : s.loaded}>
                  {missing.length
                    ? `Cần bổ sung ${missing.join(", ")}`
                    : "Đã nhận thông tin sản phẩm"}
                </span>
                <button
                  className={s.textButton}
                  type="button"
                  disabled={extensionLocked}
                  onClick={() => setEditTitle((value) => !value)}
                >
                  <Pencil size={12} />
                  {editTitle ? "Thu gọn" : "Sửa tên sản phẩm"}
                </button>
                {editTitle && (
                  <label className={s.titleEditor}>
                    Tên sản phẩm *
                    <input
                      readOnly={extensionLocked}
                      value={product.product_name}
                      onChange={(event) => onFieldChange("product_name", event)}
                    />
                  </label>
                )}
              </>
            )}
            {activeTab === "images" &&
              (details.length ? (
                <div className={s.detailImages}>
                  {details.map((src, index) => (
                    <button
                      type="button"
                      key={`${src}-${index}`}
                      onClick={() => setZoomImage(src)}
                      aria-label={`Phóng lớn ảnh mô tả ${index + 1}`}
                    >
                      <img
                        referrerPolicy="no-referrer"
                        src={src}
                        loading="lazy"
                        decoding="async"
                        alt={`Ảnh mô tả sản phẩm ${index + 1}`}
                      />
                    </button>
                  ))}
                </div>
              ) : (
                <p className={s.empty}>
                  Chưa có ảnh mô tả từ nguồn. Gallery và ảnh phân loại vẫn được
                  giữ riêng.
                </p>
              ))}
            {activeTab === "specs" &&
              ((product.product_attributes || []).length ? (
                <dl className={s.specifications}>
                  {product.product_attributes.map((attr, index) => (
                    <div key={`${attr.name}-${index}`}>
                      <dt>{attr.name}</dt>
                      <dd>{attr.value}</dd>
                    </div>
                  ))}
                </dl>
              ) : (
                <p className={s.empty}>
                  Chưa có thông số mô tả từ nguồn. Quy cách từng SKU được giữ
                  trong bảng phân loại.
                </p>
              ))}
          </div>
        </section>

        <section
          className={`${s.card} ${s.sectionCard}`}
          aria-labelledby={`${tabId}-prices`}
        >
          <header className={s.sectionHead}>
            <h2 id={`${tabId}-prices`}>
              <Layers3 size={20} />
              Giá sỉ theo số lượng
            </h2>
            <span className={s.reference}>
              Giá tham khảo <InfoTip>{REFERENCE_PRICE}</InfoTip>
            </span>
          </header>
          <div className={s.tiers}>
            {tiers.map((tier, index) => (
              <div
                key={`${tier.minimum_quantity}-${index}`}
                className={`${s.tier} ${appliedTiers.includes(tier) ? s.activeTier : ""}`}
                aria-label={`${tierRange(tier, tiers)} ${unit}${appliedTiers.includes(tier) ? ", đang áp dụng" : ""}`}
              >
                {appliedTiers.includes(tier) && (
                  <CheckCircle2 className={s.tierCheck} size={18} />
                )}
                <span>
                  {tierRange(tier, tiers)} {unit}
                </span>
                <strong>
                  {formatCny(cnyUnits(tier.price_cny))}
                  <small>/{unit}</small>
                </strong>
              </div>
            ))}
          </div>
          {!tiers.length && (
            <p className={s.fixedPrice}>
              {product.base_price_cny != null
                ? `Giá nguồn: ${formatCny(cnyUnits(product.base_price_cny))}`
                : product.min_price_cny != null
                  ? `Giá nguồn từ ${formatCny(cnyUnits(product.min_price_cny))}; chưa phải giá riêng từng SKU.`
                  : "Giá thể hiện theo từng phân loại bên dưới."}
            </p>
          )}
        </section>

        <section
          className={`${s.card} ${s.sectionCard}`}
          aria-labelledby={`${tabId}-skus`}
        >
          <header className={s.sectionHead}>
            <h2 id={`${tabId}-skus`}>
              <Package size={20} />
              Chọn phân loại & số lượng đặt mua
            </h2>
            <span className={s.reference}>
              {skus.length ? `${skus.length} lựa chọn` : "Bổ sung thông tin"}
            </span>
          </header>
          {(product.attribute_groups || []).map((group) => (
            <fieldset
              className={s.filters}
              aria-label={group.name}
              key={group.group_id}
            >
              <legend>
                {group.name} <span>({group.values.length} lựa chọn)</span>
              </legend>
              <div>
                <button
                  type="button"
                  aria-pressed={!filters[group.group_id]}
                  onClick={() =>
                    setFilters((value) => ({ ...value, [group.group_id]: "" }))
                  }
                >
                  Tất cả
                </button>
                {group.values.map((value) => (
                  <button
                    type="button"
                    key={value.value_id}
                    aria-pressed={filters[group.group_id] === value.value_id}
                    onClick={() =>
                      setFilters((current) => ({
                        ...current,
                        [group.group_id]: value.value_id,
                      }))
                    }
                  >
                    {value.image && (
                      <img
                        referrerPolicy="no-referrer"
                        src={value.image}
                        alt=""
                        loading="lazy"
                      />
                    )}
                    {value.label}
                  </button>
                ))}
              </div>
            </fieldset>
          ))}
          <div
            className={s.tableScroll}
            tabIndex={0}
            role="region"
            aria-label="Bảng phân loại đặt mua"
          >
            <table className={s.table}>
              <thead>
                <tr>
                  <th>Phân loại</th>
                  <th>Đơn giá (CNY)</th>
                  <th>Tồn kho</th>
                  <th>Số lượng</th>
                  <th>Thành tiền (CNY)</th>
                </tr>
              </thead>
              <tbody>
                {visibleRows.map((row) => {
                  const priced =
                    quote.rows.find((entry) => entry.key === row.key) ||
                    quote1688(product, [{ ...row, quantity: 1 }]).rows[0];
                  const priceLocked =
                    extensionLocked && (row.sku || !row.manual);
                  const manualEditing =
                    !priceLocked &&
                    (priceEditors[row.key] || row.manualPrice !== "");
                  const rowImage =
                    row.sku?.image ||
                    gallery[0] ||
                    product.product_image ||
                    null;
                  return (
                    <tr
                      key={row.key}
                      className={
                        row.quantity > 0
                          ? s.selectedRow
                          : row.sku?.sku_id === requestedSku
                            ? s.requestedRow
                            : ""
                      }
                    >
                      <td>
                        <div className={s.skuCell}>
                          <button
                            type="button"
                            className={s.imageButton}
                            aria-label={`Xem ảnh SKU ${row.sku?.sku_id || row.key}`}
                            title={
                              row.sku?.image
                                ? "Ảnh riêng SKU từ nguồn"
                                : "Ảnh đại diện cùng sản phẩm, không phải ảnh riêng SKU"
                            }
                            data-image-source={
                              row.sku?.image ? "sku" : "offer_fallback"
                            }
                            onClick={() => {
                              if (rowImage) setPreview(rowImage);
                            }}
                          >
                            <ProductThumbnail
                              src={rowImage}
                              alt=""
                              size="small"
                            />
                          </button>
                          <div className={s.skuName}>
                            {row.manual ? (
                              <input
                                aria-label={`Phân loại thủ công ${row.key}`}
                                placeholder="Nhập quy cách"
                                value={row.label}
                                onChange={(event) =>
                                  change(row, { label: event.target.value })
                                }
                              />
                            ) : row.label ? (
                              <strong title={row.label}>{row.label}</strong>
                            ) : (
                              <input
                                aria-label={`Tên phân loại ${row.key}`}
                                placeholder="Bổ sung tên quy cách"
                                value={row.labelOverride || ""}
                                onChange={(event) =>
                                  change(row, {
                                    labelOverride: event.target.value,
                                  })
                                }
                              />
                            )}
                            <small title={row.sku?.sku_id}>
                              {row.sku?.sku_id
                                ? `SKU: ${row.sku.sku_id}`
                                : "Phân loại bổ sung thủ công"}
                            </small>
                            {!row.sku?.image && rowImage && (
                              <small>Ảnh đại diện sản phẩm</small>
                            )}
                            {(row.sku?.attributes?.length || 0) +
                              (row.sku?.specifications?.length || 0) >
                              0 && (
                              <InfoTip label={`Thông số SKU ${row.key}`}>
                                {[
                                  ...(row.sku?.attributes || []).map(
                                    (attr) => `${attr.name}: ${attr.value}`,
                                  ),
                                  ...(row.sku?.specifications || []).map(
                                    (spec) => `${spec.name}: ${spec.value}`,
                                  ),
                                ].join(" · ")}
                              </InfoTip>
                            )}
                          </div>
                        </div>
                      </td>
                      <td>
                        <div className={s.priceCell}>
                          <strong>
                            {priced?.units == null
                              ? "Chưa xác định"
                              : formatCny(priced.units)}
                          </strong>
                          <div>
                            {priced?.units != null && (
                              <span
                                className={
                                  priced?.priceStatus === "manual"
                                    ? s.manualBadge
                                    : s.priceBadge
                                }
                              >
                                {priceLabel(priced)}
                              </span>
                            )}
                            <InfoTip label={`Điều kiện giá SKU ${row.key}`}>
                              {priced?.priceStatus === "manual"
                                ? "Giá khách nhập tay, nhân viên cần xác nhận."
                                : priced?.units == null
                                  ? priceLocked
                                    ? "Nguồn chưa cung cấp giá cho SKU này. Giá chưa xác định."
                                    : "Chưa có giá đủ căn cứ cho dòng này. Có thể bổ sung giá thủ công."
                                  : REFERENCE_PRICE}
                            </InfoTip>
                            <button
                              type="button"
                              disabled={Boolean(priceLocked)}
                              title={
                                priceLocked
                                  ? "Giá được lấy từ Extension"
                                  : undefined
                              }
                              className={s.editPrice}
                              aria-label={`Bổ sung giá thủ công ${row.key}`}
                              onClick={() =>
                                setPriceEditors((value) => ({
                                  ...value,
                                  [row.key]: !value[row.key],
                                }))
                              }
                            >
                              {priceLocked ? (
                                <LockKeyhole size={11} />
                              ) : (
                                <Pencil size={11} />
                              )}
                            </button>
                            {priceLocked && (
                              <small>Giá được lấy từ Extension</small>
                            )}
                          </div>
                          {manualEditing && (
                            <label className={s.manualPrice}>
                              Giá nhập tay
                              <input
                                aria-label={`Giá nhập tay ${row.sku?.sku_id || row.key}`}
                                type="number"
                                min="0"
                                step="0.01"
                                value={row.manualPrice}
                                onChange={(event) =>
                                  change(row, {
                                    manualPrice: event.target.value,
                                  })
                                }
                                placeholder="CNY"
                              />
                            </label>
                          )}
                        </div>
                      </td>
                      <td className={s.stock}>
                        {row.sku?.availability === false ? (
                          <span className={s.soldOut}>Hết hàng</span>
                        ) : row.sku?.stock != null ? (
                          Number(row.sku.stock).toLocaleString("vi-VN")
                        ) : (
                          "—"
                        )}
                      </td>
                      <td>
                        <div className={s.quantity}>
                          <button
                            type="button"
                            aria-label={`Giảm ${row.key}`}
                            disabled={!row.quantity}
                            onClick={() =>
                              changeQuantity(row, row.quantity - 1)
                            }
                          >
                            −
                          </button>
                          <input
                            aria-label={`Số lượng ${row.sku?.sku_id || row.key}`}
                            type="number"
                            min="0"
                            max={row.sku?.stock ?? 100000}
                            disabled={row.sku?.availability === false}
                            value={row.quantity}
                            onChange={(event) =>
                              changeQuantity(row, event.target.value)
                            }
                          />
                          <button
                            type="button"
                            aria-label={`Tăng ${row.key}`}
                            disabled={
                              row.sku?.availability === false ||
                              (row.sku?.stock != null &&
                                row.quantity >= row.sku.stock)
                            }
                            onClick={() =>
                              changeQuantity(row, row.quantity + 1)
                            }
                          >
                            +
                          </button>
                        </div>
                      </td>
                      <td className={s.lineTotal}>
                        {row.quantity > 0 ? (
                          priced?.subtotal == null ? (
                            "Chưa xác định"
                          ) : (
                            formatCny(priced.subtotal)
                          )
                        ) : (
                          <span>—</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
                {!visibleRows.length && (
                  <tr>
                    <td colSpan={5} className={s.empty}>
                      Không có tổ hợp SKU phù hợp bộ lọc.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
          <div className={s.tableFooter}>
            <span>
              {quote.rows.length} dòng đã chọn · {quote.totalQuantity} {unit}
            </span>
            <button
              type="button"
              className={s.textButton}
              onClick={() =>
                setManualRows((value) => [
                  ...value,
                  {
                    key: `manual-${crypto.randomUUID()}`,
                    label: "",
                    manual: true,
                  },
                ])
              }
            >
              <Plus size={13} />
              Thêm phân loại thủ công
            </button>
          </div>
          <div className={s.notes}>
            <label htmlFor={noteId}>
              <FileText size={16} />
              Ghi chú cho sản phẩm <span>(tùy chọn)</span>
            </label>
            <textarea
              id={noteId}
              value={product.note}
              onChange={(event) => onFieldChange("note", event)}
              placeholder="Ví dụ: đóng gói riêng từng màu, kiểm tra hàng trước khi gửi…"
            />
          </div>
          <details className={s.conditionDetails}>
            <summary>
              <Info size={14} />
              Chi tiết điều kiện giá
            </summary>
            <div>
              <p>{REFERENCE_PRICE}</p>
              {conditions.map((condition) => (
                <p key={condition}>{condition}</p>
              ))}
              {!quote.policyVerified && tiers.length > 0 && (
                <p>
                  Chưa xác minh chính sách cộng gộp SKU. Phép tạm tính sử dụng
                  số lượng riêng của từng dòng.
                </p>
              )}
              {hasConditionalPrice && (
                <p>
                  Có giá ưu đãi theo điều kiện tài khoản/khuyến mãi chưa xác
                  minh.
                </p>
              )}
              {product.extracted_at && (
                <p>
                  Dữ liệu nguồn:{" "}
                  {new Date(product.extracted_at).toLocaleString("vi-VN")}.
                </p>
              )}
            </div>
          </details>
          {product.service_options?.length > 0 && (
            <details className={s.conditionDetails}>
              <summary>Tùy chọn bổ sung từ nguồn</summary>
              <div>
                {product.service_options.map((option, index) => (
                  <p key={index}>
                    {option.name || option.label}
                    {option.values?.length
                      ? `: ${option.values.join(" / ")}`
                      : ""}{" "}
                    · Chưa được chọn, cần nhân viên xác nhận.
                  </p>
                ))}
              </div>
            </details>
          )}
        </section>
      </div>

      <aside className={`${s.card} ${s.summary}`}>
        <h2>
          <ShoppingCart size={23} />
          Tổng kết đặt mua sỉ
        </h2>
        <dl>
          <div>
            <dt>Số dòng SKU đã chọn</dt>
            <dd>{quote.rows.length}</dd>
          </div>
          <div>
            <dt>Tổng số lượng</dt>
            <dd>
              {quote.totalQuantity} {unit}
            </dd>
          </div>
          <div>
            <dt>Bậc giá áp dụng</dt>
            <dd>
              {appliedTiers.length === 1 ? (
                <span className={s.tierBadge}>
                  {tierRange(appliedTiers[0], tiers)} {unit}
                </span>
              ) : appliedTiers.length > 1 ? (
                "Theo từng SKU"
              ) : (
                "Giá tham khảo"
              )}
            </dd>
          </div>
          {product.minimum_quantity != null && (
            <div>
              <dt>Đặt tối thiểu</dt>
              <dd>
                {product.minimum_quantity} {unit}
              </dd>
            </div>
          )}
        </dl>
        <div className={s.total}>
          <span>Tổng tiền hàng tham khảo</span>
          <strong aria-live="polite">
            {!quote.rows.length
              ? "Chưa chọn SKU"
              : quote.total == null
                ? "Chưa xác định"
                : formatCny(quote.total)}
          </strong>
        </div>
        {converted != null && (
          <div className={s.conversion}>
            <span>
              Quy đổi tham khảo ·{" "}
              {Number(exchangeRate.rate).toLocaleString("vi-VN")} VND/CNY{" "}
              <InfoTip label="Thông tin tỷ giá">
                Tỷ giá từ bảng giá hiện hành của Việt Trung.
                {exchangeRate.reference_stale
                  ? " Nguồn tham chiếu chưa cập nhật; đang dùng tỷ giá Việt Trung đã duyệt."
                  : ""}
              </InfoTip>
            </span>
            <strong>≈ {converted.toLocaleString("vi-VN")} VND</strong>
          </div>
        )}
        {quote.unknownPrices > 0 && (
          <p className={s.pendingPrice}>
            {quote.unknownPrices} dòng cần báo giá.
          </p>
        )}
        {(error || cart.storageError || quote.error) && (
          <p className={s.error} role="alert">
            {error || cart.storageError || quote.error}
          </p>
        )}
        <div className={s.actions}>
          <button
            type="button"
            className={s.primary}
            aria-label="Thêm vào giỏ hàng"
            aria-busy={action === "cart"}
            disabled={!ready}
            onClick={() => commit("cart")}
          >
            {action === "cart" ? (
              <LoaderCircle className={s.spin} size={18} />
            ) : (
              <ShoppingCart size={18} />
            )}
            {action === "cart"
              ? "Đang thêm…"
              : `Thêm vào giỏ hàng${quote.totalQuantity ? ` (${quote.totalQuantity})` : ""}`}
          </button>
          <button
            type="button"
            className={s.secondary}
            aria-busy={action === "draft"}
            disabled={!ready || !cart.saveDraft}
            onClick={() => commit("draft")}
          >
            {action === "draft" ? (
              <LoaderCircle className={s.spin} size={17} />
            ) : (
              <Bookmark size={17} />
            )}
            {action === "draft" ? "Đang lưu…" : "Lưu vào bản nháp"}
          </button>
        </div>
        {message && (
          <p role="status" className={s.success}>
            <Check size={15} />
            {message}
          </p>
        )}
        <div className={s.summaryNote}>
          <Info size={16} />
          <p>
            Giá tham khảo tại thời điểm lấy dữ liệu. Nhân viên xác nhận giá và
            tồn kho trước khi mua.
          </p>
        </div>
        <a className={s.cartLink} href={routes.cart}>
          Giỏ hàng hiện tại: {cart.items.length} dòng <ChevronRight size={14} />
        </a>
      </aside>
      {zoomImage && (
        <ImageViewer
          src={zoomImage}
          images={activeTab === "images" ? details : gallery}
          name={title}
          onClose={closeViewer}
        />
      )}
    </div>
  );
}
