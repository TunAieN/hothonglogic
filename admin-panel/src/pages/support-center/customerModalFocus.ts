/** Keep keyboard navigation inside a visible Customer Support dialog. */
export function trapCustomerModalTab(event: KeyboardEvent) {
  if (event.key !== 'Tab' || event.defaultPrevented) return;
  const active = document.activeElement;
  let dialog = active?.closest<HTMLElement>('.csr-shell, .csr-secondary');
  const recover = active === document.body;
  if (!dialog && recover) {
    const top = [...document.querySelectorAll<HTMLElement>('[role="dialog"]')].filter(element => element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden').at(-1);
    if (top?.matches('.csr-shell, .csr-secondary')) dialog = top;
  }
  if (!dialog) return;
  const controls = [...dialog.querySelectorAll<HTMLElement>('a[href], button, input, select, textarea, [tabindex]')].filter(element =>
    element.tabIndex >= 0 && !element.matches(':disabled, [aria-disabled="true"]') &&
    !element.closest('[hidden], [aria-hidden="true"]') && [...element.getClientRects()].some(rect => rect.width > 0 && rect.height > 0) &&
    getComputedStyle(element).visibility !== 'hidden');
  const target = recover ? (event.shiftKey ? controls.at(-1) : controls[0]) : event.shiftKey && active === controls[0] ? controls.at(-1) : !event.shiftKey && active === controls.at(-1) ? controls[0] : undefined;
  if (target) {
    event.preventDefault();
    target.focus({ preventScroll: true });
  }
}
