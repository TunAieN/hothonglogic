(() => {
  const text = (value) => String(value ?? "").replace(/\s+/g, " ").trim();
  const number = (value) => {
    if (value === null || value === undefined || value === "") return null;
    const match = String(value).replace(/,/g, "").match(/-?\d+(?:\.\d+)?/);
    return match ? Number(match[0]) : null;
  };
  const image = (value, baseUrl) => {
    const candidate = text(value).replace(/^\/\//, "https://");
    if (!candidate) return null;
    try {
      const url = new URL(candidate, baseUrl);
      return ["http:", "https:"].includes(url.protocol) ? url.toString() : null;
    } catch { return null; }
  };
  // The observed *_sum.jpg URLs are thumbnails of the same Alibaba asset.
  function original1688Image(value, baseUrl) {
    const resolved = image(value, baseUrl);
    if (!resolved) return null;
    const asset = new URL(resolved);
    if (/(^|\.)alicdn\.com$/.test(asset.hostname) && /\/(?:imgextra|bao\/uploaded|img\/ibank)\//.test(asset.pathname)) {
      for (let count = 0; count < 3; count++) {
        const original = asset.pathname.replace(/(\.(?:jpe?g|png|webp))_(?:sum\.jpg|(?:\d+x\d+)?(?:q\d+)?\.(?:jpe?g|png|webp))$/i, '$1');
        if (original === asset.pathname) break;
        asset.pathname = original;
      }
    }
    return asset.href;
  }
  const semantic = (name) => {
    if (/(?:颜色|顏色|color|colour)/i.test(name)) return "color";
    if (/(?:尺码|尺寸|大小|鞋码|size|\bcm\b|\beu\b|\bus\b|\buk\b)/i.test(name)) return "size";
    return null;
  };
  const first = (...values) => values.find((value) => value !== null && value !== undefined && value !== "");
  const list = (value) => Array.isArray(value) ? value : [];
  const valuesFor = (group) => list(first(group?.values, group?.propValues, group?.valueList, group?.children));
  const groupName = (group) => text(first(group?.name, group?.propName, group?.prop, group?.title, group?.label));
  const groupId = (group, index) => text(first(group?.pid, group?.propId, group?.id, group?.prop, group?.name)) || `group-${index + 1}`;
  const valueId = (value) => text(first(value?.vid, value?.valueId, value?.id, value?.value, value?.name));
  const valueLabel = (value) => text(first(value?.name, value?.value, value?.label, value?.title));

  function normalizeGroups(groups, baseUrl) {
    return list(groups).map((group, groupIndex) => {
      const name = groupName(group);
      const id = groupId(group, groupIndex);
      const seen = new Set();
      const values = valuesFor(group).map((value) => ({
        value_id: valueId(value),
        label: valueLabel(value),
        image: image(first(value?.image, value?.imageUrl, value?.imgUrl, value?.picture, value?.imageUrlOriginal), baseUrl),
        availability: typeof value?.availability === "boolean" ? value.availability : (value?.disabled === true || value?.soldOut === true ? false : null),
      })).filter((value) => value.label && !seen.has(`${value.value_id}|${value.label}`) && seen.add(`${value.value_id}|${value.label}`));
      return { group_id: id, name: name || `Phân loại ${groupIndex + 1}`, semantic: semantic(name), values };
    }).filter((group) => group.values.length);
  }

  const pathParts = (value) => text(value).split(/[;，,]/).map((part) => part.trim()).filter(Boolean);
  function attributesFromPath(path, groups) {
    const attributes = [];
    for (const part of pathParts(path)) {
      const [propertyId, optionId] = part.split(":");
      const group = groups.find((entry) => entry.group_id === propertyId || entry.values.some((value) => value.value_id === optionId));
      const option = group?.values.find((value) => value.value_id === optionId);
      if (group && option) attributes.push({ group_id: group.group_id, value_id: option.value_id, name: group.name, value: option.label });
    }
    return attributes;
  }
  function attributesFromLabels(value, groups) {
    const labels = text(value).replace(/&gt;|＞/g, ">").split(/[>；;|]/).map(text).filter(Boolean);
    return labels.map((label) => {
      const group = groups.find((entry) => entry.values.some((option) => option.label === label));
      const option = group?.values.find((entry) => entry.label === label);
      return group && option ? { group_id: group.group_id, value_id: option.value_id, name: group.name, value: option.label } : null;
    }).filter(Boolean);
  }
  // Taobao's selected-SKU response puts the displayed sale price in subPrice;
  // price can be labelled 优惠前 (before discount). Never parse a range as a unit price.
  const scalarPrice = (value) => {
    const amount = text(value).replace(/^[¥￥]\s*/, '').replace(/,/g, '');
    return /^\d+(?:\.\d+)?$/.test(amount) ? Number(amount) : null;
  };
  const priceFrom = (info) => [info?.price_cny, info?.subPrice?.priceText, info?.promotionPrice?.priceText,
    typeof info?.promotionPrice === 'object' ? null : info?.promotionPrice, info?.discountPrice,
    info?.priceText, info?.priceValue, info?.price?.priceText, info?.price?.price, typeof info?.price === "object" ? null : info?.price]
    .map(scalarPrice).find((value) => value !== null) ?? null;
  const quantityFrom = (info) => number(first(info?.quantity, info?.stock, info?.amountOnSale, info?.canBookCount, info?.inventory));
  const availabilityFrom = (info) => {
    if (typeof info?.availability === "boolean") return info.availability;
    if (typeof info?.available === "boolean") return info.available;
    const quantity = quantityFrom(info);
    return quantity === null ? null : quantity > 0;
  };
  function normalizeTiers(values) {
    return list(values).map((tier) => ({
      minimum_quantity: number(first(tier?.minimum_quantity, tier?.startQuantity, tier?.startAmount, tier?.beginAmount, tier?.minQuantity, tier?.start, tier?.range)),
      ...(first(tier?.maximum_quantity, tier?.maxQuantity, tier?.endQuantity) != null ? { maximum_quantity: number(first(tier?.maximum_quantity, tier?.maxQuantity, tier?.endQuantity)) } : {}),
      price_cny: priceFrom(tier),
    })).filter((tier) => tier.minimum_quantity !== null && tier.price_cny !== null).sort((a, b) => a.minimum_quantity - b.minimum_quantity);
  }

  function normalizeContainer(container, baseUrl) {
    const base = container?.skuBase || container?.skuModel || container || {};
    const core = container?.skuCore || container?.skuModel || container || {};
    const groups = normalizeGroups(first(base.props, base.skuProps, container?.skuProps), baseUrl);
    const infoMap = first(core.sku2info, core.skuInfoMap, base.skuInfoMap, container?.skuMap, container?.skuInfoMap) || {};
    const descriptors = list(first(base.skus, base.skuList, container?.skuList));
    const selectedId = new URL(baseUrl).searchParams.get('skuId');
    const selectedPriceOnly = core.skuItem?.hideOtherPrice === true || core.skuItem?.hideOtherPrice === 'true';
    const normalized = [];
    const seen = new Set();
    const push = (descriptor, mapKey = "") => {
      const skuId = text(first(descriptor?.skuId, descriptor?.sku_id, descriptor?.id));
      if (!skuId || skuId === "0" || seen.has(skuId)) return;
      const info = infoMap[skuId] || infoMap[String(skuId)] || descriptor;
      const path = first(descriptor?.propPath, descriptor?.prop_path, descriptor?.properties, descriptor?.specAttrs, mapKey);
      const attributes = String(path || "").includes(":") ? attributesFromPath(path, groups) : attributesFromLabels(path, groups);
      const chosenImage = attributes.map((attribute) => groups.find((group) => group.group_id === attribute.group_id)?.values.find((value) => value.value_id === attribute.value_id)?.image).find(Boolean);
      normalized.push({
        sku_id: skuId,
        combination_id: text(first(descriptor?.propPath, descriptor?.prop_path, descriptor?.combinationId)) || null,
        label: attributes.map((attribute) => attribute.value).join(" / ") || text(first(descriptor?.name, descriptor?.label, mapKey)) || skuId,
        attributes,
        color: attributes.find((attribute) => semantic(attribute.name) === "color")?.value || null,
        size: attributes.find((attribute) => semantic(attribute.name) === "size")?.value || null,
        price_cny: selectedPriceOnly && skuId !== selectedId ? null : priceFrom(info) ?? priceFrom(descriptor),
        image: image(first(info?.image, info?.imageUrl, descriptor?.image, chosenImage), baseUrl),
        availability: availabilityFrom(info),
        stock: quantityFrom(info),
        minimum_quantity: number(first(info?.minimumQuantity, info?.beginAmount, info?.minOrderQuantity)) ?? normalizeTiers(first(info?.quantityPriceTiers, info?.rangePrices, info?.skuRangePrices))[0]?.minimum_quantity ?? null,
        quantity_price_tiers: normalizeTiers(first(info?.quantityPriceTiers, info?.rangePrices, info?.skuRangePrices)),
      });
      seen.add(skuId);
    };
    descriptors.forEach((descriptor) => push(descriptor));
    if (!descriptors.length && infoMap && typeof infoMap === "object") {
      Object.entries(infoMap).forEach(([key, info]) => push({ ...info, skuId: first(info?.skuId, info?.sku_id, info?.id), specAttrs: first(info?.specAttrs, info?.attributes, key) }, key));
    }
    return {
      attribute_groups: groups,
      skus: normalized,
      quantity_price_tiers: normalizeTiers(first(container?.skuRangePrices, base?.skuRangePrices, core?.skuRangePrices, container?.rangePrices)),
      has_variants: groups.length > 0 || normalized.some((sku) => sku.attributes.length > 0),
      sku_extraction_complete: normalized.length > 0 && normalized.every((sku) => sku.sku_id && (!groups.length || sku.attributes.length === groups.length)),
    };
  }

  function price1688(info, includeConditional = true) {
    const currency = info?.currency || info?.priceCurrency || info?.currencyCode || info?.price?.currency || info?.priceUnit;
    if (currency && !/^(?:CNY|RMB|人民币|¥|￥|元)$/i.test(text(currency))) return null;
    const candidates = [info?.price_cny,
      info?.priceText, info?.priceValue, info?.price?.priceText, info?.price?.price, typeof info?.price === 'object' ? null : info?.price,
      ...(includeConditional ? [info?.promotionPrice, info?.discountPrice] : [])];
    for (const candidate of candidates) {
      if (candidate == null || candidate === '') continue;
      const amount = text(candidate).replace(/^[¥￥]\s*/, '');
      if (/^\d+(?:\.\d{1,6})?$/.test(amount)) return Number(amount);
    }
    return null;
  }
  // Price observations retain their explicit SKU identity until offer currency
  // and pricing mode have been read. priceAmount is a quantity in the real
  // 1.0.10 capture (1 while all monetary fields are 5.01), never a unit price.
  function observation1688(record, baseUrl) {
    const output = { sku_id: text(first(record.skuId, record.sku_id)), spec_id: text(record.specId) || null,
      offer_id: text(first(record.offerId, record.offerID, record.productId)) || new URL(baseUrl).pathname.match(/\/offer\/(\d+)/)?.[1],
      component: record.__1688_component === true || Object.hasOwn(record, 'currentPrice') || Object.hasOwn(record, 'priceNum'),
      source: /^sku_component\.[\w$.[\]-]{1,400}$/.test(record.__1688_source || '') ? record.__1688_source : 'matched_1688_sku_state' };
    for (const field of ['currentPrice', 'priceNum', 'price', 'discountPrice']) {
      const value = field === 'price' && record.price && typeof record.price === 'object' ? first(record.price.priceText, record.price.price) : record[field];
      const parsed = scalarPrice(value);
      if (parsed != null && parsed >= 0) output[field] = parsed;
    }
    output.currency = text(first(record.currency, record.priceCurrency, record.currencyCode, record.price?.currency, record.priceUnit)) || null;
    output.promotion = record.isPromotionSku === true || record.promotionSku === true || ['conditional_unverified', 'account', 'promotion'].includes(record.eligibility);
    return output;
  }
  function resolve1688SkuPrices(skus, context) {
    return skus.map((sku) => {
      const observations = (sku.price_observations || []).filter((row) => row.sku_id === sku.sku_id && row.offer_id === context.offer_id);
      if (!observations.some((row) => row.component)) return sku;
      const specIds = [...new Set(observations.map((row) => row.spec_id).filter(Boolean))];
      const source = { source: '1688_matched_sku_components', currency: context.currency || null,
        currency_source: context.currency_source || null, sku_id: sku.sku_id, spec_id: specIds.length === 1 ? specIds[0] : null };
      const unavailable = (reason) => ({ ...sku, price_cny: null, price_source: { ...source, verification_status: 'unavailable', reason } });
      if (specIds.length > 1) return unavailable('CONFLICTING_SPEC_IDS');
      if (observations.some((row) => row.currency && !/^(?:CNY|RMB|人民币|¥|￥|元)$/i.test(row.currency))) return unavailable('SKU_CURRENCY_OR_UNIT_NOT_CNY');
      const explicitCny = observations.some((row) => /^(?:CNY|RMB|人民币|¥|￥|元)$/i.test(row.currency || ''));
      const inheritedCny = context.currency === 'CNY' && context.sku_price_mode === true && context.price_range_mode === false && !context.foreign_currency;
      if (!explicitCny && !inheritedCny) return unavailable('SKU_CURRENCY_CONTEXT_UNVERIFIED');
      const promotional = observations.some((row) => row.promotion);
      const candidates = observations.flatMap((row) => {
        // For a conditional current price, require currentPrice/priceNum to
        // agree. A discountPrice alone never selects the cheapest candidate.
        const fields = promotional ? ['currentPrice', 'priceNum'] : ['currentPrice', 'priceNum', 'price'];
        return fields.filter((field) => row[field] != null).map((field) => ({ field, value: row[field], source: row.source }));
      });
      const amounts = [...new Set(candidates.map((entry) => entry.value))];
      if (amounts.length !== 1) return unavailable(amounts.length ? 'CONFLICTING_SKU_PRICE_OBSERVATIONS' : 'NO_USABLE_SKU_PRICE');
      if (!explicitCny && new Set(candidates.map((entry) => entry.field)).size < 2) return unavailable('INSUFFICIENT_SKU_PRICE_CORROBORATION');
      const chosen = candidates[0];
      return { ...sku, ...(specIds[0] ? { spec_id: specIds[0] } : {}), price_cny: chosen.value,
        price_source: { ...source, currency: 'CNY', currency_source: explicitCny ? 'sku_currency' : context.currency_source,
          field: chosen.field, corroborated_fields: [...new Set(candidates.map((entry) => entry.field))],
          observations: candidates, verification_status: 'observed_corroborated', eligibility: promotional ? 'conditional_unverified' : 'public' } };
    });
  }
  function attributes1688(value, groups) {
    // A source value may itself contain |, > or :. Match the whole value first.
    // Ambiguous labels cannot establish a property/value identity.
    const exact = groups.flatMap((group) => group.values.filter((option) => option.label === text(value)).map((option) => ({ group_id: group.group_id, value_id: option.value_id, name: group.name, value: option.label })));
    if (exact.length) return exact.length === 1 ? exact : [];
    return /^(?:[^:;]+:[^:;]+)(?:;[^:;]+:[^:;]+)*;?$/.test(text(value)) ? attributesFromPath(value, groups) : attributesFromLabels(value, groups);
  }
  const tiers1688 = (values) => list(values).map((tier) => ({
    minimum_quantity: number(first(tier.minimum_quantity, tier.startQuantity, tier.startAmount, tier.beginAmount, tier.minQuantity, tier.start)),
    ...(first(tier.maximum_quantity, tier.maxQuantity, tier.endQuantity) != null ? { maximum_quantity: number(first(tier.maximum_quantity, tier.maxQuantity, tier.endQuantity)) } : {}),
    price_cny: price1688(tier), eligibility: tier.eligibility || (price1688(tier, false) == null ? 'conditional_unverified' : 'unspecified'),
  })).filter((tier) => Number.isSafeInteger(tier.minimum_quantity) && tier.minimum_quantity > 0 && tier.price_cny != null).sort((a, b) => a.minimum_quantity - b.minimum_quantity);

  // 1688 has array-valued skuInfoMap and group.value as well as object maps.
  // Join descriptors/info by explicit SKU IDs; an array key is never a label.
  function normalize1688Container(container, baseUrl) {
    const base = container?.skuBase || container?.skuModel || container || {};
    const core = container?.skuCore || container?.skuModel || container || {};
    const rawGroups = [base.props, base.skuProps, container?.skuProps].find((value) => Array.isArray(value) && value.length) || [];
    const groups = normalizeGroups(rawGroups.map((group) => ({ ...group,
      values: ([group.values, group.propValues, group.valueList, group.value, group.children].find((value) => Array.isArray(value) && value.length) || []).map((value) => typeof value === 'string' ? { name: value, id: value } : value),
    })), baseUrl);
    const rawMap = [core.sku2info, core.skuInfoMap, base.skuInfoMap, container?.skuMap, container?.skuInfoMap].find((value) => value && typeof value === 'object' && Object.keys(value).length) || {};
    const records = Object.entries(rawMap).filter(([, value]) => value && typeof value === 'object');
    const explicitId = (value) => text(first(value?.skuId, value?.sku_id));
    const infoById = new Map(records.map(([key, value]) => [explicitId(value) || (!Array.isArray(rawMap) && /^\d{6,}$/.test(key) ? key : ''), value]).filter(([id]) => id));
    const descriptors = [base.skus, base.skuList, container?.skuList].find((value) => Array.isArray(value) && value.length) || [];
    const descriptorIds = new Set(descriptors.map(explicitId).filter(Boolean));
    const sourceRows = descriptors.length ? [...descriptors.map((value) => [null, { ...value, ...Object.fromEntries(Object.entries(infoById.get(explicitId(value)) || {}).filter(([, field]) => field != null && field !== '')) }]), ...records.filter(([key, value]) => !descriptorIds.has(explicitId(value) || key))] : records;
    const readable = (value) => typeof value === 'string' && !/^\d+$/.test(text(value)) && !/^(?:\d+:\d+[;,]?)+$/.test(text(value)) && !/^\[object /.test(value) ? text(value) : '';
    const seen = new Set();
    const priceObservations = sourceRows.map(([, record]) => observation1688(record, baseUrl));
    const skus = sourceRows.map(([mapKey, record]) => {
      const id = explicitId(record) || (!Array.isArray(rawMap) && !descriptors.length && /^\d{6,}$/.test(mapKey || '') ? mapKey : null);
      if (!id || id === '0' || seen.has(id)) return null;
      seen.add(id);
      const rawAttrs = first(record.specAttrs, record.attributes, record.skuAttributes);
      const attributes = [];
      const specifications = [];
      const addAttribute = (name, value, propertyId, optionId) => {
        const group = groups.find((entry) => (propertyId && entry.group_id === text(propertyId)) || (name && entry.name === text(name)) || entry.values.some((option) => optionId && option.value_id === text(optionId)));
        const option = group?.values.find((entry) => (optionId && entry.value_id === text(optionId)) || entry.label === text(value));
        if (group && option && !attributes.some((entry) => entry.group_id === group.group_id)) attributes.push({ group_id: group.group_id, value_id: option.value_id, name: group.name, value: option.label });
        else if (text(name) && text(value)) specifications.push({ name: text(name), value: text(value) });
      };
      if (Array.isArray(rawAttrs)) rawAttrs.forEach((attr) => addAttribute(first(attr.attrName, attr.propName, attr.name), first(attr.attrValue, attr.valueName, attr.value, attr.nameValue), first(attr.propId, attr.pid), first(attr.valueId, attr.vid)));
      else if (rawAttrs && typeof rawAttrs === 'object') Object.entries(rawAttrs).forEach(([name, value]) => { if (typeof value === 'string' || typeof value === 'number') addAttribute(name, value); });
      const path = first(record.propPath, record.prop_path, record.properties, typeof rawAttrs === 'string' ? rawAttrs : null, readable(mapKey));
      for (const attr of attributes1688(path, groups)) if (!attributes.some((entry) => entry.group_id === attr.group_id)) attributes.push(attr);
      // Explicit named row fields remain specifications unless the source group matches.
      for (const [key, name] of [['color', '颜色'], ['size', '尺码']]) if (readable(record[key])) addAttribute(name, record[key]);
      const sourceLabel = first(readable(record.specName), readable(record.skuName), readable(record.name), readable(record.label));
      const attributeLabel = attributes.map((attr) => attr.value).join(' / ');
      const label = sourceLabel && attributeLabel && !sourceLabel.includes(attributeLabel) && !attributeLabel.includes(sourceLabel) ? `${sourceLabel} (${attributeLabel})` : sourceLabel || attributeLabel || readable(path) || specifications.map((attr) => `${attr.name}: ${attr.value}`).join(' / ') || null;
      const linkedImage = attributes.map((attr) => groups.find((group) => group.group_id === attr.group_id)?.values.find((value) => value.value_id === attr.value_id)?.image).find(Boolean);
      const observations = priceObservations.filter((row) => row.sku_id === id);
      return { sku_id: id, ...(record.specId ? { spec_id: text(record.specId) } : {}), combination_id: text(path) || null, label, label_verified: Boolean(label), attributes, specifications,
        color: attributes.find((attr) => semantic(attr.name) === 'color')?.value || readable(record.color) || null,
        size: attributes.find((attr) => semantic(attr.name) === 'size')?.value || readable(record.size) || null,
        image: original1688Image(first(record.image, record.imageUrl, record.skuImage, record.specImage, record.currentLabelProps?.imageUrl, linkedImage), baseUrl),
        price_cny: observations.some((row) => row.component) ? null : price1688(record), price_observations: observations, stock: quantityFrom(record), availability: availabilityFrom(record),
        minimum_quantity: number(first(record.minimumQuantity, record.beginAmount, record.minOrderQuantity)),
        quantity_price_tiers: tiers1688(first(record.quantityPriceTiers, record.rangePrices, record.skuRangePrices)),
        price_source: { source: 'matched_1688_sku_state', eligibility: record.eligibility || (record.promotionSku === true || record.isPromotionSku === true || (price1688(record, false) == null && price1688(record) != null) ? 'conditional_unverified' : 'unspecified'), verification_status: price1688(record) != null ? 'observed' : 'unavailable' } };
    }).filter(Boolean);
    return { attribute_groups: groups, skus, quantity_price_tiers: tiers1688(first(container?.skuRangePrices, base.skuRangePrices, core.skuRangePrices, container?.rangePrices)),
      has_variants: groups.length > 0 || skus.length > 1,
      sku_extraction_complete: skus.length > 0 && skus.every((sku) => sku.label_verified && (!groups.length || sku.attributes.length === groups.length)),
      mapping_diagnostics: { adapter: '1688_explicit_sku_id_join', info_map_type: Array.isArray(rawMap) ? 'array' : 'object', record_count: records.length, source_group_count: rawGroups.length, missing_label_count: skus.filter((sku) => !sku.label_verified).length } };
  }

  function containersFrom(root) {
    const found = [];
    const visited = new Set();
    const queue = [root];
    let inspected = 0;
    while (queue.length && inspected++ < 12000) {
      const value = queue.shift();
      if (!value || typeof value !== "object" || visited.has(value)) continue;
      visited.add(value);
      if (value.skuBase || value.skuCore || value.skuModel || value.skuInfoMap || value.sku2info) found.push(value);
      for (const child of Object.values(value)) if (child && typeof child === "object") queue.push(child);
    }
    return found;
  }
  function bestFromStates(states, baseUrl) {
    return states.flatMap(containersFrom).map((container) => normalizeContainer(container, baseUrl)).sort((a, b) => (b.skus.length * 100 + b.attribute_groups.length) - (a.skus.length * 100 + a.attribute_groups.length))[0] || null;
  }

  function balancedValue(source, marker) {
    const markerIndex = source.indexOf(marker);
    if (markerIndex < 0) return null;
    let start = markerIndex + marker.length;
    while (/\s|:|=/.test(source[start] || "")) start += 1;
    if (!["{", "["].includes(source[start])) return null;
    const open = source[start];
    const close = open === "{" ? "}" : "]";
    let depth = 0; let quoted = false; let escaped = false;
    for (let index = start; index < source.length; index += 1) {
      const char = source[index];
      if (quoted) {
        if (escaped) escaped = false;
        else if (char === "\\") escaped = true;
        else if (char === '"') quoted = false;
      } else if (char === '"') quoted = true;
      else if (char === open) depth += 1;
      else if (char === close && --depth === 0) {
        try { return JSON.parse(source.slice(start, index + 1)); } catch { return null; }
      }
    }
    return null;
  }
  function embeddedStates(documentRef) {
    const states = [];
    for (const script of documentRef.querySelectorAll('script[type="application/json"], script[type="application/ld+json"], script#__NEXT_DATA__, script')) {
      const source = script.textContent || "";
      if (!source || source.length > 8_000_000) continue;
      if (/^\s*[\[{]/.test(source)) {
        try { states.push(JSON.parse(source)); } catch {}
      }
      const fragment = {};
      for (const marker of ['"skuBase"', '"skuCore"', '"skuModel"']) {
        const value = balancedValue(source, marker);
        if (value) fragment[marker.slice(1, -1)] = value;
      }
      if (Object.keys(fragment).length) states.push(fragment);
    }
    return states;
  }
  function groupsFromDom(documentRef, baseUrl) {
    const roots = documentRef.querySelectorAll('#skuOptionsArea > div, [class*="skuProp"], [class*="SkuProp"], [class*="sku-prop"], dl.tb-prop, [data-property-name]');
    const groups = [];
    for (const root of roots) {
      const name = text(root.getAttribute?.("data-property-name") || root.querySelector?.('[class*="ItemLabel"], [class*="itemLabel"], [class*="propName"], .sku-prop-name, .prop-name, dt')?.textContent);
      if (!name) continue;
      const rawValues = [...root.querySelectorAll('button, li, [data-value-id], [class*="valueItem"], .sku-prop-value')];
      const values = rawValues.map((node) => ({
        id: node.getAttribute("data-value-id") || node.getAttribute("data-vid") || node.getAttribute("data-value") || text(node.textContent),
        name: text(node.getAttribute("title") || node.querySelector("img")?.alt || node.textContent),
        image: node.querySelector("img")?.currentSrc || node.querySelector("img")?.src || null,
        disabled: node.matches('[disabled], [aria-disabled="true"], [class*="disabled"], [class*="soldOut"]'),
      })).filter((value) => value.name && value.name.length < 160);
      if (values.length) groups.push({ name, values });
    }
    return normalizeGroups(groups, baseUrl);
  }
  function extract(documentRef, baseUrl) {
    const embedded = bestFromStates(embeddedStates(documentRef), baseUrl);
    const domGroups = groupsFromDom(documentRef, baseUrl);
    if (embedded?.skus.length) {
      if (!embedded.attribute_groups.length && domGroups.length) embedded.attribute_groups = domGroups;
      return embedded;
    }
    return {
      attribute_groups: embedded?.attribute_groups.length ? embedded.attribute_groups : domGroups,
      skus: [], quantity_price_tiers: embedded?.quantity_price_tiers || [],
      has_variants: Boolean(embedded?.has_variants || domGroups.length),
      sku_extraction_complete: !embedded?.has_variants && !domGroups.length,
    };
  }

  const PRICE_REGIONS_1688 = '.price-now, [class*="price-component"], .price-item, .price-range-item, [data-price]';
  // Open roots are standard DOM exposed by the page. Closed roots and iframe documents are not traversed.
  function openProductDocument(documentRef, expectedOfferId = null) {
    const roots = [documentRef];
    let inspected = 0;
    for (let index = 0; index < roots.length && roots.length < 100 && inspected < 20000; index++) {
      for (const node of roots[index].querySelectorAll('*')) {
        if (++inspected > 20000) break;
        if (node.shadowRoot && !roots.includes(node.shadowRoot) && roots.length < 100) roots.push(node.shadowRoot);
      }
    }
    const belongsToOtherProduct = (node) => {
      let parent = node;
      for (let depth = 0; parent && depth < 40; depth++) {
        const id = parent.getAttribute?.('data-offer-id') || parent.getAttribute?.('data-product-id');
        if (expectedOfferId && /^\d+$/.test(id || '') && id !== expectedOfferId) return true;
        if (parent.matches?.('[class*="recommend"], [class*="related"]')) return true;
        parent = parent.parentElement || parent.getRootNode?.().host;
      }
      return false;
    };
    return {
      roots, title: String(documentRef.title || ""), readyState: documentRef.readyState, visibilityState: documentRef.visibilityState,
      traversal_truncated: inspected > 20000 || roots.length >= 100,
      excludedByProductScope: belongsToOtherProduct,
      querySelectorAllObserved: (selector) => [...new Set(roots.flatMap((root) => [...root.querySelectorAll(selector)]))],
      querySelectorAll: (selector) => [...new Set(roots.flatMap((root) => [...root.querySelectorAll(selector)].filter((node) => !belongsToOtherProduct(node))))],
      querySelector(selector) { return this.querySelectorAll(selector)[0] || null; },
    };
  }
  function focused1688Evidence(documentRef) {
    const classes = (node) => [...(node?.classList || [])].filter((name) => /^[A-Za-z][\w-]{0,79}$/.test(name) && !/token|cookie|secret|password|auth|session|email|phone/i.test(name)).slice(0, 8);
    const shape = (value) => String(value || '').slice(0, 600).replace(/[A-Za-z0-9_-]{25,}/g, '[redacted]').replace(/\d{7,}/g, '[redacted]')
      .replace(/[A-Za-z]+/g, (word) => /^(?:CNY|RMB|redacted)$/i.test(word) ? word : '□')
      .replace(/[^\d\s¥￥元起批件个箱包套价格优惠折扣数量规格零售原价参考阶梯至每.\-~～–□\[\],/:%]/g, '□').slice(0, 240);
    const brief = (node) => ({ tag: node?.tagName?.toLowerCase() || null, classes: classes(node), visible: Boolean(node?.getClientRects?.().length) });
    const describe = (node, depth, budget) => {
      if (--budget.remaining < 0) return null;
      if (documentRef.excludedByProductScope(node)) return { ...brief(node), excluded_by_product_scope: true, text_not_collected: true };
      const rawText = node.innerText || node.textContent || '';
      const output = { ...brief(node), rendered_text_shape: shape(rawText), currencies: [...new Set(rawText.match(/¥|￥|₫|\bCNY\b|\bRMB\b|\bVND\b|\bUSD\b|元/g) || [])],
        struck_through: Boolean(node.closest('del, s, [class*="original"], [class*="old-price"], [class*="price-old"]')),
        computed_strike_through: (() => { try { return node.ownerDocument.defaultView.getComputedStyle(node).textDecorationLine.includes('line-through'); } catch { return null; } })(),
        sku_context: Boolean(node.closest('[data-sku-id], .sku-table, .sku-selection')),
        recommendation_context: Boolean(node.closest('[class*="recommend"], [class*="related"]')),
        count_or_review_hint: /stock|count|review|sold|rating/i.test(classes(node).join(' ')),
      };
      const attribute = node.getAttribute('data-price');
      if (attribute !== null) output.data_price_shape = shape(attribute);
      if (depth > 0) output.children = [...node.children].slice(0, 20).map((child) => describe(child, depth - 1, budget)).filter(Boolean);
      return output;
    };
    const regions = documentRef.querySelectorAllObserved(PRICE_REGIONS_1688);
    return {
      privacy: 'Only price text shapes, technical element structure and counts; no HTML, arbitrary text, auth attributes or form values.',
      parser_policy: 'Capture is diagnostic evidence only; unrecognized regions are not accepted as purchase prices.',
      price_regions: regions.slice(0, 8).map((node) => ({ ...describe(node, 3, { remaining: 60 }),
        excluded_by_product_scope: documentRef.excludedByProductScope(node),
        matched_region_selectors: PRICE_REGIONS_1688.split(', ').filter((selector) => node.matches(selector)),
        parents: (() => { const result = []; let parent = node.parentElement; while (parent && result.length < 4) { result.push(brief(parent)); parent = parent.parentElement; } return result; })() })),
      shadow_roots: documentRef.roots.slice(1).map((root) => ({ host: brief(root.host), price_region_count: root.querySelectorAll(PRICE_REGIONS_1688).length,
        image_count: root.querySelectorAll('img').length, heading_count: root.querySelectorAll('h1,h2,[itemprop="name"]').length,
        sku_control_count: root.querySelectorAll('[data-sku-id], [data-property-name], [class*="sku-prop"]').length })),
      total_images: documentRef.querySelectorAll('img').length,
      heading_candidates: documentRef.querySelectorAll('h1, h2, [itemprop="name"]').slice(0, 12).map((node) => ({ ...brief(node),
        parents: (() => { let parent = node.parentElement; const result = []; while (parent && result.length < 4) { result.push(brief(parent)); parent = parent.parentElement; } return result; })() })),
      sku_schema_candidates: documentRef.querySelectorAll('*').filter((node) => /sku|spec|prop/i.test([...node.classList].join(' ')) || node.getAttributeNames().some((name) => /sku|spec|prop/i.test(name))).slice(0, 60).map((node) => ({ ...brief(node),
        product_attribute_names: node.getAttributeNames().filter((name) => /sku|spec|prop|value/i.test(name) && !/cookie|token|auth|session|user|phone|email/i.test(name)).slice(0, 12) })),
      open_shadow_traversal_truncated: documentRef.traversal_truncated,
    };
  }

  // Only parse JSON supplied in this document; never execute scripts or call marketplace APIs.
  function extract1688(documentRef, baseUrl, pageStates = [], options = {}) {
    const url = new URL(baseUrl);
    const offerId = url.pathname.match(/offer\/(\d+)/)?.[1] || url.searchParams.get("offerId");
    documentRef = openProductDocument(documentRef, offerId);
    const candidates = Array.isArray(pageStates) ? [...pageStates] : [];
    if (options.frameContext) {
      // Scope is supplied only after the dedicated SKU frame's offer identity is verified.
      for (const script of documentRef.querySelectorAll('script')) {
        const source = script.textContent || '';
        if (source.length > 8_000_000) continue;
        const declaredIds = [...source.matchAll(/"(?:offerId|offerID|productId)"\s*:\s*"?(\d+)/g)].map((match) => match[1]);
        if (declaredIds.some((id) => id !== offerId)) continue;
        for (const state of embeddedStates({ querySelectorAll: () => [script] })) {
        if (!state || typeof state !== 'object' || !(state.skuModel || state.skuBase || state.skuCore)) continue;
        const declared = first(state.offerId, state.offerID, state.productId);
        if (declared != null) { if (String(declared) === offerId) candidates.push(state); continue; }
        const requested = url.searchParams.get('eSkuId') || url.searchParams.get('skuId') || url.searchParams.get('hotSaleSkuId');
        const model = bestFromStates([state], baseUrl);
        // An unbound script fragment needs corroboration by the explicitly requested SKU,
        // in addition to the dedicated frame's independently checked offer identity.
        if (requested && model?.skus.some((sku) => sku.sku_id === requested) && model.skus.every((sku) => /^\d+$/.test(sku.sku_id))) candidates.push({ ...state, offerId });
        }
      }
    }
    for (const script of documentRef.querySelectorAll('script')) {
      const source = script.textContent || "";
      if (source.length > 8_000_000) continue;
      try { candidates.push(JSON.parse(source)); } catch {}
      for (const marker of ['window.__INIT_DATA', 'window.__INIT_DATA__', 'window.__GLOBAL_DATA', 'window.__GLOBAL_DATA__', 'window.__ICE_APP_CONTEXT__']) {
        const state = balancedValue(source, marker);
        if (state) candidates.push(state);
      }
    }
    // Schema.org Product is accepted only with a URL identifying this offer.
    for (const root of [...candidates]) {
      const graph = root?.['@graph'];
      const products = Array.isArray(root) ? root : [root, ...(Array.isArray(graph) ? graph : graph && typeof graph === 'object' ? [graph] : [])];
      for (const product of products) {
        if (product?.['@type'] !== 'Product') continue;
        let id;
        try { id = new URL(product.url || product['@id'], baseUrl).pathname.match(/offer\/(\d+)/)?.[1]; } catch {}
        if (id !== offerId) continue;
        const offers = Array.isArray(product.offers) ? product.offers[0] : product.offers;
        if (offers?.priceCurrency && offers.priceCurrency !== 'CNY') continue;
        candidates.push({ offerId: id, subject: product.name,
          imageList: Array.isArray(product.image) ? product.image : [product.image].filter(Boolean),
          offerPrice: offers?.price ?? (offers?.lowPrice != null && offers?.highPrice != null ? `${offers.lowPrice}~${offers.highPrice}` : null) });
      }
    }
    const nodes = [], galleryNodes = [];
    const visit = (value, inheritedId = null, depth = 0, inSku = false) => {
      if (!value || typeof value !== "object" || depth > 18 || nodes.length > 12000) return;
      const id = first(value.offerId, value.offerID, value.productId, inheritedId);
      if (id != null && String(id) !== offerId) return;
      if (String(id) === offerId) { nodes.push(value); if (!inSku) galleryNodes.push(value); }
      for (const [key, child] of Object.entries(value)) if (!["skuInfoMap", "sku2info", "skuMap", "skus", "skuList", "recommendations", "relatedOffers", "recommendOffers", "serviceOptions", "customizationOptions"].includes(key)) visit(child, id, depth + 1, inSku || /sku|spec|service|customization/i.test(key));
    };
    candidates.forEach((state) => visit(state));
    const skuBundles = nodes.filter((node) => (node.skuInfoMap || node.sku2info || node.skuMap || node.skuBase || node.skuCore || node.skuModel || node.skuProps) && [node.skuBase, node.skuCore, node.skuModel].every((child) => {
      const id = first(child?.offerId, child?.offerID, child?.productId);
      return id == null || String(id) === offerId;
    })).map((node) => normalize1688Container(node, baseUrl)).sort((a, b) => (b.skus.filter((sku) => sku.label_verified).length * 1000 + b.skus.length + b.attribute_groups.length) - (a.skus.filter((sku) => sku.label_verified).length * 1000 + a.skus.length + a.attribute_groups.length));
    // All these nodes already match the same offer. Merge only explicit SKU IDs;
    // a one-row component snapshot must not hide a fuller seven-row map.
    const skuData = skuBundles.length ? { ...skuBundles[0], skus: [] } : null;
    if (skuData) {
      const groupsBundle = [...skuBundles].sort((a, b) => b.attribute_groups.reduce((sum, group) => sum + group.values.length, 0) - a.attribute_groups.reduce((sum, group) => sum + group.values.length, 0))[0];
      skuData.attribute_groups = groupsBundle.attribute_groups;
      const byId = new Map();
      for (const bundle of skuBundles) for (const candidate of bundle.skus) {
        const existing = byId.get(candidate.sku_id);
        if (!existing) { byId.set(candidate.sku_id, { ...candidate }); continue; }
        for (const key of ['image', 'price_cny', 'stock', 'availability', 'minimum_quantity', 'combination_id']) if (existing[key] == null && candidate[key] != null) { existing[key] = candidate[key]; if (key === 'price_cny') existing.price_source = candidate.price_source; }
        if (!existing.label_verified && candidate.label_verified) { existing.label = candidate.label; existing.label_verified = true; }
        for (const key of ['attributes', 'specifications', 'quantity_price_tiers']) if (!existing[key]?.length && candidate[key]?.length) existing[key] = candidate[key];
        existing.price_observations = [...(existing.price_observations || []), ...(candidate.price_observations || [])];
      }
      skuData.skus = [...byId.values()];
      for (const sku of skuData.skus) {
        const path = sku.combination_id || sku.label;
        const linked = attributes1688(path, skuData.attribute_groups);
        if (!sku.attributes.length && linked.length) sku.attributes = linked;
        const label = sku.attributes.map((attr) => attr.value).join(' / ');
        if (label) {
          sku.label = sku.label_verified && sku.label !== path ? (sku.label.includes(label) ? sku.label : `${sku.label} (${label})`) : label;
          sku.label_verified = true;
          sku.color ||= sku.attributes.find((attr) => semantic(attr.name) === 'color')?.value || null;
          sku.size ||= sku.attributes.find((attr) => semantic(attr.name) === 'size')?.value || null;
        }
        sku.image ||= sku.attributes.map((attr) => skuData.attribute_groups.find((group) => group.group_id === attr.group_id)?.values.find((value) => value.value_id === attr.value_id)?.image).find(Boolean) || null;
      }
      skuData.sku_extraction_complete = skuData.skus.length > 0 && skuData.skus.every((sku) => sku.label_verified && (!skuData.attribute_groups.length || sku.attributes.length === skuData.attribute_groups.length));
      skuData.mapping_diagnostics = { ...skuData.mapping_diagnostics, matched_bundle_count: skuBundles.length, merged_sku_count: skuData.skus.length };
    }
    const find = (...keys) => nodes.flatMap((node) => keys.map((key) => node[key])).find((value) => value !== undefined && value !== null && value !== "");
    const scalarPrice = (value) => {
      const str = text(value).replace(/^[¥￥]\s*/, "").trim();
      if (/^\d+(?:\.\d+)?$/.test(str)) return Number(str);
      if (/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/.test(str)) return Number(str.replace(/,/g, ""));
      return null;
    };
    const domText = (selector) => text(documentRef.querySelector(selector)?.textContent);
    const sellerName = text(find("companyName", "sellerName")) || domText('.company-name, .shop-name');
    const stateTitle = text(find("subject", "offerSubject", "offerTitle"));
    const composedText = (node, depth = 0) => {
      if (!node || depth > 12) return '';
      if (node.nodeType === 3) return node.textContent || '';
      if (/^(SCRIPT|STYLE|NOSCRIPT)$/.test(node.tagName || '')) return '';
      const assigned = node.tagName === 'SLOT' ? node.assignedNodes?.({ flatten: true }) : null;
      return [...(assigned?.length ? assigned : node.shadowRoot?.childNodes || node.childNodes || [])].slice(0, 300).map((child) => composedText(child, depth + 1)).join(' ');
    };
    const metadataTitles = [documentRef.title, documentRef.querySelector('meta[property="og:title"]')?.content].map(text).filter(Boolean);
    const headings = [...new Set(documentRef.querySelectorAll('h1').filter((node) => node.getClientRects().length).map((node) => text(composedText(node))).filter((value) => value && value !== sellerName && !/(?:有限公司|有限责任公司)$/.test(value) && !/^(?:欢迎|你好|账户|帐号|登录|买家中心|welcome|sign in|login|đăng nhập|tài khoản|chào)/iu.test(value)))];
    const corroborated = headings.filter((heading) => metadataTitles.some((metadata) => metadata === heading || (metadata.startsWith(heading) && /^\s*[-–—|_]?\s*(?:阿里巴巴|1688|Alibaba)[.\w\s-]*$/i.test(metadata.slice(heading.length)))));
    const corroboratedHeading = corroborated.length === 1 ? corroborated[0] : '';
    const candidateTitle = stateTitle || domText('h1.d-title, .offer-title h1, [class*="title-text"], h1[itemprop="name"]') || corroboratedHeading;
    const title = candidateTitle === sellerName || /(?:有限公司|有限责任公司)$/.test(candidateTitle) ? '' : candidateTitle;
    const rendered = globalThis.VietTrung1688RenderedPrice?.read(documentRef) || { observed_prices: [], quantity_price_tiers: [] };
    if (options.frameContext && !rendered.observed_currencies?.length && options.parentObservedCurrencies?.some((currency) => currency !== 'CNY')) rendered.foreign_currency_observed = true;
    if (options.frameContext && !rendered.observed_currencies?.length && options.parentCurrencyUnverified) rendered.unverified_currency_observed = true;
    const rawStateCurrency = find('priceCurrency', 'currencyCode', 'currency');
    const stateCurrency = globalThis.VietTrung1688RenderedPrice?.currencyFor(rawStateCurrency) || (rawStateCurrency != null ? 'UNRECOGNIZED' : null);
    const statePriceAllowed = stateCurrency === 'CNY' || (!stateCurrency && !rendered.foreign_currency_observed && !rendered.unverified_currency_observed);
    const pricingContext = { offer_id: offerId,
      currency: stateCurrency || (rendered.observed_currencies?.length === 1 && rendered.observed_currencies[0] === 'CNY' ? 'CNY' : null),
      currency_source: stateCurrency === 'CNY' ? 'matched_offer_currency' : 'same_offer_product_dom_CNY',
      sku_price_mode: typeof find('skuPriceMode') === 'boolean' ? find('skuPriceMode') : null,
      price_range_mode: typeof find('priceRangeMode') === 'boolean' ? find('priceRangeMode') : null,
      foreign_currency: Boolean(rendered.foreign_currency_observed || rendered.unverified_currency_observed || (stateCurrency && stateCurrency !== 'CNY')) };
    const statePrice = statePriceAllowed ? find("salePrice", "offerPrice") : null;
    const fallbackPriceAllowed = !rendered.foreign_currency_observed && !rendered.unverified_currency_observed;
    const rawPrice = first(statePrice, fallbackPriceAllowed ? first(domText('.price-now .price, .price-now, [class*="price-component"] [class*="price-text"]'), documentRef.querySelector('meta[property="product:price:amount"]')?.content) : null);
    const price = rendered.quantity_price_tiers.length || rendered.starting_from ? null : rendered.price_cny ?? scalarPrice(rawPrice) ?? null;
    const range = text(rawPrice).match(/(\d+(?:\.\d+)?)\s*[-~～–]\s*(\d+(?:\.\d+)?)/);
    const currentPrices = nodes.flatMap((node) => [node.currentPrices, node.offerPriceModel?.currentPrices, node.priceModel?.currentPrices]).find((value) => Array.isArray(value) && value.length);
    const legacyPriceModel = find('priceModel') || {};
    const stateTiers = statePriceAllowed ? tiers1688(first(find("skuRangePrices", "rangePrices", "priceRanges"),
      pricingContext.currency === 'CNY' && !pricingContext.foreign_currency ? currentPrices : null, legacyPriceModel.currentPrices)) : [];
    const tiers = rendered.quantity_price_tiers.length ? rendered.quantity_price_tiers : stateTiers;
    for (const item of tiers.length || !fallbackPriceAllowed ? [] : documentRef.querySelectorAll('.price-item, .price-range-item')) {
      const price = scalarPrice(item.querySelector('.price, .price-text')?.textContent);
      const minimum = number(item.querySelector('.amount, .begin-amount, .unit')?.textContent);
      if (price !== null && minimum > 0) tiers.push({minimum_quantity: minimum, price_cny: price});
    }
    const domGroups = groupsFromDom(documentRef, baseUrl);
    const groups = skuData?.attribute_groups.length ? skuData.attribute_groups : domGroups;
    const domSkus = [];
    for (const node of documentRef.querySelectorAll('.sku-item[data-sku-id], .sku-table [data-sku-id], .sku-selection [data-sku-id], .module-od-sku-selection [data-sku-id]')) {
      const skuId = node.getAttribute('data-sku-id');
      if (!skuId || domSkus.some((sku) => sku.sku_id === skuId)) continue;
      const path = node.getAttribute('data-prop-path') || node.getAttribute('data-spec-attrs');
      const attributes = attributes1688(path, groups);
      const rowFields = [];
      const table = node.closest('table, [role="table"]');
      if (table) {
        const headers = [...table.querySelectorAll('thead th, [role="columnheader"]')].map((header) => text(header.textContent));
        const cells = [...node.querySelectorAll('td, [role="cell"]')];
        headers.forEach((name, index) => { if (/^(?:产品规格|规格型号|尺码|尺寸|厚度|长度)(?:\s*[(（][^)]*[)）])?$/.test(name) && cells[index]) rowFields.push({ name, value: text(cells[index].textContent).slice(0, 120) }); });
      }
      const stock = number(node.getAttribute('data-stock'));
      const currencyAttribute = node.getAttribute('data-currency') || node.getAttribute('data-price-currency');
      const skuCurrency = globalThis.VietTrung1688RenderedPrice?.currencyFor(currencyAttribute) || (currencyAttribute ? 'UNRECOGNIZED' : stateCurrency);
      const skuPriceAllowed = skuCurrency === 'CNY' || (!skuCurrency && statePriceAllowed);
      const rowLabel = attributes.map((attribute) => attribute.value).join(' / ') || text(node.getAttribute('data-sku-name') || node.getAttribute('title')) || rowFields.filter((field) => /规格|尺码|尺寸/.test(field.name)).map((field) => `${field.name}: ${field.value}`).join(' / ');
      domSkus.push({ sku_id: skuId, attributes, label: /^\d+$/.test(rowLabel) ? null : rowLabel, label_verified: Boolean(rowLabel && !/^\d+$/.test(rowLabel)), specifications: rowFields.filter((field) => !/规格|尺码|尺寸/.test(field.name)),
        price_cny: skuPriceAllowed ? scalarPrice(node.getAttribute('data-price') || node.querySelector('.sku-price')?.textContent) : null,
        image: image(node.querySelector('img')?.src, baseUrl), stock,
        availability: node.matches('[disabled], [aria-disabled="true"], .sold-out, .disabled') ? false : stock === null ? null : stock > 0 });
    }
    let skus = (skuData?.skus.length ? skuData.skus.map((sku) => {
      const row = domSkus.find((entry) => entry.sku_id === sku.sku_id);
      const safe = statePriceAllowed ? sku : { ...sku, price_cny: null, quantity_price_tiers: [] };
      return row ? { ...safe, label: safe.label || row.label, label_verified: safe.label_verified || row.label_verified, image: safe.image || row.image, specifications: safe.specifications?.length ? safe.specifications : row.specifications, stock: safe.stock ?? row.stock, price_cny: safe.price_cny ?? row.price_cny } : safe;
    }) : domSkus).map((sku) => ({ ...sku, image: original1688Image(sku.image, baseUrl) }));
    skus = resolve1688SkuPrices(skus, pricingContext);
    let quantityPolicy = find('quantity_price_policy') || { verification_status: 'unverified', quantity_basis: 'unknown' };
    if (quantityPolicy.verification_status !== 'verified' && pricingContext.currency === 'CNY' && !pricingContext.foreign_currency) {
      if (pricingContext.sku_price_mode === true && pricingContext.price_range_mode === false) quantityPolicy = {
        verification_status: 'verified', quantity_basis: 'sku', mixed_sku_allowed: false, applies_to_all_skus: false, source: 'matched_offer_skuPriceMode' };
      else if (pricingContext.price_range_mode === true && pricingContext.sku_price_mode === false) quantityPolicy = {
        verification_status: 'verified', quantity_basis: 'offer', mixed_sku_allowed: false, applies_to_all_skus: true, source: 'matched_offer_priceRangeMode_no_mixed_sku_assumption' };
      else if (pricingContext.sku_price_mode === true) quantityPolicy = {
        verification_status: 'unverified', quantity_basis: 'unknown', applies_to_all_skus: false, source: 'sku_quantity_price_scope_unverified' };
    }
    // A single real SKU makes the observed currentPrices table unambiguous.
    // Never copy the offer's starting/minimum table to multiple SKU prices.
    if (skus.length === 1 && pricingContext.sku_price_mode === true && pricingContext.price_range_mode === false && tiers.length
      && skus[0].price_cny != null && tiers[0].price_cny === skus[0].price_cny && !skus[0].quantity_price_tiers?.length) {
      skus[0].quantity_price_tiers = tiers.map((tier) => ({ ...tier, eligibility: skus[0].price_source?.eligibility || tier.eligibility }));
      skus[0].minimum_quantity ??= tiers[0].minimum_quantity;
    }
    groups.forEach((group) => group.values.forEach((value) => { value.image = original1688Image(value.image, baseUrl); }));
    const simpleVerified = find("hasSku", "hasVariants") === false;
    const complete = skuData?.skus.length ? skuData.sku_extraction_complete && (groups.length > 0 || simpleVerified) : domSkus.length ? groups.length > 0 && domSkus.every((sku) => sku.attributes.length === groups.length) : simpleVerified && !groups.length;
    // The SKU panel's images are variant thumbnails, never the product gallery.
    const stateGallery = galleryNodes.flatMap((node) => [node.imageList, node.images]).find((value) => Array.isArray(value) && value.length);
    let gallery = options.frameContext ? [] : list(stateGallery).map((entry) => typeof entry === "string" ? entry : first(entry?.originalImageURI, entry?.imageUrl, entry?.fullPath)).filter(Boolean);
    const productAsset = (src) => {
      const asset = original1688Image(src, baseUrl);
      if (!asset) return null;
      const parsed = new URL(asset);
      return /(^|\.)alicdn\.com$/.test(parsed.hostname) && /\/(?:imgextra|bao\/uploaded|img\/ibank)\//.test(parsed.pathname) && /\.(?:jpe?g|png|webp)$/i.test(parsed.pathname) ? asset : null;
    };
    const lazyImage = (img) => {
      const sourceSet = (img.getAttribute('data-srcset') || img.getAttribute('srcset') || '').split(',').map((candidate) => candidate.trim().split(/\s+/)).filter(([src]) => src).sort((a, b) => (parseFloat(b[1]) || 0) - (parseFloat(a[1]) || 0));
      return [img.getAttribute('data-original'), img.getAttribute('data-origin'), img.getAttribute('data-lazy-src'), img.getAttribute('data-src'), sourceSet[0]?.[0], img.currentSrc, img.src].map(productAsset).find(Boolean);
    };
    documentRef.querySelectorAll('.detail-gallery img, .vertical-img img, [class*="gallery"] img, [class*="main-image"] img, [class*="main-img"] img, [class*="od-image"] img').forEach((img) => {
      if (options.frameContext || img.closest('[class*="sku"], [class*="spec"], [class*="recommend"], [class*="related"], .html-description')) return;
      const src = lazyImage(img);
      if (src) gallery.push(src);
    });
    // The observed description component and verified SKU panel belong to this offer,
    // and are independent of header/footer/profile images.
    // Description and all-img fallbacks used to mix color swatches into gallery.
    gallery = [...new Set(gallery.map((src) => original1688Image(src, baseUrl)).filter(Boolean))];
    const detailImages = options.frameContext ? [] : nodes.flatMap((node) => list(node.detailImages)).map((entry) => productAsset(typeof entry === 'string' ? entry : entry?.imageUrl)).filter(Boolean);
    if (!options.frameContext) {
      for (const img of documentRef.querySelectorAll('.html-description img, .detail-description img, #desc-lazyload-container img')) { const src = lazyImage(img); if (src) detailImages.push(src); }
      for (const root of documentRef.roots) if (root.host?.classList?.contains('html-description')) for (const img of root.querySelectorAll('img')) { const src = lazyImage(img); if (src) detailImages.push(src); }
    }
    const selectedSkuCandidate = url.searchParams.get('eSkuId') || url.searchParams.get('skuId') || url.searchParams.get('hotSaleSkuId');
    const selectedSkuId = /^\d+$/.test(selectedSkuCandidate || '') ? selectedSkuCandidate : null;
    const visible = (selector) => [...documentRef.querySelectorAll(selector)].some((node) => node.getClientRects().length > 0);
    const login = /(?:login|passport)\.1688\.com$/.test(url.hostname) || visible('input[type="password"]');
    const verification = visible('#nc_1_wrapper, #baxia-dialog-content, [id*="captcha"], [class*="captcha"]');
    const priceRegions = documentRef.querySelectorAllObserved(PRICE_REGIONS_1688).length;
    const frames = [...documentRef.querySelectorAll('iframe')].slice(0, 20).map((frame) => {
      let host = null; try { host = new URL(frame.src, baseUrl).hostname; } catch {}
      return { host, same_origin: (() => { try { return new URL(frame.src, baseUrl).origin === url.origin; } catch { return false; } })() };
    });
    const shadows = [...documentRef.querySelectorAll('*')].slice(0, 10000).filter((node) => node.shadowRoot);
    const reasons = {};
    if (documentRef.visibilityState === 'hidden') reasons.environment = 'TAB_HIDDEN_RENDERING_NOT_CONFIRMED';
    if (!title) reasons.title = candidateTitle ? 'COMPANY_NAME_REJECTED' : 'PRODUCT_TITLE_NOT_FOUND';
    if (!gallery.length && !documentRef.querySelector('meta[property="og:image"]')?.content) reasons.images = 'PRODUCT_IMAGES_NOT_FOUND_IN_DOCUMENT_OR_MATCHED_STATE';
    if (price == null && !range && !tiers.length && !skus.some((sku) => sku.price_cny != null)) reasons.price_cny = priceRegions ? (rawPrice == null ? 'PRICE_REGION_FOUND_NO_SCALAR_CANDIDATE' : 'PRICE_REGION_PRESENT_BUT_VALUE_UNRECOGNIZED') : 'PRICE_REGION_AND_MATCHED_STATE_PRICE_NOT_FOUND';
    if (price == null && !tiers.length && rendered.foreign_currency_observed) reasons.price_cny = 'SOURCE_DISPLAYS_FOREIGN_CURRENCY_CNY_NOT_VERIFIED';
    if (price == null && !tiers.length && rendered.unverified_currency_observed) reasons.price_cny = 'RENDERED_CURRENCY_UNRECOGNIZED_CNY_NOT_ASSUMED';
    if (!complete) reasons.skus = groups.length ? 'GROUPS_FOUND_WITHOUT_COMPLETE_VERIFIED_SKU_IDS' : 'SKU_STATE_AND_GROUPS_NOT_FOUND_VARIANTS_UNKNOWN';
    if (selectedSkuId && !skus.some((sku) => sku.sku_id === selectedSkuId)) reasons.selected_sku_id = 'REQUESTED_ESKUID_NOT_FOUND_IN_VERIFIED_SKUS';
    let domEvidence = null;
    if (!options.lightweight) {
      try { domEvidence = focused1688Evidence(documentRef); }
      catch (error) {
        domEvidence = { collection_error: 'DOM_EVIDENCE_CAPTURE_FAILED', error_name: String(error?.name || 'Error'),
          source_frames: [...String(error?.stack || '').matchAll(/sku-extractor\.js:\d+:\d+/g)].map((match) => match[0]).slice(0, 5),
          price_regions: [], open_shadow_root_count: documentRef.roots.length - 1 };
      }
    }
    return {
      diagnostics: {
        offer_id: offerId, requested_sku_id: selectedSkuId, ready_state: documentRef.readyState, visibility_state: documentRef.visibilityState,
        environment_limitations: documentRef.visibilityState === 'hidden' ? ['TAB_HIDDEN_RENDERING_NOT_CONFIRMED'] : [],
        dom_evidence: domEvidence,
        login_evidence: login, verification_evidence: verification,
        title_found: Boolean(title), title_corroborated_with_rendered_heading: Boolean(corroboratedHeading), price_region_count: priceRegions, eligible_price_region_count: documentRef.querySelectorAll(PRICE_REGIONS_1688).length, attribute_group_count: groups.length,
        embedded_script_count: documentRef.querySelectorAll('script').length, matched_state_nodes: nodes.length,
        observed_prices: rendered.observed_prices, state_currency: stateCurrency || null, state_prices_accepted: statePriceAllowed, price_value_type: typeof rawPrice, price_candidate_status: rawPrice == null ? (rendered.observed_prices.length ? 'observed_renderer_currency_checked' : 'no_scalar_candidate_read') : price != null ? 'scalar_recognized' : range ? 'range_recognized' : 'candidate_format_unrecognized', price_text_has_range: Boolean(range), image_list_count: gallery.length,
        main_product_nodes_received: pageStates.length,
        sku_mapping: skuData?.mapping_diagnostics || { adapter: '1688_document_sku_rows', row_count: domSkus.length },
        data_checkpoints: { matched_state: { product_nodes: nodes.length, sku_bundles: skuBundles.length },
          extracted: { sku_count: skus.length, priced_skus: skus.filter((sku) => sku.price_cny != null).length,
            stocked_skus: skus.filter((sku) => sku.stock != null).length, unmapped_sku_ids: skus.filter((sku) => sku.attributes.length !== groups.length).slice(0, 100).map((sku) => sku.sku_id),
            gallery_count: gallery.length, detail_image_count: new Set(detailImages).size, detail_image_observations: detailImages.length,
            detail_duplicate_count: detailImages.length - new Set(detailImages).size, tier_count: tiers.length } },
        adapters_attempted: ['1688_embedded_json', '1688_document_dom', ...(pageStates.length ? ['1688_main_runtime'] : [])],
        adapters_with_data: [...(nodes.length ? [pageStates.length ? 'matched_main_or_embedded_state' : 'matched_embedded_state'] : []), ...(title || gallery.length || domSkus.length || priceRegions ? ['document_dom_or_metadata'] : [])],
        iframe_count: frames.length, iframes: frames, open_shadow_root_count: shadows.length,
        shadow_product_region_count: shadows.reduce((count, node) => count + node.shadowRoot.querySelectorAll('[data-sku-id], [data-price], .price-now').length, 0),
        frame_contents_read: false, closed_shadow_roots_observable: false,
        missing_reasons: reasons, storage_product_used: false,
      },
      observed_prices: rendered.observed_prices,
      quantity_price_policy: quantityPolicy,
      moq_scope: ['offer', 'sku'].includes(find('moq_scope')) ? find('moq_scope') : 'unknown',
      service_options: list(find('serviceOptions', 'customizationOptions')),
      product_attributes: list(find('productAttributes')),
      selected_sku_id: skus.some((sku) => sku.sku_id === selectedSkuId) ? selectedSkuId : null,
      url: baseUrl, product_id: offerId, title: title || null,
      seller_name: sellerName,
      seller_url: text(find("shopUrl", "sellerUrl")),
      img: gallery[0] || (!options.frameContext ? original1688Image(documentRef.querySelector('meta[property="og:image"]')?.content, baseUrl) : null),
      gallery_images: gallery,
      detail_images: [...new Set(detailImages)],
      gallery_source: gallery.length ? (stateGallery?.length && !options.frameContext ? 'matched_product_state_and_gallery_dom' : 'product_gallery_dom') : 'gallery_not_found',
      images: gallery, price_cny: selectedSkuId && !skus.some((sku) => sku.sku_id === selectedSkuId) && !simpleVerified ? null : price ?? (tiers.length === 1 && tiers[0].minimum_quantity <= 1 ? tiers[0].price_cny : null),
      min_price_cny: rendered.min_price_cny ?? (range ? Number(range[1]) : tiers.length ? Math.min(...tiers.map((tier) => tier.price_cny)) : null),
      max_price_cny: rendered.max_price_cny ?? (range ? Number(range[2]) : tiers.length ? Math.max(...tiers.map((tier) => tier.price_cny)) : null),
      minimum_quantity: number(find("beginAmount", "minOrderQuantity", "minimumOrderQuantity")) ?? rendered.minimum_quantity ?? tiers[0]?.minimum_quantity ?? null,
      sales_unit: text(find("unit", "unitName")) || rendered.sales_unit || documentRef.querySelectorAll('.module-od-sku-selection th, .module-od-sku-selection [role="columnheader"]').map((node) => /价格|库存/.test(node.textContent) ? text(node.textContent).match(/[(（]\s*(双|件|个|箱|包|套)\s*[)）]/)?.[1] : null).find(Boolean) || null,
      attribute_groups: groups, skus,
      quantity_price_tiers: tiers.length ? tiers : (statePriceAllowed ? skuData?.quantity_price_tiers : []) || [],
      has_variants: groups.length > 0 || (skus.length > 0 && !simpleVerified) || Boolean(skuData?.has_variants) || domSkus.length > 0 || find("hasSku", "hasVariants") === true,
      sku_extraction_complete: Boolean(complete),
      extraction_source: pageStates.length ? "1688_main_runtime_and_document" : nodes.length ? "1688_document_state" : "1688_dom",
      field_sources: { state: nodes.length ? { product_id: offerId, source: pageStates.length ? "main_runtime_and_document_json" : "document_json", verification_status: "matched_offer_id" } : null,
        title: { product_id: offerId, source: stateTitle ? (pageStates.length ? 'matched_state_main_or_embedded' : 'matched_embedded_state') : 'product_dom', verification_status: title ? 'observed' : 'unavailable' },
        price: { product_id: offerId, source: statePrice != null ? (pageStates.length ? 'matched_state_main_or_embedded' : 'matched_embedded_state') : 'dom_or_metadata', verification_status: price != null || range || tiers.length ? 'observed' : 'unavailable' },
        dom: { product_id: offerId, source: "current_document", verification_status: "observed" } },
    };
  }

  globalThis.VietTrungSkuExtractor = Object.freeze({ normalizeContainer, normalize1688Container, resolve1688SkuPrices, bestFromStates, balancedValue, extract, extract1688, focused1688Evidence, openProductDocument, semantic });
})();
