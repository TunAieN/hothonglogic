export type TaxInput = {
  customs_value: string | null;
  duty_rate: string | null;
  vat_rate: string | null;
  unsupported: boolean;
  note: string | null;
};

export const emptyTax: TaxInput = {
  customs_value: null, duty_rate: null, vat_rate: null, unsupported: false, note: null,
};
export type Amounts = { value: bigint; duty: bigint; vat: bigint; total: bigint };
const denominator = 1000000n;
const moneyPattern = /^\d{1,15}$/;
const ratePattern = /^\d{1,4}(\.\d{1,4})?$/;

export function invalidTax(input: TaxInput): boolean {
  return (input.customs_value !== null && !moneyPattern.test(input.customs_value))
    || [input.duty_rate, input.vat_rate].some(rate => rate !== null && !ratePattern.test(rate));
}

function tax(base: bigint, rate: string): bigint {
  const [units, fraction = ""] = rate.split(".");
  const scaled = BigInt(units + fraction.padEnd(4, "0"));
  return (base * scaled + denominator / 2n) / denominator;
}

export function preview(input: TaxInput): Amounts | null {
  if (input.unsupported || invalidTax(input) || input.customs_value === null || input.duty_rate === null || input.vat_rate === null) return null;
  const value = BigInt(input.customs_value);
  const duty = tax(value, input.duty_rate);
  const vat = tax(value + duty, input.vat_rate);
  return { value, duty, vat, total: duty + vat };
}

export function sumTax(values: (Amounts | null)[]): (Amounts & { complete: number }) | null {
  const included = values.filter((value): value is Amounts => value !== null);
  if (!included.length) return null;
  return included.reduce<Amounts & { complete: number }>((sum, value) => ({
    value: sum.value + value.value, duty: sum.duty + value.duty,
    vat: sum.vat + value.vat, total: sum.total + value.total, complete: sum.complete + 1,
  }), { value: 0n, duty: 0n, vat: 0n, total: 0n, complete: 0 });
}

export function vnd(value?: bigint | string | null): string {
  return value == null ? "—" : `${BigInt(value).toLocaleString("vi-VN")} ₫`;
}
