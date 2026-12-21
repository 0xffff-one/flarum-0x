/*
 * This file is part of MathRen.
 *
 * Original Copyright Khan Academy. Licensed under the MIT License.
 * See license text at https://github.com/KaTeX/KaTeX/blob/master/LICENSE.
 */

import mapMarkdownText from './markdownCode.js';
import splitAtDelimiters from './splitAtDelimiters.js';

export default function delimiterReplacer(text, options) {
  return mapMarkdownText(text, (plain) =>
    splitAtDelimiters(plain, options.splitAtDelimiters)
      .map((part) => {
        if (part.type === 'text') return part.data;
        const delimiter = part.display
          ? part.ascii
            ? options.primaryBlockAsciiMathDelimiter
            : options.primaryBlockDelimiter
          : part.ascii
          ? options.primaryInlineAsciiMathDelimiter
          : options.primaryInlineDelimiter;
        return delimiter ? delimiter.left + part.data + delimiter.right : part.rawData;
      })
      .join('')
  );
}
