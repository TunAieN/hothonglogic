import { cpSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { resolve, relative } from 'node:path';
const root = resolve(import.meta.dirname, '..');
const src = resolve(root, 'extension-src');
// Pure extraction functions only. No Customer worker, auth, storage or protocol.
const modules = ['ali1688-main.js', 'ali1688-frame-probe.js', 'isolated-extraction.js'];
mkdirSync(resolve(src, 'admin-core'), { recursive: true });
const core = createHash('sha256');
for (const name of modules) {
    const data = readFileSync(resolve(root, 'customer-extension-src/background', name));
    core.update(name);
    core.update(data);
    writeFileSync(resolve(src, 'admin-core', name), data);
}
for (const name of ['shared/1688-rendered-price.js', 'shared/sku-extractor.js', 'shared/product-contract.js', 'content/scraper.js']) {
    core.update(name);
    core.update(readFileSync(resolve(src, name)));
}
const fingerprint = core.digest('hex');
const hash = createHash('sha256');
function walk(dir) {
    for (const entry of readdirSync(dir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
        const file = resolve(dir, entry.name);
        if (entry.isDirectory())
            walk(file);
        else if (!['config/build-info.js', 'build-info.json'].includes(relative(src, file).replaceAll('\\', '/'))) {
            hash.update(relative(src, file));
            hash.update(readFileSync(file));
        }
    }
}
walk(src);
const info = { version: JSON.parse(readFileSync(resolve(src, 'manifest.json'))).version, build_id: hash.digest('hex').slice(0, 20), shared_core_fingerprint: fingerprint, built_at: new Date().toISOString() };
writeFileSync(resolve(src, 'config/build-info.js'), `export const BUILD_INFO = Object.freeze(${JSON.stringify(info)});\n`);
writeFileSync(resolve(src, 'build-info.json'), JSON.stringify(info, null, 2));
const output = resolve(root, 'build/admin-extension');
mkdirSync(output, { recursive: true });
cpSync(src, output, { recursive: true });
console.log(JSON.stringify({ output, ...info }, null, 2));
