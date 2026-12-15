// Renderer observed in the real 1.0.3 Chrome exports: module-od-main-price / price-info.
// This is a reader of displayed amounts, never a currency converter.
(() => {
  const text = (value) => String(value || '').replace(/\s+/g, ' ').trim();
  const currencyFor = (value) => {
    const label = text(value);
    if (/₫|\bVND\b|đồng|^đ$/iu.test(label)) return 'VND';
    if (/\bUSD\b|US\$/.test(label)) return 'USD';
    if (/\bJPY\b|円/.test(label)) return 'JPY';
    if (/\bCNY\b|\bRMB\b|人民币|元|¥|￥/i.test(label)) return 'CNY';
    return null;
  };
  function amountFor(raw, currency) {
    const value = text(raw);
    if (!currency) return null;
    if (currency === 'VND' && /^\d{1,3}(?:\.\d{3})+$/.test(value)) return Number(value.replace(/\./g, ''));
    if (/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/.test(value)) return Number(value.replace(/,/g, ''));
    return /^\d+(?:\.\d+)?$/.test(value) ? Number(value) : null;
  }
  function conditionFor(value) {
    const label = text(value);
    const range = label.match(/^(\d+)\s*[-~～–]\s*(\d+)(?:\s|件|个|箱|包|套|双|$)/u);
    if (range) return { minimum_quantity: Number(range[1]), maximum_quantity: Number(range[2]) };
    const lower = label.match(/^(?:≥|>=|从|满|từ)\s*(\d+)(?:\s|件|个|箱|包|套|双|$)/iu)
      || label.match(/(\d+)\s*(?:件|个|箱|包|套|双)\s*(?:起批|以上)/u)
      || label.match(/(?:最小起订|起批量|tối thiểu)\s*[:：]?\s*(\d+)/iu);
    return lower ? { minimum_quantity: Number(lower[1]) } : null;
  }
  function read(documentRef) {
    const rows = [];
    for (const node of documentRef.querySelectorAll('.module-od-main-price .price-component')) {
      if (!node.getClientRects().length || node.closest('del, s, [class*="original"], [class*="old-price"], [class*="recommend"]')) continue;
      const info = node.querySelector('.price-info');
      const integer = info?.querySelector('.price-integer');
      if (!integer) continue;
      const integerText = text(integer.textContent);
      const literal = text(info.querySelector('.od-price-literal')?.textContent);
      // Chrome export: separate price-fraction spans contain '.' and '99'.
      const fractions = [...info.querySelectorAll('.price-fraction')];
      const fractionText = fractions.map((part) => text(part.textContent)).join('');
      const decimalText = fractions.length ? fractionText : literal;
      const invalidFraction = fractions.length > 0 && !/^[.,]\d{1,6}$/.test(decimalText);
      const decimal = /^[.,]\d{1,6}$/.test(decimalText) ? decimalText.slice(1) : null;
      const integerAmount = /^\d+$/.test(integerText) ? Number(integerText) : /^\d{1,3}(?:[.,]\d{3})+$/.test(integerText) ? Number(integerText.replace(/[.,]/g, '')) : null;
      const raw = decimal && integerAmount !== null ? `${integerAmount}.${decimal}` : integerText;
      const symbol = text(info.querySelector('.price-symbol')?.textContent);
      const currency = currencyFor(symbol);
      const condition = conditionFor(node.querySelector('p')?.textContent);
      const salesUnit = text(node.querySelector('p')?.textContent).match(/^(?:≥|>=|从|满|từ)?\s*\d+(?:\s*[-~～–]\s*\d+)?\s*(件|个|箱|包|套|双)/iu)?.[1] || null;
      rows.push({ currency, raw_numeric_text: /^[\d.,\s]{1,48}$/.test(raw) ? raw.replace(/\d{7,}/g, '[redacted]') : '[unrecognized_price_format]',
        currency_symbol: /^(?:[¥￥₫$元đ]|CNY|RMB|VND|USD|JPY)$/iu.test(symbol) ? symbol.slice(0, 12) : null,
        amount: invalidFraction ? null : decimal && integerAmount !== null && currency ? Number(`${integerAmount}.${decimal}`) : amountFor(raw, currency), ...(condition || {}), source: 'observed_od_price_dom', currency_verified: Boolean(currency),
        starting_from: /^起$/.test(text(node.querySelector('.price-after')?.textContent)) || (/起/.test(text(info.textContent)) && !/起批/.test(text(info.textContent))),
        sales_unit: salesUnit, eligibility: node.querySelector('.old-customer-tag, [class*="member-price"], [class*="promotion-tag"]') ? 'conditional_unverified' : 'unspecified' });
    }
    const cny = rows.filter((row) => row.currency === 'CNY' && row.amount !== null);
    const completeTiers = rows.length > 1 && cny.length === rows.length && rows.every((row) => row.minimum_quantity > 0);
    const tiers = completeTiers ? rows.map((row) => ({ minimum_quantity: row.minimum_quantity,
      ...(row.maximum_quantity != null ? { maximum_quantity: row.maximum_quantity } : {}), price_cny: row.amount, eligibility: row.eligibility })).sort((a, b) => a.minimum_quantity - b.minimum_quantity) : [];
    const symbols = [...documentRef.querySelectorAll('.price-symbol')].filter((node) => node.getClientRects().length > 0).map((node) => currencyFor(node.textContent)).filter(Boolean);
    const units = [...new Set(rows.map((row) => row.sales_unit).filter(Boolean))];
    return { sales_unit: units.length === 1 ? units[0] : null, observed_currencies: [...new Set([...symbols, ...rows.map((row) => row.currency).filter(Boolean)])], observed_prices: rows, quantity_price_tiers: tiers,
      starting_from: rows.some((row) => row.starting_from),
      price_cny: rows.length === 1 && cny.length === 1 && !rows[0].starting_from && (rows[0].minimum_quantity == null || rows[0].minimum_quantity <= 1) ? cny[0].amount : null,
      min_price_cny: cny.length ? Math.min(...cny.map((row) => row.amount)) : null,
      max_price_cny: cny.length ? Math.max(...cny.map((row) => row.amount)) : null,
      minimum_quantity: tiers[0]?.minimum_quantity ?? (rows.length === 1 ? rows[0].minimum_quantity ?? null : null),
      foreign_currency_observed: rows.some((row) => row.currency && row.currency !== 'CNY') || symbols.some((currency) => currency !== 'CNY'),
      unverified_currency_observed: rows.some((row) => !row.currency) };
  }
  globalThis.VietTrung1688RenderedPrice = Object.freeze({ read, currencyFor, amountFor, conditionFor });
})();
