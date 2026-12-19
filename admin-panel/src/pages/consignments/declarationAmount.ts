export function formatDeclarationAmount(amount: string, currency: string): string {
  const [whole, fraction = ''] = amount.split('.');
  const decimals = fraction.replace(/0+$/, '').padEnd(currency === 'CNY' || currency === 'USD' ? 2 : 0, '0');
  return `${BigInt(whole).toLocaleString('vi-VN')}${decimals ? ',' + decimals : ''} ${currency === 'VND' ? 'đ' : currency}`;
}

export function declarationLineAmount(amount?: string | null, currency?: string | null, quantity = 1): string {
  if (amount == null || !currency || quantity < 1) return 'Chưa khai giá trị';
  const [whole, fraction = ''] = amount.split('.');
  const scale = 10_000n;
  const units = BigInt(whole) * scale + BigInt(fraction.padEnd(4, '0'));
  const count = BigInt(quantity);
  const rounded = (units + count / 2n) / count;
  return formatDeclarationAmount(`${rounded / scale}.${String(rounded % scale).padStart(4, '0')}`, currency);
}
