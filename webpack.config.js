/**
 * Two scripts: the block editor script (index) and the Tools screen for importing many files (bulk).
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		index: path.resolve( __dirname, 'src-js/index.js' ),
		bulk: path.resolve( __dirname, 'src-js/bulk.js' ),
	},
};
