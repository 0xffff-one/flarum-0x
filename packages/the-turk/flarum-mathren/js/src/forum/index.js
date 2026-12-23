/*
 * This file is part of MathRen.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

import { extend, override } from 'flarum/common/extend';

import app from 'flarum/common/app';

import addCopyListener from './addCopyListener';
import addPostQuoteButton from './addPostQuoteButton';
import addTextEditorButton from './addTextEditorButton';
import delimiterReplacer from './utils/katex/delimiterReplacer';
import getPrimaryDelimiters from './utils/katex/getPrimaryDelimiters';
import { eachFlarumComposer } from './utils/getFlarumComposers';

app.initializers.add(
  'the-turk-mathren',
  () => {
    let cssRequested = false;
    const loadKatexCss = () => {
      if (cssRequested) return true;
      const cssUrl = app.forum?.attribute('mathren.katex_css_url');
      if (!cssUrl) return false;
      cssRequested = true;
      if (document.querySelector('link[data-mathren-katex-css]')) return true;
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = cssUrl;
      link.dataset.mathrenKatexCss = 'true';
      document.head.appendChild(link);
      return true;
    };
    const formulaSelector = '.katex, .mathren-block, .mathren-inline';
    if (!document.querySelector(formulaSelector) || !loadKatexCss()) {
      const observer = new MutationObserver((records) => {
        if (
          document.querySelector(formulaSelector) ||
          records.some((record) =>
            Array.from(record.addedNodes).some(
              (node) => node.nodeType === 1 && (node.matches?.(formulaSelector) || node.querySelector?.(formulaSelector))
            )
          )
        ) {
          if (loadKatexCss()) {
            observer.disconnect();
          }
        }
      });
      if (document.body) {
        observer.observe(document.body, { childList: true, subtree: true });
      }
    }
    const replaceDelimiters = (text, reverse = false) => delimiterReplacer(text, delimiterReplacerOptions(reverse));

    /**
     * Options those will be used in `delimiterReplacer()` function.
     *
     * @param reverse True if we're replacing delimiters from
     *                BBCode `[math]...[/math]` to aliases `$$...$$`.
     *
     * @return { Object }
     **/
    const delimiterReplacerOptions = (reverse = false) => {
      const primaryDelimiters = getPrimaryDelimiters.bind(this, app.forum, !reverse)();
      const bbDelimiters = app.forum.attribute('mathren.bbcode_delimiters');
      const explicitBBDelimiters = app.forum.attribute('mathren.explicit_bbcode_delimiters');
      const aliasDelimiters = app.forum.attribute('mathren.alias_delimiters');
      const splitAtDelimiters = reverse ? bbDelimiters.concat(explicitBBDelimiters) : aliasDelimiters;

      let options = {
        primaryBlockDelimiter: primaryDelimiters.block,
        primaryInlineDelimiter: primaryDelimiters.inline,
        splitAtDelimiters,
      };

      if (app.forum.attribute('mathren.allow_asciimath')) {
        options['primaryBlockAsciiMathDelimiter'] = primaryDelimiters.block_asciimath;
        options['primaryInlineAsciiMathDelimiter'] = primaryDelimiters.inline_asciimath;
      }

      return options;
    };

    /**
     * Show a quote button when post text is selected.
     *
     * We have to run KaTeX's copy-tex plugin on the selected post
     * for returning the source of KaTeX expression when the user clicks
     * the "Quote" button (which comes with the `flarum/mentions` extension).
     * To achieve that, we need to modify the extension's `selectedText` function.
     * Doing that from another extension seems not possible at the moment, so
     * all we do is replicate its "Quote" button functions and showing our
     * button instead of theirs.
     **/
    addPostQuoteButton();

    // Add text editor buttons.
    addTextEditorButton();

    // Hook into global copy handler to modify behavior on `.katex` elements.
    addCopyListener();

    // Never rewrite rendered code nodes. Even literal BBCode can be a code sample.
    if (window.s9e?.TextFormatter) {
      override(s9e.TextFormatter, 'preview', function (original, preview, ...args) {
        return original(replaceDelimiters(preview), ...args);
      });
    }

    eachFlarumComposer((Composer, isEdit) => {
      // Both core versions seed the content stream and dirty check from
      // originalContent before the editor driver (async in 2.x) is built.
      if (isEdit) {
        extend(Composer, 'initAttrs', function (_, attrs) {
          if (attrs.originalContent && app.forum.attribute('mathren.aliases_as_primary')) {
            attrs.originalContent = replaceDelimiters(attrs.originalContent, true);
            attrs.post.editedContent = attrs.originalContent;
          }
        });
      }

      // Only serialize the outgoing copy. A rejected save must leave the editor intact.
      extend(Composer.prototype, 'data', function (data) {
        if (typeof data.content === 'string') data.content = replaceDelimiters(data.content);
      });
    });
  },
  -500
);
