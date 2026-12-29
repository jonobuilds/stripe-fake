// Puts a packed program in the npm package for one kind of computer.
//
//   node tools/build-npm.mjs darwin-arm64 <program> <notices> <folder>
import { chmodSync, copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const [target, program, notices, folder] = process.argv.slice(2);
const main = JSON.parse(readFileSync(new URL('../npm/stripe-fake/package.json', import.meta.url), 'utf8'));
const name = `stripe-fake-${target}`;
if (!folder || !(name in main.optionalDependencies)) {
  console.error(`Usage: node tools/build-npm.mjs <${Object.keys(main.optionalDependencies).map((each) => each.slice(12)).join('|')}> <program> <notices> <folder>`);
  process.exit(1);
}

const [os, cpu] = target.split('-');
const file = os === 'win32' ? 'stripe-fake.exe' : 'stripe-fake';
mkdirSync(folder, { recursive: true });
copyFileSync(program, join(folder, file));
for (const [name, file] of [['LICENSE', new URL('../LICENSE', import.meta.url)], ['LICENSE-stripe-php', new URL('../vendor/stripe/stripe-php/LICENSE', import.meta.url)], ['NOTICES', notices]]) {
  copyFileSync(file, join(folder, name));
}
chmodSync(join(folder, file), 0o755);
writeFileSync(join(folder, 'package.json'), `${JSON.stringify({
  name,
  version: main.version,
  description: `The program of stripe-fake for ${target}.`,
  license: 'SEE LICENSE IN NOTICES',
  repository: main.repository,
  os: [os],
  cpu: [cpu],
  files: [file, 'LICENSE-stripe-php', 'NOTICES'],
  preferUnplugged: true,
}, null, 2)}\n`);
writeFileSync(join(folder, 'README.md'), `The program of [stripe-fake](https://www.npmjs.com/package/stripe-fake) for ${target}. Install that package instead of this one.\n`);
