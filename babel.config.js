module.exports = {
	overrides: [
		{
			// The Cypress tests are compiled by Cypress's own Babel,
			// which this preset is too new for
			exclude: /[\\/]cypress[\\/]/,
			presets: ['@vue/cli-plugin-babel/preset']
		}
	]
};
