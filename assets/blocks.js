/* Tradu block editor: switcher block + per-block language visibility. No build step. */
(function (wp) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var IC = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var CheckboxControl = wp.components.CheckboxControl;
	var RadioControl = wp.components.RadioControl;
	var SSR = wp.serverSideRender;
	var langs = (window.tradupressBlocks && window.tradupressBlocks.langs) || [];

	/* 1. Language switcher block (server-rendered). */
	wp.blocks.registerBlockType('tradupress/switcher', {
		title: __('Language switcher', 'tradu'),
		icon: 'translation',
		category: 'widgets',
		attributes: { style: { type: 'string', default: 'dropdown' }, names: { type: 'string', default: 'native' } },
		supports: { align: ['left', 'right', 'center'], html: false },
		edit: function (props) {
			var a = props.attributes;
			return [
				el(IC, { key: 'i' }, el(PanelBody, { title: __('Switcher', 'tradu') },
					el(SelectControl, { label: __('Style', 'tradu'), value: a.style, options: [
						{ label: __('Dropdown', 'tradu'), value: 'dropdown' }, { label: __('List', 'tradu'), value: 'list' }, { label: __('Inline codes', 'tradu'), value: 'inline' }
					], onChange: function (v) { props.setAttributes({ style: v }); } }),
					el(SelectControl, { label: __('Names', 'tradu'), value: a.names, options: [
						{ label: __('Native (Français)', 'tradu'), value: 'native' }, { label: __('English (French)', 'tradu'), value: 'english' },
						{ label: __('Both', 'tradu'), value: 'both' }, { label: __('Code (FR)', 'tradu'), value: 'code' }
					], onChange: function (v) { props.setAttributes({ names: v }); } })
				)),
				el('div', { key: 'p', className: props.className }, el(SSR, { block: 'tradupress/switcher', attributes: a }))
			];
		},
		save: function () { return null; }
	});

	if (langs.length < 2) { return; }

	/* 2. "Languages" panel on every block. */
	wp.hooks.addFilter('blocks.registerBlockType', 'tradupress/lang-attrs', function (settings) {
		settings.attributes = Object.assign({}, settings.attributes, {
			tdpLangs: { type: 'array', default: [] },
			tdpMode: { type: 'string', default: 'only' }
		});
		return settings;
	});

	wp.hooks.addFilter('editor.BlockEdit', 'tradupress/lang-panel', wp.compose.createHigherOrderComponent(function (BlockEdit) {
		return function (props) {
			if (props.name === 'tradupress/switcher') { return el(BlockEdit, props); }
			var sel = props.attributes.tdpLangs || [];
			var mode = props.attributes.tdpMode || 'only';
			return el(wp.element.Fragment, null,
				el(BlockEdit, props),
				props.isSelected && el(IC, null, el(PanelBody, { title: __('Languages', 'tradu') + (sel.length ? ' (' + sel.length + ')' : ''), initialOpen: false },
					el(RadioControl, { selected: mode, options: [
						{ label: __('Show only in…', 'tradu'), value: 'only' },
						{ label: __('Hide in…', 'tradu'), value: 'hide' }
					], onChange: function (v) { props.setAttributes({ tdpMode: v }); } }),
					langs.map(function (l) {
						return el(CheckboxControl, { key: l.value, label: l.label, checked: sel.indexOf(l.value) !== -1, onChange: function (on) {
							var next = sel.filter(function (x) { return x !== l.value; });
							if (on) { next.push(l.value); }
							props.setAttributes({ tdpLangs: next });
						} });
					}),
					el('p', { style: { fontSize: '12px', color: '#757575' } }, __('Nothing ticked = shown in every language. Page builders: add the CSS class tdp-only-fr or tdp-hide-fr.', 'tradu'))
				))
			);
		};
	}, 'withLwLangs'));
})(window.wp);
