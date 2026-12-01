// Display-only adapters. Legacy note URLs must never establish shop identity.
export function safeExternalUrl(value) {
  try {
    const url = new URL(value);
    return ['https:', 'http:'].includes(url.protocol) && !url.username && !url.password && !url.port ? url.href : null;
  } catch { return null; }
}

export function shopLink(value) {
  const safe = safeExternalUrl(value);
  if (!safe) return null;
  const url = new URL(safe);
  const host = url.hostname.toLowerCase();
  const taobao = host.match(/^shop(\d+)\.(?:taobao\.com|world\.taobao\.com|tmall\.com)$/);
  const vendor = host.match(/^([a-z0-9-]+)\.1688\.com$/);
  const reserved = ['detail', 'www', 'm', 's', 'login', 'passport', 'work', 'trade', 'member', 'offer', 'open', 'buyer', 'seller'];
  if (taobao) return { url: `https://shop${taobao[1]}.taobao.com/`, id: taobao[1], platform: 'taobao' };
  if (vendor && !reserved.includes(vendor[1])) return { url: `https://${host}/`, id: `url:${host}`, platform: '1688' };
  return null;
}

export function splitLegacyShopNote(note) {
  let shop = null;
  const lines = String(note || '').split(/\r?\n/).flatMap((line) => {
    const match = line.match(/^\s*Shop URL nguồn:\s*(https?:\/\/\S+)(.*)$/i);
    const candidate = match && shopLink(match[1]);
    if (!candidate) return [line];
    shop ??= candidate;
    return match[2].trim() ? [match[2].trim()] : [];
  });
  return { shop, note: lines.join('\n').trim() };
}

const displayName = (value) => typeof value === 'string' && !/https?:\/\//i.test(value) ? value.trim() : '';
const platformFromProduct = (value) => {
  const safe = safeExternalUrl(value);
  const host = safe ? new URL(safe).hostname : '';
  if (host === 'tmall.com' || host.endsWith('.tmall.com')) return 'Tmall';
  if (host === 'taobao.com' || host.endsWith('.taobao.com')) return 'Taobao';
  if (host === '1688.com' || host.endsWith('.1688.com')) return '1688';
  return null;
};

export function productPresentation(item) {
  const legacy = splitLegacyShopNote(item.note);
  const source = item.shop_source;
  const platform = platformFromProduct(item.product_link) || (source?.platform === '1688' ? '1688' : ['taobao', 'tmall'].includes(source?.platform) ? 'Taobao' : null);
  const identityPlatform = platform === '1688' ? '1688' : platform ? 'taobao' : null;
  const conflict = source?.verification_status === 'conflict'
    || Boolean(source?.shop_id && item.shop_id && String(source.shop_id) !== String(item.shop_id))
    || Boolean(source?.platform && identityPlatform && (source.platform === 'tmall' ? 'taobao' : source.platform) !== identityPlatform);
  const id = conflict ? null : source?.verification_status === 'identified' ? source.shop_id : item.shop_id;
  const trustedId = id && identityPlatform ? String(id) : null;
  const candidates = conflict ? [] : [source?.shop_url, item.shop_url, item.seller_url, item.seller, legacy.shop?.url];
  const link = candidates.map(shopLink).find((candidate) => candidate && (!identityPlatform || candidate.platform === identityPlatform) && (!trustedId || candidate.id === trustedId));
  const name = displayName(source?.shop_name) || displayName(item.shop_name) || displayName(item.seller);
  const baseVariant = item.variant_label || [item.color, item.size].filter(Boolean).join(' / ');
  const attributes = Object.entries(item.selected_attributes || {}).map(([name, value]) => `${name}: ${value}`);
  const variant = [baseVariant, ...attributes.filter((label) => !baseVariant.includes(label))].filter(Boolean).join(' / ');
  return {
    platform: platform || 'Chưa rõ nền tảng',
    shopName: name || (trustedId && /^\d+$/.test(trustedId) ? `Shop ${identityPlatform === '1688' ? '1688' : 'Taobao'} #${trustedId}` : 'Chưa có tên shop'),
    shopUrl: link?.url || null,
    shopKey: trustedId ? `${identityPlatform}:${trustedId}` : null,
    note: legacy.note,
    variant,
    productUrl: safeExternalUrl(item.product_link),
  };
}

export function knownShopCount(items) {
  const keys = items.map((item) => productPresentation(item).shopKey);
  return keys.length && keys.every(Boolean) ? new Set(keys).size : null;
}
