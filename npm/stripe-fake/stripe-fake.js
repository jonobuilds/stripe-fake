#!/usr/bin/env node
'use strict';

// Starts the program for this computer.
const { spawn } = require('node:child_process');
const { find } = require('./program.js');

let program;
try {
  program = find();
} catch (error) {
  console.error(error.message);
  process.exit(1);
}

// On Windows, a program goes on when the one that started it is stopped. So this one holds the other end of its input, which closes with it.
const holds = process.platform === 'win32' && !process.argv.includes('--stop-with-stdin');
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
