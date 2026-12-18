(function () {
  'use strict';

  function moduleDefault(module) {
    return module && module.default ? module.default : module;
  }

  function exported(scope, name) {
    return moduleDefault(flarum.reg.get(scope, name));
  }

  var app = exported('core', 'forum/app');
  var extend = exported('core', 'common/extend').extend;

  var fancyboxLoading = false;
  var fancyboxFailed = false;

  function bindFancybox() {
    var $ = window.jQuery;
    if (!$.fn || typeof $.fn.fancybox !== 'function' || $.data(document, 'flarum0x-fancybox-bound')) {
      return;
    }

    $(document).fancybox({ selector: '.Post-body a.fancybox' });
    $.data(document, 'flarum0x-fancybox-bound', true);
  }

  function loadFancybox() {
    var $ = window.jQuery;
    if (!$ || fancyboxFailed) return;
    if ($.fn && typeof $.fn.fancybox === 'function') {
      bindFancybox();
      return;
    }
    if (fancyboxLoading) return;

    fancyboxLoading = true;
    var script = document.createElement('script');
    script.src = 'https://cdnjs.cloudflare.com/ajax/libs/fancybox/3.5.7/jquery.fancybox.min.js';
    script.onload = function () {
      fancyboxLoading = false;
      if ($.fn && typeof $.fn.fancybox === 'function') {
        bindFancybox();
      } else {
        fancyboxFailed = true;
      }
    };
    script.onerror = function () {
      fancyboxLoading = false;
      fancyboxFailed = true;
    };
    (document.head || document.body).appendChild(script);
  }

  app.initializers.add('flarum0x-site-fancybox', function () {
    var $ = window.jQuery;
    flarum.reg.onLoad('core', 'forum/components/CommentPost', function (module) {
      var CommentPost = moduleDefault(module);
      extend(CommentPost.prototype, 'oncreate', function () {
        this.$('.Post-body img')
          .not('.emoji, .Avatar, .PostMeta-ip img')
          .each(function () {
            var image = $(this);
            if (image.closest('a.fancybox').length) {
              return;
            }

            var source = image.attr('data-orig-src') || image.attr('src');
            if (!source) return;
            try {
              if (!/^https?:$/.test(new URL(source, document.baseURI).protocol)) return;
            } catch {
              return;
            }

            image.wrap($('<a>', { class: 'fancybox', href: source }));
          });

      });
    });

    flarum.reg.onLoad('core', 'common/components/Avatar', function (module) {
      var Avatar = moduleDefault(module);
      extend(Avatar.prototype, 'view', function (output) {
        if (output && output.tag === 'img' && output.attrs) {
          output.attrs.crossOrigin = 'anonymous';
        }
      });
    });

    loadFancybox();
  });
})();

// Flarum bootExtensions reads .extend on every registered module.
module.exports = {};
