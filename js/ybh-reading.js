(function () {
  'use strict';

  var key = 'ybh:reading-large';

  function init() {
    document.querySelectorAll('[data-ybh-reading][hidden]').forEach(function (panel) {
      var article = panel.nextElementSibling;
      while (article && article.tagName !== 'ARTICLE') { article = article.nextElementSibling; }
      var content = article && article.querySelector('.entry-content');
      if (!content) { return; }

      var text = content.innerText.trim();
      panel.lang = document.documentElement.lang;
      content.prepend(panel);
      var eastAsian = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Hangul}]/gu;
      var characters = (text.match(eastAsian) || []).length;
      var words = (text.replace(eastAsian, ' ').match(/[\p{L}\p{N}]+/gu) || []).length;
      var time = panel.querySelector('[data-reading-time]');
      if (characters || words) {
        var minutes = Math.max(1, Math.ceil(characters / 450 + words / 220));
        time.textContent = time.dataset.readingTime.replace('%d', String(minutes));
      }

      var button = panel.querySelector('button');
      var large = false;
      try { large = localStorage.getItem(key) === '1'; } catch (e) {}

      function apply() {
        content.classList.remove('fx-reading-large');
        if (large) {
          var base = parseFloat(getComputedStyle(content.querySelector('p') || content).fontSize);
          content.style.setProperty('--fx-reading-size', (base * 1.22) + 'px');
          content.classList.add('fx-reading-large');
        }
        button.setAttribute('aria-pressed', String(large));
      }

      button.addEventListener('click', function () {
        large = !large;
        apply();
        try { localStorage.setItem(key, large ? '1' : '0'); } catch (e) {}
      });
      apply();
      panel.hidden = false;
    });
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
  else { init(); }
  document.addEventListener('pjax:complete', init);
})();
