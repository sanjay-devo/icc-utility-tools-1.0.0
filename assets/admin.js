(function () {
	'use strict';

	function byId(id) {
		return document.getElementById(id);
	}

	function buildPreviewDocument(markup) {
		var errorHandler = [
			'<script>',
			'(function(){',
			'function showPreviewError(message){',
			'var box=document.getElementById("icc-preview-error");',
			'if(!box){box=document.createElement("div");box.id="icc-preview-error";box.style.cssText="position:fixed;z-index:2147483647;left:8px;right:8px;bottom:8px;padding:10px 12px;background:#fff0f0;color:#8b1e1e;border:1px solid #d63638;border-radius:5px;font:12px/1.4 Arial,sans-serif;white-space:pre-wrap;";document.body.appendChild(box);}',
			'box.textContent="Preview JavaScript error: "+message;',
			'}',
			'window.addEventListener("error",function(event){showPreviewError(event.message||"Unable to execute preview script.");});',
			'window.addEventListener("unhandledrejection",function(event){showPreviewError(event.reason&&event.reason.message?event.reason.message:String(event.reason||"Unhandled promise rejection"));});',
			'})();',
			'<\/script>'
		].join('');
		var baseStyles = '<style>html{box-sizing:border-box}*,*:before,*:after{box-sizing:inherit}body{font-family:Arial,sans-serif;margin:16px;min-height:40px}#icc-preview-empty{padding:18px;border:1px dashed #c3c4c7;border-radius:6px;background:#f6f7f7;color:#646970;font:14px/1.5 Arial,sans-serif}</style>';
		if (!markup.trim()) {
			return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' + baseStyles + '</head><body><div id="icc-preview-empty">Enter HTML code to see the live preview.</div></body></html>';
		}
		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' + baseStyles + errorHandler + '</head><body>' + markup + '</body></html>';
	}

	function updatePreview() {
		var html = byId('icc-ut-html');
		var frame = byId('icc-ut-preview');
		if (!html || !frame) return;
		try {
			frame.srcdoc = buildPreviewDocument(html.value || '');
		} catch (error) {
			try {
				frame.srcdoc = '<!doctype html><html><body><div style="padding:12px;color:#8b1e1e;background:#fff0f0;font:14px Arial">Preview could not be rendered: ' +
					String(error && error.message ? error.message : error).replace(/[&<>"]/g, function (c) {
						return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];
					}) + '</div></body></html>';
			} catch (ignored) {
				// Keep the admin editor usable even if the browser blocks srcdoc.
			}
		}
	}

	function initialize() {
		var html = byId('icc-ut-html');
		var frame = byId('icc-ut-preview');
		if (html && frame) {
			updatePreview();
			var debounceTimer = null;
			html.addEventListener('input', function () {
				window.clearTimeout(debounceTimer);
				debounceTimer = window.setTimeout(updatePreview, 300);
			});
		}

		document.querySelectorAll('.icc-ut-copy').forEach(function (button) {
			button.addEventListener('click', function () {
				var target = byId(button.getAttribute('data-target'));
				if (!target) return;
				var originalText = button.textContent;
				function copied() {
					button.textContent = 'Copied';
					window.setTimeout(function () { button.textContent = originalText; }, 1200);
				}
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(target.value).then(copied).catch(function () {
						target.focus();
						target.select();
						try { document.execCommand('copy'); copied(); } catch (error) {}
					});
				} else {
					target.focus();
					target.select();
					try { document.execCommand('copy'); copied(); } catch (error) {}
				}
			});
		});

		document.querySelectorAll('.icc-ut-clear').forEach(function (button) {
			button.addEventListener('click', function () {
				var target = byId(button.getAttribute('data-target'));
				if (target && window.confirm('Clear this code editor?')) {
					target.value = '';
					if (target.id === 'icc-ut-html') updatePreview();
				}
			});
		});

		document.querySelectorAll('.icc-ut-preview-controls [data-size]').forEach(function (button) {
			button.addEventListener('click', function () {
				var previewFrame = byId('icc-ut-preview');
				if (!previewFrame) return;
				previewFrame.setAttribute('data-size', button.getAttribute('data-size'));
				document.querySelectorAll('.icc-ut-preview-controls [data-size]').forEach(function (item) {
					item.classList.toggle('is-active', item === button);
				});
			});
		});

		var refresh = document.querySelector('.icc-ut-refresh');
		if (refresh) refresh.addEventListener('click', updatePreview);

		document.querySelectorAll('.icc-ut-delete').forEach(function (link) {
			link.addEventListener('click', function (event) {
				if (!window.confirm('Delete this tool and its generated WordPress page?')) event.preventDefault();
			});
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initialize);
	} else {
		initialize();
	}
}());
