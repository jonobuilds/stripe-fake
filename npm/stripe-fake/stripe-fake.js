#!/usr/bin/env node
'use strict';

// Starts the program for this computer, which npm installed as an optional dependency.
const { spawn } = require('node:child_process');

const isWindows = process.platform === 'win32';
const target = `${process.platform}-${process.arch}`;
// npm refused the first of these names without a scope, so newer packages have one.
const name = `${['win32-x64', 'darwin-x64'].includes(target) ? '@jonobuilds/' : ''}stripe-fake-${target}`;
let program;
try {
  program = require.resolve(`${name}/stripe-fake${isWindows ? '.exe' : ''}`);
} catch {
  console.error(
    `stripe-fake has no program for ${process.platform} on ${process.arch}, or npm left out ${name}.\n` +
      'It runs on Linux, on Macs, and on Windows with an x64 processor. Install it again without --omit=optional, or use the Composer package.',
  );
  process.exit(1);
}

// On Windows, a program goes on when the one that started it is stopped. So this one holds the other end of its input, which closes with it.
const holds = isWindows && !process.argv.includes('--stop-with-stdin');
const server = spawn(program, [...process.argv.slice(2), ...(holds ? ['--stop-with-stdin'] : [])], {
  stdio: [holds ? 'pipe' : 'inherit', 'inherit', 'inherit'],
});
for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
  process.on(signal, () => server.kill(signal));
}
server.on('error', (error) => {
  console.error(`stripe-fake did not start: ${error.message}`);
  process.exit(1);
});
server.on('exit', (code, signal) => process.exit(signal === null ? code : 0));
