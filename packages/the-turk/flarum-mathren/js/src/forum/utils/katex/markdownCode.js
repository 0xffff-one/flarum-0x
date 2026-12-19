// A backtick run closes only an equally long run. Index the next possible
// closer once so unmatched openers don't repeatedly scan the paragraph.
function inline(text, transform) {
  const ticks = Array.from(text.matchAll(/`+/g));
  const next = new Map();
  for (let i = ticks.length - 1; i >= 0; i--) {
    const run = ticks[i];
    run.close = next.get(run[0].length);
    run.escapedClose = next.get(run[0].length - 1);
    next.set(run[0].length, i);
  }

  let start = 0;
  let result = '';
  for (let i = 0; i < ticks.length; i++) {
    const run = ticks[i];
    let pos = run.index;
    let slash = pos;
    while (slash > 0 && text[slash - 1] === '\\') slash--;
    if ((pos - slash) % 2) {
      // The first backtick is escaped outside code. Any remainder may open a span.
      pos++;
      run.close = run.escapedClose;
    }
    if (run.close == null) continue;
    const end = ticks[run.close];
    result += transform(text.slice(start, pos));
    start = end.index + end[0].length;
    result += text.slice(pos, start);
    i = run.close;
  }
  return result + transform(text.slice(start));
}

// Block parsing precedes inline parsing. Keep every original byte of a code
// span or fence, including its delimiters, info string and line endings.
export default function mapMarkdownText(text, transform) {
  let result = '';
  let start = 0;
  let fence;
  for (const match of text.matchAll(/[^\r\n]*(?:\r\n?|\n|$)/g)) {
    const line = match[0].replace(/[\r\n]+$/, '');
    const end = match.index + match[0].length;
    if (fence) {
      if (fence.test(line)) {
        result += text.slice(start, end);
        start = end;
        fence = null;
      }
      continue;
    }

    const open = /^ {0,3}(`{3,}|~{3,})(.*)$/.exec(line);
    if (open && !(open[1][0] === '`' && open[2].includes('`'))) {
      result += inline(text.slice(start, match.index), transform);
      start = match.index;
      fence = new RegExp('^ {0,3}' + open[1][0] + '{' + open[1].length + ',}[ \\t]*$');
    } else if (/^[ \t]*$/.test(line)) {
      result += inline(text.slice(start, end), transform);
      start = end;
    }
  }
  return result + (fence ? text.slice(start) : inline(text.slice(start), transform));
}
