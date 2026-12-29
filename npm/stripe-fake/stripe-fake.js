#!/usr/bin/env node
'use strict';

// Starts the program for this computer, which npm installed as an optional dependency.
const { spawn } = require('node:child_process');

const name = `stripe-fake-${process.platform}-${process.arch}`;
let program;
try {
  program = require.resolve(`${name}/stripe-fake`);
} catch {
  console.error(
    `stripe-fake has no program for ${process.platform} on ${process.arch}, or npm left out ${name}.\n` +
      'It runs on Linux and on Macs with Apple Silicon. Install it again without --omit=optional, or use the Composer package.',
  );
  process.exit(1);
}

const server = spawn(program, process.argv.slice(2), { stdio: 'inherit' });
for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
  process.on(signal, () => server.kill(signal));
}
server.on('error', (error) => {
  console.error(`stripe-fake did not start: ${error.message}`);
  process.exit(1);
});
server.on('exit', (code, signal) => process.exit(signal === null ? code : 0));
