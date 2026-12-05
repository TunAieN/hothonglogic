import { cpSync, existsSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from "node:fs";
import { createHash } from "node:crypto";
import { resolve, relative } from "node:path";
import { parseExplicitOrigins } from "../config/local-development.mjs";

const root = resolve(import.meta.dirname, "..");
const source = resolve(root, "customer-extension-src");
const output = resolve(root, process.env.CUSTOMER_EXTENSION_OUTPUT || "build/customer-extension");
const origins = parseExplicitOrigins(process.env.CUSTOMER_EXTENSION_ORIGINS);

if (existsSync(output)) rmSync(output, { recursive: true, force: true });
mkdirSync(output, { recursive: true });
cpSync(source, output, { recursive: true });
for (const directory of ["shared", "content", "icons"]) mkdirSync(resolve(output, directory), { recursive: true });
cpSync(resolve(root, "extension-src/shared/product-contract.js"), resolve(output, "shared/product-contract.js"));
cpSync(resolve(root, "extension-src/shared/1688-rendered-price.js"), resolve(output, "shared/1688-rendered-price.js"));
cpSync(resolve(root, "extension-src/shared/sku-extractor.js"), resolve(output, "shared/sku-extractor.js"));
cpSync(resolve(root, "extension-src/content/scraper.js"), resolve(output, "content/scraper.js"));
cpSync(resolve(root, "extension-src/content/content.js"), resolve(output, "content/content.js"));
for (const size of [16, 48, 128]) cpSync(resolve(root, `extension-src/icons/icon${size}.png`), resolve(output, `icons/icon${size}.png`));

const manifestPath = resolve(output, "manifest.json");
const manifest = JSON.parse(readFileSync(manifestPath, "utf8"));
manifest.content_scripts[0].js.unshift("shared/build-info.js");
const hash = createHash("sha256");
const fingerprint = (directory) => {
  for (const entry of readdirSync(directory, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
    const path = resolve(directory, entry.name);
    if (entry.isDirectory()) fingerprint(path);
    else { hash.update(relative(root, path)); hash.update(readFileSync(path)); }
  }
};
fingerprint(source);
for (const file of ["shared/1688-rendered-price.js", "shared/sku-extractor.js", "shared/product-contract.js", "content/scraper.js", "content/content.js"]) hash.update(readFileSync(resolve(root, "extension-src", file)));
hash.update(JSON.stringify(origins));
const buildInfo = { version: manifest.version, build_id: hash.digest("hex").slice(0, 20), built_at: new Date().toISOString(), expected_directory: output };
writeFileSync(resolve(output, "config/build-info.js"), `export const BUILD_INFO = Object.freeze(${JSON.stringify(buildInfo)});\n`);
writeFileSync(resolve(output, "shared/build-info.js"), `globalThis.VietTrungContentBuild = Object.freeze(${JSON.stringify(buildInfo)});\n`);
writeFileSync(resolve(output, "build-info.json"), JSON.stringify(buildInfo, null, 2) + "\n");
manifest.externally_connectable.matches = [...new Set(origins.map((origin) => {
  const url = new URL(origin);
  return `${url.protocol}//${url.hostname}/*`;
}))];
writeFileSync(manifestPath, `${JSON.stringify(manifest, null, 2)}\n`);
writeFileSync(resolve(output, "config/allowed-origins.js"), `export const ALLOWED_WEBSITE_ORIGINS = Object.freeze(${JSON.stringify(origins)});\n`);
console.log(`Customer Extension built at ${output} for ${origins.join(", ")}`);
