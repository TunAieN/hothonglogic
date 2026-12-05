type PreviewPolicy = { adjustment_mode?: string; adjustment_value?: number | string | null; rounding_step?: number; rounding_mode?: string };
const SCALE = 100000000n;
function decimal(value: number | string): bigint | null {
  const raw = String(value);
  if (!/^-?\d+(\.\d{1,8})?$/.test(raw)) return null;
  const [whole, fraction = ""] = raw.replace("-", "").split(".");
  return (BigInt(whole) * SCALE + BigInt(fraction.padEnd(8, "0"))) * (raw.startsWith("-") ? -1n : 1n);
}
/** Display-only decimal equivalent of ExchangeRateSyncService::suggest; never used to apply a rate. */
export function previewRate(reference: number | string | null | undefined, policy: PreviewPolicy) {
  if (reference == null || policy.adjustment_value == null || policy.adjustment_value === "") return null;
  const base = decimal(reference), adjustment = decimal(policy.adjustment_value);
  if (base == null || base <= 0n || adjustment == null || adjustment < -10000n * SCALE || adjustment > 10000n * SCALE
    || ![1, 5, 10, 50, 100].includes(policy.rounding_step ?? 0) || !["fixed", "percent"].includes(policy.adjustment_mode ?? "")
    || !["half_up", "ceil", "floor"].includes(policy.rounding_mode ?? "")) return null;
  // Four-decimal UI adjustment /100 is exact at the backend's scale 8.
  const numerator = policy.adjustment_mode === "fixed" ? (base + adjustment) * SCALE : base * (SCALE + adjustment / 100n);
  const denominator = SCALE * SCALE;
  if (numerator <= 0n) return null;
  const step = BigInt(policy.rounding_step!);
  const divisor = denominator * step;
  let units = numerator / divisor;
  const remainder = numerator % divisor;
  if ((policy.rounding_mode === "ceil" && remainder > 0n) || (policy.rounding_mode === "half_up" && remainder * 2n >= divisor)) units++;
  const rounded = units * step;
  if (rounded <= 0n || rounded >= 1000000n) return null;
  return { beforeRounding: Number(numerator) / Number(denominator), rounded: Number(rounded) };
}
