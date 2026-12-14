/**
 * Settings passed from PHP (see Editor.php).
 */
export const cfg = window.ppmdEditor || {
	assetsUrl: '',
	restNs: 'ppmd/v1',
	maxBytes: 5 * 1024 * 1024,
	canImport: false,
};

export const DOMAIN = 'purpleplatypus-markdown-importer';
