(function () {
	'use strict';

	function getCsrfToken() {
		if (typeof window.tokenCSRF === 'string' && window.tokenCSRF.length > 0) {
			return window.tokenCSRF;
		}
		var input = document.querySelector('input[name="tokenCSRF"]');
		return input ? input.value : '';
	}

	function parseConfig(el) {
		if (!el) {
			return null;
		}
		try {
			return JSON.parse(el.getAttribute('data-config') || '{}');
		} catch (e) {
			return null;
		}
	}

	function postAction(endpoint, params) {
		var body = new URLSearchParams();
		body.set('tokenCSRF', getCsrfToken());
		Object.keys(params).forEach(function (k) {
			body.set(k, params[k] == null ? '' : String(params[k]));
		});

		return fetch(endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				'X-Requested-With': 'XMLHttpRequest'
			},
			body: body.toString()
		}).then(function (resp) {
			return resp.json().catch(function () {
				return { ok: false, error: 'Invalid server response (HTTP ' + resp.status + ').' };
			});
		});
	}

	function readEditorContent() {
		if (typeof window.editorGetContent === 'function') {
			try {
				return String(window.editorGetContent() || '');
			} catch (e) {}
		}
		if (window.easymde && typeof window.easymde.value === 'function') {
			return String(window.easymde.value() || '');
		}
		if (window.tinymce && typeof window.tinymce.get === 'function' && window.tinymce.get('jseditor')) {
			return String(window.tinymce.get('jseditor').getContent() || '');
		}
		var textarea = document.getElementById('jseditor');
		return textarea ? String(textarea.value || '') : '';
	}

	function writeEditorContent(text, mode) {
		if (window.easymde && typeof window.easymde.value === 'function') {
			if (mode === 'replace') {
				window.easymde.value(text);
			} else if (window.easymde.codemirror) {
				var cm = window.easymde.codemirror;
				var existing = window.easymde.value();
				var sep = existing && existing.slice(-1) !== '\n' ? '\n\n' : '';
				if (cm.somethingSelected()) {
					cm.replaceSelection(text);
				} else {
					window.easymde.value(existing + sep + text);
				}
			} else {
				var cur = window.easymde.value();
				window.easymde.value(cur ? cur + '\n\n' + text : text);
			}
			if (window.easymde.codemirror) {
				window.easymde.codemirror.refresh();
			}
			return true;
		}

		if (window.tinymce && typeof window.tinymce.get === 'function' && window.tinymce.get('jseditor')) {
			var ed = window.tinymce.get('jseditor');
			if (mode === 'replace') {
				ed.setContent(text);
			} else {
				ed.insertContent(text);
			}
			return true;
		}

		var textarea = document.getElementById('jseditor');
		if (!textarea) {
			return false;
		}
		if (mode === 'replace') {
			textarea.value = text;
		} else {
			var prefix = textarea.value && textarea.value.slice(-1) !== '\n' ? '\n\n' : '';
			textarea.value = textarea.value + prefix + text;
		}
		textarea.dispatchEvent(new Event('input', { bubbles: true }));
		return true;
	}

	function formatUsage(data) {
		var parts = [];
		if (data.model) {
			parts.push(data.model);
		}
		if (data.usage) {
			var pt = Number(data.usage.prompt_tokens || 0);
			var ct = Number(data.usage.completion_tokens || 0);
			var cached = Number(data.usage.cached_tokens || 0);
			if (pt || ct) {
				var tokenStr = pt + ' in / ' + ct + ' out';
				if (cached > 0) {
					tokenStr += ' (' + cached + ' cached)';
				}
				parts.push(tokenStr);
			}
		}
		return parts.join(' - ');
	}

	function copyText(text, onDone) {
		if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
			navigator.clipboard.writeText(text).then(onDone, function () {
				fallbackCopy(text, onDone);
			});
			return;
		}
		fallbackCopy(text, onDone);
	}

	function fallbackCopy(text, onDone) {
		var tmp = document.createElement('textarea');
		tmp.value = text;
		tmp.style.position = 'fixed';
		tmp.style.opacity = '0';
		document.body.appendChild(tmp);
		tmp.select();
		try {
			document.execCommand('copy');
		} catch (e) {}
		document.body.removeChild(tmp);
		onDone();
	}

	function initEditorModal() {
		var modal = document.getElementById('ncai-editor-modal');
		if (!modal) {
			return;
		}
		var cfg = parseConfig(modal);
		if (!cfg || !cfg.endpoint) {
			return;
		}
		var strings = cfg.strings || {};

		var openBtn = document.getElementById('jsnodecodeOpenBtn');
		if (!openBtn) {
			var toolbar = document.getElementById('jseditorToolbarRight');
			if (toolbar) {
				openBtn = document.createElement('button');
				openBtn.type = 'button';
				openBtn.id = 'jsnodecodeOpenBtn';
				openBtn.className = 'btn btn-light';
				var icon = document.createElement('span');
				icon.className = 'fa fa-magic';
				openBtn.appendChild(icon);
				openBtn.appendChild(document.createTextNode(' ' + (strings.openBtn || 'Nodecode AI')));
				toolbar.insertBefore(openBtn, toolbar.firstChild);
			}
		}

		var taskEl = document.getElementById('ncai-ed-task');
		var instructionEl = document.getElementById('ncai-ed-instruction');
		var runBtn = document.getElementById('ncai-ed-run');
		var metaEl = document.getElementById('ncai-ed-meta');
		var errEl = document.getElementById('ncai-ed-error');
		var seoBox = document.getElementById('ncai-ed-seo');
		var seoDescEl = document.getElementById('ncai-ed-seo-desc');
		var seoTagsEl = document.getElementById('ncai-ed-seo-tags');
		var applySeoBtn = document.getElementById('ncai-ed-apply-seo');
		var resultEl = document.getElementById('ncai-ed-result');
		var copyBtn = document.getElementById('ncai-ed-copy');
		var appendBtn = document.getElementById('ncai-ed-append');
		var replaceBtn = document.getElementById('ncai-ed-replace');
		var noticeEl = document.getElementById('ncai-ed-notice');

		var lastSeo = null;

		function openModal() {
			modal.classList.remove('d-none');
			noticeEl.textContent = '';
			if (instructionEl) {
				instructionEl.focus();
			}
		}

		function closeModal() {
			modal.classList.add('d-none');
		}

		if (openBtn) {
			openBtn.addEventListener('click', openModal);
		}
		modal.querySelectorAll('[data-ncai-close]').forEach(function (el) {
			el.addEventListener('click', closeModal);
		});
		document.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape' && !modal.classList.contains('d-none')) {
				closeModal();
			}
		});

		runBtn.addEventListener('click', function () {
			errEl.classList.add('d-none');
			errEl.textContent = '';
			seoBox.classList.add('d-none');
			noticeEl.textContent = '';
			lastSeo = null;

			var titleEl = document.getElementById('jstitle') || document.querySelector('input[name="title"]');
			var title = titleEl ? titleEl.value : '';
			var content = readEditorContent();

			runBtn.disabled = true;
			runBtn.textContent = strings.generating || 'Generating...';
			metaEl.textContent = '';

			postAction(cfg.endpoint, {
				ncai_action: 'generate',
				task: taskEl.value,
				title: title,
				content: content,
				instruction: instructionEl.value
			}).then(function (data) {
				runBtn.disabled = false;
				runBtn.textContent = strings.generate || 'Generate';

				if (!data || !data.ok) {
					errEl.textContent = (data && data.error) ? data.error : 'Generation failed.';
					errEl.classList.remove('d-none');
					return;
				}

				resultEl.value = data.text || '';
				metaEl.textContent = formatUsage(data);
				var hasText = resultEl.value.length > 0;
				copyBtn.disabled = !hasText;
				appendBtn.disabled = !hasText;
				replaceBtn.disabled = !hasText;

				if (data.seo && (data.seo.description || data.seo.tags)) {
					lastSeo = data.seo;
					seoDescEl.textContent = data.seo.description || '';
					seoTagsEl.textContent = data.seo.tags || '';
					seoBox.classList.remove('d-none');
				}
			}).catch(function () {
				runBtn.disabled = false;
				runBtn.textContent = strings.generate || 'Generate';
				errEl.textContent = 'Network error contacting Bludit admin endpoint.';
				errEl.classList.remove('d-none');
			});
		});

		applySeoBtn.addEventListener('click', function () {
			if (!lastSeo) {
				return;
			}
			var descEl = document.getElementById('jsdescription') || document.querySelector('[name="description"]');
			var tagsEl = document.getElementById('jstags') || document.querySelector('[name="tags"]');
			if (descEl && lastSeo.description) {
				descEl.value = lastSeo.description;
				descEl.dispatchEvent(new Event('input', { bubbles: true }));
				descEl.dispatchEvent(new Event('change', { bubbles: true }));
			}
			if (tagsEl && lastSeo.tags) {
				tagsEl.value = lastSeo.tags;
				tagsEl.dispatchEvent(new Event('input', { bubbles: true }));
				tagsEl.dispatchEvent(new Event('change', { bubbles: true }));
			}
			noticeEl.textContent = strings.appliedSeo || 'SEO description and tags applied.';
		});

		copyBtn.addEventListener('click', function () {
			if (!resultEl.value) {
				return;
			}
			copyText(resultEl.value, function () {
				noticeEl.textContent = strings.copied || 'Copied';
			});
		});

		appendBtn.addEventListener('click', function () {
			if (!resultEl.value) {
				return;
			}
			if (writeEditorContent(resultEl.value, 'append')) {
				noticeEl.textContent = strings.inserted || 'Inserted into editor.';
			}
		});

		replaceBtn.addEventListener('click', function () {
			if (!resultEl.value) {
				return;
			}
			if (!window.confirm(strings.replaceConfirm || 'Replace editor content?')) {
				return;
			}
			if (writeEditorContent(resultEl.value, 'replace')) {
				noticeEl.textContent = strings.replaced || 'Editor content replaced.';
			}
		});
	}

	function initWorkbench() {
		var root = document.getElementById('ncai-workbench');
		if (!root) {
			return;
		}
		var cfg = parseConfig(root);
		if (!cfg || !cfg.endpoint) {
			return;
		}
		var strings = cfg.strings || {};

		var testBtn = document.getElementById('ncai-test-btn');
		var testOut = document.getElementById('ncai-test-output');
		var taskEl = document.getElementById('ncai-wb-task');
		var titleEl = document.getElementById('ncai-wb-title');
		var contentEl = document.getElementById('ncai-wb-content');
		var instructionEl = document.getElementById('ncai-wb-instruction');
		var runBtn = document.getElementById('ncai-wb-run');
		var metaEl = document.getElementById('ncai-wb-meta');
		var errEl = document.getElementById('ncai-wb-error');
		var seoBox = document.getElementById('ncai-wb-seo');
		var seoDescEl = document.getElementById('ncai-wb-seo-desc');
		var seoTagsEl = document.getElementById('ncai-wb-seo-tags');
		var resultEl = document.getElementById('ncai-wb-result');
		var copyBtn = document.getElementById('ncai-wb-copy');
		var noticeEl = document.getElementById('ncai-wb-notice');

		if (testBtn) {
			testBtn.addEventListener('click', function () {
				testBtn.disabled = true;
				testBtn.textContent = strings.testing || 'Testing...';
				testOut.textContent = '';
				testOut.className = 'small text-muted';

				postAction(cfg.endpoint, { ncai_action: 'test_connection' }).then(function (data) {
					testBtn.disabled = false;
					testBtn.textContent = strings.testConnection || 'Test Connection';
					if (!data || !data.ok) {
						testOut.className = 'small text-danger';
						testOut.textContent = (data && data.error) ? data.error : 'Connection failed.';
						return;
					}
					var models = Array.isArray(data.models) ? data.models.join(', ') : '';
					testOut.className = 'small text-success';
					var prefix = data.apiKeyConfigured ? 'Connected, API key verified' : 'API reachable (add an API key in Settings to generate)';
					testOut.textContent = prefix + ' (' + (data.models ? data.models.length : 0) + ' models: ' + models + ')';
				}).catch(function () {
					testBtn.disabled = false;
					testBtn.textContent = strings.testConnection || 'Test Connection';
					testOut.className = 'small text-danger';
					testOut.textContent = 'Network error testing connection.';
				});
			});
		}

		if (runBtn) {
			runBtn.addEventListener('click', function () {
				errEl.classList.add('d-none');
				errEl.textContent = '';
				seoBox.classList.add('d-none');
				noticeEl.textContent = '';
				metaEl.textContent = '';

				runBtn.disabled = true;
				runBtn.textContent = strings.generating || 'Generating...';

				postAction(cfg.endpoint, {
					ncai_action: 'generate',
					task: taskEl.value,
					title: titleEl.value,
					content: contentEl.value,
					instruction: instructionEl.value
				}).then(function (data) {
					runBtn.disabled = false;
					runBtn.textContent = strings.generate || 'Generate';
					if (!data || !data.ok) {
						errEl.textContent = (data && data.error) ? data.error : 'Generation failed.';
						errEl.classList.remove('d-none');
						return;
					}
					resultEl.value = data.text || '';
					metaEl.textContent = formatUsage(data);
					copyBtn.disabled = !resultEl.value;
					if (data.seo && (data.seo.description || data.seo.tags)) {
						seoDescEl.textContent = data.seo.description || '';
						seoTagsEl.textContent = data.seo.tags || '';
						seoBox.classList.remove('d-none');
					}
				}).catch(function () {
					runBtn.disabled = false;
					runBtn.textContent = strings.generate || 'Generate';
					errEl.textContent = 'Network error contacting Bludit admin endpoint.';
					errEl.classList.remove('d-none');
				});
			});
		}

		if (copyBtn) {
			copyBtn.addEventListener('click', function () {
				if (!resultEl.value) {
					return;
				}
				copyText(resultEl.value, function () {
					noticeEl.textContent = strings.copied || 'Copied';
				});
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			initEditorModal();
			initWorkbench();
		});
	} else {
		initEditorModal();
		initWorkbench();
	}
})();
