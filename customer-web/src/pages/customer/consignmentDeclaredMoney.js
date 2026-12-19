export const cnyInput = /^\d{1,11}(?:\.\d{1,4})?$/;
export const vndInput = /^\d{1,13}$/;

export function vndDigits(raw) {
  const input = raw.trim();
  if (/^\d*$/.test(input)) return input;
  if (/^\d{1,3}([., ])\d{3}(?:\1\d{3})*$/.test(input)) return input.replace(/[., ]/g, '');
  return null;
}
export function vndTextInput(event, previous = '') {
  const { data, inputType } = event.nativeEvent;
  const value = event.target.value;
  if (inputType === 'insertText' && data && !/^\d+$/.test(data)) return previous;
  if (/^(insertText|delete)/.test(inputType || '') && /^[\d.]*$/.test(value)) return value.replace(/\./g, '');
  return vndDigits(value) ?? value;
}
export function groupVnd(raw) {
  return /^\d+$/.test(raw) ? raw.replace(/\B(?=(\d{3})+(?!\d))/g, '.') : raw;
}
export function declarationAmount(amount, currency) {
  if (amount == null) return 'Chưa khai';
  const [whole, fraction = ''] = String(amount).split('.');
  const decimals = fraction.replace(/0+$/, '');
  return groupVnd(whole) + (decimals ? ',' + decimals : '') + (currency === 'VND' ? ' đ' : ' ' + currency);
}
export function lineTotal(amount, quantity, currency) {
  if (!(currency === 'VND' ? vndInput : cnyInput).test(amount) || !/^\d{1,6}$/.test(String(quantity))) return null;
  const [whole, fraction = ''] = amount.split('.');
  const scaled = BigInt(whole + fraction) * BigInt(quantity);
  if (!fraction) return scaled.toString();
  const digits = scaled.toString().padStart(fraction.length + 1, '0');
  return digits.slice(0, -fraction.length) + '.' + digits.slice(-fraction.length);
}
