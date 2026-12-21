const config = require('flarum-webpack-config-3')();
module.exports = { ...config, output: { ...config.output, path: __dirname + '/dist-2.x' } };
