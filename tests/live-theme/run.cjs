'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');

const origin = 'http://127.0.0.1/';
const suites = [
  ['PERF05', require('./reveal.cjs')],
  ['EDIT45', require('./editor.cjs')],
];

async function run() {
  assert.equal(process.argv.length, 3, 'Usage: node tests/live-theme/run.cjs <theme-root>');
  const root = path.resolve(process.argv[2]);
  const read = file => fs.readFileSync(path.join(root, file), 'utf8');
  const browser = await chromium.launch(process.env.YBH_EDGE === '1' ? {channel: 'msedge'} : {});
  try {
    console.log('Browser', browser.version());
    for (const [id, suite] of suites) {
      let count = 0;
      const check = (condition, label) => {
        assert.ok(condition, id + ' ' + label);
        count++;
        console.log('PASS', id, label);
      };
      async function pageFor(html, task, options = {}) {
        const context = await browser.newContext({
          viewport: {width: 390, height: 844}, hasTouch: true, isMobile: true,
          ...options, serviceWorkers: 'block',
        });
        try {
          const errors = [];
          await context.routeWebSocket('**/*', socket => socket.close());
          await context.route('**/*', route => {
            const request = route.request();
            if (request.url() === origin && request.resourceType() === 'document') {
              return route.fulfill({contentType: 'text/html; charset=utf-8', body: html});
            }
            errors.push('unexpected external request');
            return route.abort();
          });
          const page = await context.newPage();
          page.setDefaultTimeout(5000);
          page.on('pageerror', error => errors.push(error.message));
          await page.goto(origin);
          await task(page);
          assert.deepEqual(errors, [], id + ': unexpected page error or network access');
        } finally {
          await context.close();
        }
      }
      await suite({read, pageFor, check});
      console.log(id, count, 'checks passed');
    }
  } finally {
    await browser.close();
  }
}

run().catch(error => {
  console.error(error.message);
  process.exitCode = 1;
});
