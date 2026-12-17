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

/**
 * Flarum 2.x loads the native composers lazily as chunks, so their classes are
 * not in the export registry at extension boot. Call back once each one is
 * registered instead of importing the classes eagerly.
 */
export function eachFlarumComposer(callback) {
  FLARUM_COMPOSER_IDS.forEach((id) => {
    const [namespace, moduleId] = flarum.reg.namespaceAndIdFromPath(id);
    const loaded = flarum.reg.checkModule(namespace, moduleId);

    if (loaded) callback(loaded);
    else flarum.reg.onLoad(namespace, moduleId, callback);
  });
}

/**
 * Returns the native composer classes that are currently loaded.
 */
export default function getFlarumComposers() {
  return FLARUM_COMPOSER_IDS.map((id) => {
    const [namespace, moduleId] = flarum.reg.namespaceAndIdFromPath(id);
    return flarum.reg.checkModule(namespace, moduleId) || null;
  }).filter(Boolean);
}

export function isFlarumComposer(componentClass) {
  return getFlarumComposers().indexOf(componentClass) !== -1;
}
