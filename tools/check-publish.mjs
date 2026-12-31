// Says which versions the workflow publish.yml would publish, and stops when it could not finish.
//
//   node tools/check-publish.mjs
import { appendFileSync, readFileSync } from 'node:fs';

const read = (file) => readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');
const problems = [];

// The versions that a registry has, or null when it does not know the package.
async function versions(url, parse) {
  const response = await fetch(url, { headers: { 'User-Agent': 'stripe-fake-publish' } });
  if (response.status === 404) return null;
  if (!response.ok) throw new Error(`${url} answered ${response.status}.`);
  return parse(await response.text());
}

const main = JSON.parse(read('npm/stripe-fake/package.json'));
const rows = [];
for (const name of [...Object.keys(main.optionalDependencies), main.name]) {
  const wanted = main.optionalDependencies[name] ?? main.version;
  if (wanted !== main.version) problems.push(`stripe-fake ${main.version} asks for ${name} ${wanted}. Give both the same version.`);
  const found = await versions(`https://registry.npmjs.org/${name.replace('/', '%2f')}`, (body) => Object.keys(JSON.parse(body).versions ?? {}));
  if (found === null) problems.push(`${name} is not on npm yet. Publish its first version by hand, as CONTRIBUTING.md explains.`);
  rows.push({ registry: 'npm', name, version: main.version, isNew: !found?.includes(main.version) });
}

const crate = Object.fromEntries(['name', 'version'].map((key) => [key, read('rust/stripe-fake/Cargo.toml').match(new RegExp(`^${key} = "(.+)"`, 'm'))[1]]));
const found = await versions('https://index.crates.io/st/ri/stripe-fake', (body) => body.trim().split('\n').map((line) => JSON.parse(line).vers));
rows.push({ registry: 'crates.io', ...crate, isNew: !found?.includes(crate.version) });

// PyPI and RubyGems also take the first version of a package from the workflow, when a pending publisher waits for it.
const python = read('python/stripe-fake/pyproject.toml').match(/^version = "(.+)"/m)[1];
const onPypi = await versions('https://pypi.org/pypi/stripe-fake/json', (body) => Object.keys(JSON.parse(body).releases));
rows.push({ registry: 'PyPI', name: 'stripe-fake', version: python, isNew: !onPypi?.includes(python) });

const ruby = read('ruby/stripe-fake/stripe-fake.gemspec').match(/^ {2}spec\.version = "(.+)"/m)[1];
const onRubyGems = await versions('https://rubygems.org/api/v1/versions/stripe-fake.json', (body) => JSON.parse(body).map((version) => version.number));
rows.push({ registry: 'RubyGems', name: 'stripe-fake', version: ruby, isNew: !onRubyGems?.includes(ruby) });

const isNew = (registry) => rows.some((row) => row.registry === registry && row.isNew);
if (!rows.some((row) => row.isNew)) problems.push('Every version is published already. Raise the version first.');

const summary = [
  '| Registry | Package | Version | |',
  '| --- | --- | --- | --- |',
  ...rows.map((row) => `| ${row.registry} | ${row.name} | ${row.version} | ${row.isNew ? '**to publish**' : 'published already'} |`),
  '',
].join('\n');
console.log(summary);
if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, summary);
if (process.env.GITHUB_OUTPUT) appendFileSync(process.env.GITHUB_OUTPUT, `npm=${isNew('npm')}\nrust=${isNew('crates.io')}\npython=${isNew('PyPI')}\nruby=${isNew('RubyGems')}\n`);
for (const problem of problems) console.log(`${process.env.GITHUB_ACTIONS ? '::error::' : ''}${problem}`);
process.exitCode = problems.length > 0 ? 1 : 0;
