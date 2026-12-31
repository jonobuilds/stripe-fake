'use strict';

const { spawn } = require('node:child_process');
const { request } = require('node:http');
const { createInterface } = require('node:readline');
const { find } = require('./program.js');

/** @type {Promise<string> | undefined} */
let running;

/** The address of the server, which starts once for each process. */
exports.address = () => {
  const url = process.env.STRIPE_FAKE_URL;
  return url ? Promise.resolve(url.replace(/\/+$/, '')) : (running ??= start());
};

const start = () =>
  new Promise((resolve, reject) => {
    // It stops when the other end of its input closes: when this process is over, however it ends.
    const server = spawn(find(), ['--port=0', '--stop-with-stdin'], { stdio: ['pipe', 'pipe', 'inherit'] });
    server.on('error', (error) => reject(new Error(`stripe-fake did not start: ${error.message}`)));
    server.on('exit', (code) => reject(new Error(`stripe-fake stopped with code ${code}.`)));
    createInterface({ input: server.stdout }).once('line', (line) => {
      const url = line.match(/http:\/\/\S+/)?.[0];
      // Nothing about the server keeps this process going.
      for (const part of [server, server.stdin, server.stdout]) part.unref();
      url ? resolve(url) : reject(new Error(`stripe-fake did not start. It said: ${line}`));
    });
  });

/** Sends a request to the fake itself. This is not fetch, which a test may have replaced and jsdom does not have. */
exports.send = (url, key, method, path, body) =>
  new Promise((resolve, reject) => {
    const sent = body === undefined ? '' : JSON.stringify(body);
    const headers = { Authorization: `Bearer ${key}`, 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(sent) };
    request(new URL(path, url), { method, headers, agent: false }, (response) => {
      let text = '';
      response.setEncoding('utf8');
      response.on('data', (part) => (text += part));
      response.on('error', reject);
      response.on('end', () => {
        try {
          const answer = JSON.parse(text);
          answer.error ? reject(new Error(`stripe-fake: ${answer.error.message}`)) : resolve(answer);
        } catch {
          reject(new Error(`stripe-fake did not answer ${method} ${path} with JSON: ${text}`));
        }
      });
    })
      .on('error', (error) => reject(new Error(`stripe-fake did not answer ${method} ${path}: ${error.message}`)))
      .end(sent);
  });
