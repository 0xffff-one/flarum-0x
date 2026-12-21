/*
 * This file is part of MathRen.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

const FLARUM_COMPOSER_IDS = [
  'flarum/forum/components/DiscussionComposer',
  'flarum/forum/components/EditPostComposer',
  'flarum/forum/components/ReplyComposer',
];

const nativeComposers = new Set();

export function eachFlarumComposer(callback) {
  FLARUM_COMPOSER_IDS.forEach((id) => {
    const register = (Composer) => {
      if (!Composer || nativeComposers.has(Composer)) return;
      nativeComposers.add(Composer);
      callback(Composer, id.endsWith('/EditPostComposer'));
    };

    if (!flarum.reg) {
      register(flarum.core.compat[id.slice('flarum/'.length)]);
      return;
    }

    const [namespace, moduleId] = flarum.reg.namespaceAndIdFromPath(id);
    const loaded = flarum.reg.checkModule(namespace, moduleId);
    if (loaded) register(loaded);
    else flarum.reg.onLoad(namespace, moduleId, register);
  });
}

export function isFlarumComposer(componentClass) {
  return nativeComposers.has(componentClass);
}
