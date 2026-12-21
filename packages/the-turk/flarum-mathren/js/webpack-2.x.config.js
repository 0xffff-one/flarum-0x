// Flarum 2.x build. flarum-webpack-config is npm-aliased to v3 so the 1.x
// config (v2) in the same package keeps working; output stays separate.
const base = require('flarum-webpack-config-3')();

module.exports = {
  ...base,
  output: {
    ...(base.output || {}),
    path: __dirname + '/dist-2.x',
  },
};
