import { existsSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { parseExplicitOrigins } from "../config/local-development.mjs";

const root = resolve(process.argv[2] || "build/customer-extension");
const manifest = JSON.parse(readFileSync(resolve(root, "manifest.json"), "utf8"));
const required = [manifest.background?.service_worker, ...(manifest.content_scripts || []).flatMap((entry) => entry.js || []), ...Object.values(manifest.icons || {})];
for (const file of required) if (!file || !existsSync(resolve(root, file))) throw new Error(`Customer Extension missing ${file}`);
if (!manifest.externally_connectable?.matches?.length || manifest.externally_connectable.matches.some((match) => /^\*|:\/\/\*/.test(match))) throw new Error("Customer Extension website origins must be explicit.");
const expectedOrigins = parseExplicitOrigins(process.env.CUSTOMER_EXTENSION_ORIGINS);
const expectedMatches = [...new Set(expectedOrigins.map((origin) => {
  const url = new URL(origin);
  return `${url.protocol}//${url.hostname}/*`;
}))];
if (JSON.stringify(manifest.externally_connectable.matches) !== JSON.stringify(expectedMatches)) {
  throw new Error(`Customer Extension manifest origins do not match: ${expectedMatches.join(", ")}`);
}
const allowedOriginsPath = resolve(root, "config/allowed-origins.js");
const allowedOriginsModule = await import(`${pathToFileURL(allowedOriginsPath).href}?validation=${Date.now()}`);
if (JSON.stringify(allowedOriginsModule.ALLOWED_WEBSITE_ORIGINS) !== JSON.stringify(expectedOrigins)) {
  throw new Error(`Customer Extension runtime origins do not match: ${expectedOrigins.join(", ")}`);
}
const background = readFileSync(resolve(root, manifest.background.service_worker), "utf8");
if (/graphql|sanctum|adminOrder|AUTH_TOKEN|Bearer\s/i.test(background)) throw new Error("Customer Extension background must not contain Staff/Admin authentication code.");
const buildInfo = JSON.parse(readFileSync(resolve(root, 'build-info.json'), 'utf8'));
if (!/^[a-f0-9]{20}$/.test(buildInfo.build_id) || buildInfo.version !== manifest.version) throw new Error('Build fingerprint or version is invalid.');
if (!readFileSync(resolve(root, 'shared/build-info.js'), 'utf8').includes(buildInfo.build_id)) throw new Error('Content build fingerprint differs.');
if (!readFileSync(resolve(root, 'config/build-info.js'), 'utf8').includes(buildInfo.build_id)) throw new Error('Background build fingerprint differs.');
for (const file of ['shared/1688-rendered-price.js', 'background/isolated-extraction.js', 'background/ali1688-main.js', 'background/ali1688-image-diagnostics.js', 'background/ali1688-frame-probe.js', 'background/diagnostics.js', 'diagnostics/popup.html', 'diagnostics/popup.js', 'diagnostics/popup.css']) {
  if (!existsSync(resolve(root, file))) throw new Error(`Diagnostic asset missing: ${file}`);
}
if (!background.includes('RUN_CURRENT_TAB')) throw new Error('Current-tab diagnostic handler missing.');
if (!readFileSync(resolve(root, 'diagnostics/popup.js'), 'utf8').includes('export_summary.complete')) throw new Error('Incomplete-run export guard missing.');
if (manifest.action?.default_popup !== 'diagnostics/popup.html') throw new Error('Diagnostic popup is not wired.');
console.log("Customer Extension manifest, origin allowlist, assets, and privilege boundary are valid.");
console.log(`Diagnostic popup and background/content build ${buildInfo.build_id} are consistent.`);
