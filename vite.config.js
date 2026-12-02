import {defineConfig, rolldownVersion} from 'vite';
import Vue from '@vitejs/plugin-vue';
import path from 'path';
import {viteStaticCopy} from 'vite-plugin-static-copy';
import i18nExtractKeys from './lib/pkp/tools/i18nExtractKeys.vite.js';

export default defineConfig(({mode}) => {
	// its very unclear how the plugin-vue is handling inProduction option
	// in any case its still heavily relying on NODE_ENV, thats why its being set
	// so for example the devtools support is enabled in development mode
	process.env.NODE_ENV = mode;
	console.log('rolldownVersion:', rolldownVersion);

	return {
		plugins: [
			i18nExtractKeys({
				// existing in tpl files, to be replaced in future
				extraKeys: [
					'common.view',
					'common.close',
					'common.editItem',
					'stats.descriptionForStat',
					'common.commaListSeparator',
					// use directly via pkp.localeKeys
					'form.dataHasChanged',
				],
			}),
			Vue({
				isProduction: mode === 'production',
				template: {
					compilerOptions: {
						// to keep vue2 behaviour where spaces between html tags are preserved
						whitespace: 'preserve',
						isCustomElement: (tag) => tag.startsWith('sciflow-'),
					},
				},
			}),
			viteStaticCopy({
				targets: [
					{
						src: 'node_modules/tinymce/skins/ui/tinymce-5/**/*.css',
						dest: 'lib/pkp/styles/tinymce',
					},
					{
						src: 'node_modules/jquery/dist/*',
						dest: 'js/build/jquery',
					},
					{
						src: 'node_modules/jquery-ui/dist/**/*.js',
						dest: 'js/build/jquery-ui',
					},
					{
						src: 'node_modules/jquery-validation/dist/*',
						dest: 'js/build/jquery-validation',
					},
					{
						src: 'node_modules/chart.js/dist/**/*.umd.js',
						dest: 'js/build/chart.js',
					},
					{
						src: 'node_modules/vivliostyle-pdf/public/fonts/*',
						dest: 'js/build/vivliostyle-pdf/fonts',
					},
					{
						src: 'node_modules/vivliostyle-pdf/public/woff2/*',
						dest: 'js/build/vivliostyle-pdf/woff2',
					},
					{
						src: 'node_modules/mathjax/**/*',
						dest: 'js/build/mathjax',
					},
					// MathJax loads glyphs outside its embedded font data on demand,
					// from cdn.jsdelivr.net unless pointed at this copy (see loadMathJax)
					{
						src: 'node_modules/@mathjax/mathjax-newcm-font/svg/dynamic/*.js',
						dest: 'js/build/mathjax-fonts/mathjax-newcm-font/svg/dynamic',
					},
					// The body text editor fetches the citation processor, and the
					// citation style and locales in use, on demand (see
					// citationStyleLoader). citeproc-js is published as CommonJS
					// only, so it is wrapped into a module the browser can import.
					{
						src: 'node_modules/citeproc/citeproc_commonjs.js',
						dest: 'js/build/citeproc',
						rename: 'citeproc.js',
						transform: (source) =>
							`const module = {exports: {}};\n${source}\nexport default module.exports;\n`,
					},
					{
						src: 'lib/ui-library/src/components/BodyTextEditor/csl/styles/*',
						dest: 'js/build/citation-styles',
					},
					{
						src: 'lib/ui-library/src/components/BodyTextEditor/csl/locales/*',
						dest: 'js/build/citation-locales',
					},
				],
			}),
		],
		assetsInclude: ['**/*.wasm'],
		publicDir: false,
		resolve: {
			alias: {
				'@': path.resolve(__dirname, 'lib/ui-library/src'),
				// use vue version with template compiler
				vue: 'vue/dist/vue.esm-bundler.js',
				'pandoc-core': path.resolve(__dirname, 'node_modules/pandoc-wasm/src'),
			},
			// https://github.com/vitejs/vite/discussions/15906
			dedupe: [
				'@headlessui/vue',
				'@lk77/vue3-color',
				'tinymce/tinymce-vue',
				'@vue-a11y/announcer',
				'@vueuse/core',
				'chart.js',
				'clone-deep',
				'copyfiles',
				'debounce',
				'dropzone-vue3',
				'element-resize-event',
				'floating-vue',
				'highlight.js',
				'ofetch',
				'pinia',
				'reka-ui',
				'swiper',
				'tiny-emitter',
				'tinymce',
				'uuid',
				'vue',
				'vue-chartjs',
				'vue-draggable-plus',
				'vue3-highlightjs',
				'mathjax',
				'@sciflow/editor-core',
				'@sciflow/editor-start',
				'@sciflow/pandoc-ast',
				'@sciflow/schema-prosemirror',
			],
		},
		build: {
			sourcemap: mode === 'development' ? 'inline' : false,
			target: ['chrome66', 'edge79', 'firefox67', 'safari12'],
			emptyOutDir: false,
			cssCodeSplit: false,
			rolldownOptions: {
				input: {
					build: './js/load.js',
				},
				output: {
					format: 'iife', // Set the format to IIFE
					entryFileNames: 'js/build.js',
					assetFileNames: (assetInfo) => {
						if (!assetInfo.name) {
							// Fallback to a default pattern with placeholders (Vite/Rollup will handle [hash] and [ext])
							return 'assets/unnamed-[hash].[ext]';
						}
						const info = assetInfo.name.split('.');
						const extType = info[info.length - 1];
						if (/\.(css)$/.test(assetInfo.name)) {
							return 'styles/build.css';
						}
						if (/\.wasm$/.test(assetInfo.name)) {
							return `js/build/[name].${extType}`;
						}
						return `[name].${extType}`;
					}, // Provide global variables to use in the UMD build
					// for externalized deps
					globals: {
						vue: 'pkp.Vue',
					},
				},
			},
			outDir: path.resolve(__dirname),
		},
	};
});
