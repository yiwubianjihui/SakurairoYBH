/* Read-only writing tools. All inputs are plain text. */
(() => {
  'use strict';
  const MAX_PARAGRAPHS = 2000;
  const MAX_PAIRS = 250000;
  const MAX_CHARS = 200000;

  function summaryResult(titleChanged, serverCount, localCount) {
    return {
      mode: 'summary',
      titleChanged,
      serverCount,
      localCount,
      rows: [],
    };
  }

  function charsWithinBudget(server, local) {
    let total = server.title.length + local.title.length;
    if (total > MAX_CHARS) return false;

    const serverParagraphs = server.paragraphs;
    for (let i = 0; i < serverParagraphs.length; i += 1) {
      total += serverParagraphs[i].length;
      if (total > MAX_CHARS) return false;
    }

    const localParagraphs = local.paragraphs;
    for (let j = 0; j < localParagraphs.length; j += 1) {
      total += localParagraphs[j].length;
      if (total > MAX_CHARS) return false;
    }

    return true;
  }

  function compareDrafts(server, local) {
    const serverParagraphs = server.paragraphs;
    const localParagraphs = local.paragraphs;
    const serverCount = serverParagraphs.length;
    const localCount = localParagraphs.length;
    const titleChanged = server.title !== local.title;

    if (
      serverCount > MAX_PARAGRAPHS ||
      localCount > MAX_PARAGRAPHS ||
      serverCount * localCount > MAX_PAIRS ||
      !charsWithinBudget(server, local)
    ) {
      return summaryResult(titleChanged, serverCount, localCount);
    }

    // Suffix LCS matrix. Break ties by emitting removals first.
    const width = localCount + 1;
    const dp = new Int32Array((serverCount + 1) * width);

    for (let i = serverCount - 1; i >= 0; i -= 1) {
      const row = i * width;
      const nextRow = row + width;
      const serverText = serverParagraphs[i];
      for (let j = localCount - 1; j >= 0; j -= 1) {
        if (serverText === localParagraphs[j]) {
          dp[row + j] = dp[nextRow + j + 1] + 1;
        } else {
          const skipServer = dp[nextRow + j];
          const skipLocal = dp[row + j + 1];
          dp[row + j] = skipServer >= skipLocal ? skipServer : skipLocal;
        }
      }
    }

    const rows = [];
    let i = 0;
    let j = 0;

    while (i < serverCount && j < localCount) {
      if (serverParagraphs[i] === localParagraphs[j]) {
        rows.push(['same', i, j]);
        i += 1;
        j += 1;
      } else if (dp[(i + 1) * width + j] >= dp[i * width + j + 1]) {
        rows.push(['remove', i, null]);
        i += 1;
      } else {
        rows.push(['add', null, j]);
        j += 1;
      }
    }
    while (i < serverCount) {
      rows.push(['remove', i, null]);
      i += 1;
    }
    while (j < localCount) {
      rows.push(['add', null, j]);
      j += 1;
    }

    return {
      mode: 'exact',
      titleChanged,
      serverCount,
      localCount,
      rows,
    };
  }

  const HAN_RE = /\p{Unified_Ideograph}/u;

  function isIgnored(cp) {
    if (cp === 0x20 || (cp >= 0x09 && cp <= 0x0d)) return true;
    if (cp < 0x80) return false;
    return (
      cp === 0xa0 ||
      cp === 0x1680 ||
      (cp >= 0x2000 && cp <= 0x200a) ||
      cp === 0x2028 ||
      cp === 0x2029 ||
      cp === 0x202f ||
      cp === 0x205f ||
      cp === 0x3000 ||
      cp === 0x200b ||
      cp === 0xfeff
    );
  }

  function isHan(cp) {
    if (cp === 0x3007) return true;
    if (cp < 0x3400) return false;
    return HAN_RE.test(String.fromCodePoint(cp));
  }

  function scan(text) {
    let chars = 0;
    let han = 0;
    for (let i = 0; i < text.length; ) {
      const cp = text.codePointAt(i);
      i += cp > 0xffff ? 2 : 1;
      if (isIgnored(cp)) continue;
      chars += 1;
      if (isHan(cp)) han += 1;
    }
    return { chars, han, minutes: Math.ceil(chars / 400) };
  }

  function writingStats(text, selectedText) {
    const full = scan(typeof text === 'string' ? text : '');
    const selection =
      typeof selectedText === 'string' && selectedText !== ''
        ? scan(selectedText)
        : null;
    return { full, selection };
  }

  window.YBHManuscript = Object.freeze({compareDrafts, writingStats});
})();
