'use strict';

const assert = require('node:assert/strict');
const types = [
  'post-list-thumb', 'bento-item', 'ybh-sc-card', 'ybh-sc-col',
  'ybh-sc-feed-item', 'fes-title', 'main-title', 'stat-capsule',
];
const cards = n => Array.from({length: n}, (_, i) =>
  '<article class="' + types[i % types.length] + '">合成卡片</article>').join('');

function visible(n) {
  const elements = [...document.querySelectorAll('article')];
  return elements.length === n && elements.every(el =>
    el.classList.contains('post-list-show') && getComputedStyle(el).opacity === '1');
}

module.exports = async function testReveal({read, pageFor, check}) {
  // Read literal code from the checkout without executing arbitrary PHP in CI.
  const php = read('inc/ybh/reveal-guard.php');
  const js = php.match(/\$js\s*=\s*<<<\s*'JS'\s*\r?\n([\s\S]*?)\r?\nJS;/);
  const css = php.match(/<style id="ybh-reveal-guard-css">([\s\S]*?)<\/style>/);
  assert.ok(js && css, 'PERF05: missing reveal guard script or stylesheet');
  const style = css[1].replace(/'\s*\.\s*'/g, '');
  const html = n => '<!doctype html><meta name="viewport" content="width=device-width">' +
    '<style>article{opacity:0;height:90px}.post-list-show{opacity:1!important;animation-name:fixture}' +
    style + '</style><body><section id="deck">' + cards(n) + '</section>';
  const start = page => page.addScriptTag({content: js[1]});

  await pageFor(html(8), async page => {
    await start(page);
    await page.waitForFunction(() => document.querySelector('article.post-list-show'));
    check(await page.evaluate(() => document.querySelector('article').style.getPropertyValue('--ybh-d') === '0ms'),
      'first card animates on entry');
    await page.evaluate(() => document.querySelector('#deck').insertAdjacentHTML(
      'afterbegin', '<article id="inserted" class="ybh-sc-card">新增</article>'));
    await page.waitForFunction(() => document.querySelector('#inserted.post-list-show'));
    check(await page.locator('#inserted').isVisible(), 'inserted card observed at subtree root');
  });

  await pageFor(html(8), async page => {
    await page.evaluate(() => { window.IntersectionObserver = undefined; });
    await start(page);
    check(await page.evaluate(visible, 8), 'initial content available without IntersectionObserver');
    await page.evaluate(markup => {
      document.querySelector('#deck').innerHTML = '<section>' + markup + '</section>';
    }, cards(15));
    check(await page.evaluate(visible, 15), 'added subtree available without IntersectionObserver');
    await page.evaluate(() => document.querySelector('article').classList.remove('post-list-show'));
    check(!await page.evaluate(visible, 15), 'negative control detects a hidden card');
  });

  await pageFor(html(8), async page => {
    await start(page);
    check(await page.evaluate(visible, 8), 'reduced motion shows cards immediately');
    check(await page.evaluate(() => [...document.querySelectorAll('article')].every(el =>
      getComputedStyle(el).animationName === 'none' && el.classList.contains('ybh-reveal-still'))),
      'reduced motion suppresses animations');
  }, {reducedMotion: 'reduce'});

  const stall = () => {
    window.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
  };
  await pageFor(html(14), async page => {
    await page.evaluate(stall);
    await start(page);
    check(!await page.evaluate(visible, 14), 'non-firing observer leaves pending work');
    await page.emulateMedia({reducedMotion: 'reduce'});
    await page.waitForFunction(visible, 14);
    check(await page.evaluate(visible, 14), 'motion preference change releases pending cards');
  });

  await pageFor(html(32), async page => {
    // Virtual time tests DOM transitions and deadlines, not the CI runner's frame rate.
    await page.clock.install({time: 1000000});
    await page.clock.pauseAt(1001000);
    await page.evaluate(stall);
    await start(page);
    await page.clock.runFor(4000);
    const shown = await page.locator('article.post-list-show').count();
    check(shown > 0 && shown < 32, 'offscreen cards reveal in batches');
    await page.clock.runFor(4000);
    check(await page.evaluate(visible, 32), 'all initial cards visible by eight seconds');

    for (const event of ['pjax:success', 'pjax:complete', 'popstate']) {
      await page.evaluate(({event, markup}) => {
        document.querySelector('#deck').innerHTML = markup;
        (event === 'popstate' ? window : document).dispatchEvent(new Event(event));
      }, {event, markup: cards(14)});
      await page.clock.runFor(1700);
      check(await page.evaluate(visible, 14), event + ' static recovery');
    }
    await page.evaluate(markup => {
      document.querySelector('#deck').innerHTML = markup;
      document.dispatchEvent(new Event('pjax:complete'));
    }, cards(120));
    await page.clock.runFor(2501);
    check(await page.evaluate(visible, 120) &&
      await page.evaluate(() => document.body.classList.contains('ybh-reveal-fallback')),
      'two and a half second fallback releases 120 stalled cards');
  });
};
