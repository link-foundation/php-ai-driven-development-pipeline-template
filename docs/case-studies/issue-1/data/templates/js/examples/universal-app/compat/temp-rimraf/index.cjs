const { rm, rmSync } = require('node:fs');

// temp 0.9.4 removes literal files and directories, including bracketed names.
function cleanupOptions({ maxBusyTries, ...other }) {
  if (Object.keys(other).length) {
    throw new TypeError('Unexpected temp cleanup options');
  }
  return { recursive: true, force: true, maxRetries: maxBusyTries };
}

module.exports = (path, options, done) =>
  rm(path, cleanupOptions(options), done);
module.exports.sync = (path, options) => rmSync(path, cleanupOptions(options));
