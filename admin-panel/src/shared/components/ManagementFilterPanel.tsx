import { useId, useState, type CSSProperties, type ReactNode } from "react";
import { DownOutlined, FilterOutlined, UpOutlined } from "@ant-design/icons";
import { Card, type CardProps } from "antd";
import "./management-filter-panel.css";

export function ManagementFilterPanel({ children, activeFilterCount, style, cardProps }: {
  children: ReactNode;
  activeFilterCount: number;
  style?: CSSProperties;
  cardProps?: Pick<CardProps, "size" | "className" | "styles">;
}) {
  const [expanded, setExpanded] = useState(false);
  const contentId = useId();

  return <section className="management-filter-panel" style={style}>
    <button type="button" className="management-filter-panel__toggle" aria-expanded={expanded}
      aria-controls={contentId} onClick={() => setExpanded((current) => !current)}>
      <span className="management-filter-panel__title"><FilterOutlined aria-hidden /> Bộ lọc tìm kiếm</span>
      <span className="management-filter-panel__action">
        {activeFilterCount > 0 && <span className="management-filter-panel__badge">Đang lọc: {activeFilterCount}</span>}
        <span className="management-filter-panel__label">{expanded ? "Thu gọn" : "Mở bộ lọc"}</span>
        {expanded ? <UpOutlined aria-hidden /> : <DownOutlined aria-hidden />}
      </span>
    </button>
    <div id={contentId} className="management-filter-panel__content" hidden={!expanded}>
      <Card {...cardProps}>{children}</Card>
    </div>
  </section>;
}
