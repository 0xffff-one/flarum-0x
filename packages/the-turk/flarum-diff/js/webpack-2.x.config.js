const base = require('flarum-webpack-config-3')();
module.exports = { ...base, output: { ...(base.output || {}), path: __dirname + '/dist-2.x' } };
