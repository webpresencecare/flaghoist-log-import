/**
 * wp-scripts' own webpack configuration, unchanged, plus the list of the npm packages each build contains, from which
 * `npm run build` writes build/third-party-notices.txt (bin/third-party-notices.js).
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const { withBundledPackages } = require( './bin/third-party-notices' );

module.exports = withBundledPackages( defaultConfig );
