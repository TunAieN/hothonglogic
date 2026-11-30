import type { ReactNode } from "react";
import "./admin-detail.css";

export function DetailMetric({ icon, label, value, tone = "blue", caption }: {
  icon: ReactNode;
  label: string;
  value: ReactNode;
  tone?: "blue" | "green" | "red" | "orange" | "purple";
  caption?: string;
}) {
  return <div className={`detail-metric detail-metric--${tone}`}>
    <span className="detail-metric__icon" aria-hidden="true">{icon}</span>
    <div className="detail-metric__body">
      <div className="detail-metric__label">{label}</div>
      <strong>{value}</strong>
      {caption && <small>{caption}</small>}
    </div>
  </div>;
}
