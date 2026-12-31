/**
 * wp-scripts' default Babel preset, but with JSX compiled to createElement() from 'react', as
 * wp-scripts 24 did. Since wp-scripts 28 the preset uses React's automatic JSX runtime, which makes
 * the scripts depend on the 'react-jsx-runtime' script that only WordPress 6.6+ registers: on older
 * WordPress, the block and the sidebar toggle would not load.
 */
const path = require( 'path' );

// The preset @wordpress/scripts ships with, and the JSX transform as that preset resolves it.
// eslint-disable-next-line import/no-extraneous-dependencies
const presetDefault = require( '@wordpress/babel-preset-default' );

const JSX = require.resolve( '@babel/plugin-transform-react-jsx', {
	paths: [
		path.dirname( require.resolve( '@wordpress/babel-preset-default' ) ),
	],
} );

module.exports = ( api ) => {
	const config = presetDefault( api );

	const i = config.plugins.findIndex(
		( plugin ) => ( Array.isArray( plugin ) ? plugin[ 0 ] : plugin ) === JSX
	);
	if ( i < 0 ) {
		throw new Error(
			'@wordpress/babel-preset-default no longer has the JSX transform: check babel.config.js'
		);
	}

	config.plugins.splice(
		i,
		1,
		[
			require.resolve( '@wordpress/babel-plugin-import-jsx-pragma' ),
			{
				scopeVariable: 'createElement',
				scopeVariableFrag: 'Fragment',
				source: 'react',
				isDefault: false,
			},
		],
		[
			JSX,
			{
				runtime: 'classic',
				pragma: 'createElement',
				pragmaFrag: 'Fragment',
			},
		]
	);

	return config;
};
