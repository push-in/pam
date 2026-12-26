// Prints the size of resources/dist (raw and gzip -9, per file and total) and, with
// --budget, fails when the gzip total of the JS and CSS exceeds `sizeBudget.gzipBytes`
// from package.json. Used by `npm run build` and the nimbus-admin-ui workflow.
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';

const ui = fileURLToPath(new URL('..', import.meta.url));
const dist = join(ui, '../resources/dist');
const budget = JSON.parse(readFileSync(join(ui, 'package.json'), 'utf8')).sizeBudget?.gzipBytes ?? Infinity;

function files(directory) {
    return readdirSync(directory)
        .sort()
        .flatMap((name) => {
            const path = join(directory, name);
            return statSync(path).isDirectory() ? files(path) : [path];
        });
}

const kb = (bytes) => (bytes / 1024).toFixed(1).padStart(8) + ' KB';
let raw = 0;
let gzip = 0;
let shipped = 0;
console.log('file'.padEnd(48) + '     raw'.padStart(11) + '    gzip'.padStart(11));
for (const path of files(dist)) {
    const content = readFileSync(path);
    const compressed = gzipSync(content, { level: 9 }).length;
    const name = relative(dist, path);
    console.log(name.padEnd(48) + kb(content.length) + kb(compressed));
    raw += content.length;
    gzip += compressed;
    if (/\.(js|css)$/.test(name)) {
        shipped += compressed;
    }
}
console.log('total'.padEnd(48) + kb(raw) + kb(gzip));
console.log(`JS + CSS gzip: ${shipped} bytes (budget ${budget} bytes)`);
if (process.argv.includes('--budget') && shipped > budget) {
    console.error(`Bundle over budget by ${shipped - budget} bytes.`);
    process.exit(1);
}
