# Nodecode AI for Bludit CMS

Admin-only AI writing, proofreading, and SEO metadata assistant for [Bludit CMS](https://www.bludit.com/) v3.x, powered by [Nodecode Cyber v1](https://nodecode.ai/cyber) ([Foresight Labs](https://nodecode.ai/), based in the EU) with architectural [Zero Data Retention](https://nodecode.ai/zero-data-retention).

## Features

- **In-editor assistant (`new-content` and `edit-content`):** Adds a **Nodecode AI** button to Bludit's editor toolbar for drafting Markdown sections, proofreading, expanding outlines, summarizing, and running custom prompts. Works with EasyMDE, TinyMCE, and the plain textarea editor.
- **One-click SEO meta description and tags:** Reads the current page title and body, generates a clean meta description and comma-separated tags, and applies them directly to Bludit's Description and Tags fields.
- **Standalone admin workbench & connection check:** Dedicated admin page (`/admin/plugin/pluginnodecodeai`) to test live connectivity against `https://api.nodecode.ai/v1/models` and draft standalone copy.
- **Zero Data Retention inference:** Calls `https://api.nodecode.ai/v1/chat/completions` (`nodecode-cyber-v1`, 1M context window, configurable model, max tokens, temperature, and optional site style instructions).
- **Zero external PHP dependencies:** Pure PHP 7.4+ with standard `curl` and `json` extensions; localized in English, German, Spanish, and Russian.

## Security model

- **Administrator-only access:** Verifies Bludit's `admin` role (`checkRole(array('admin'), false)`) on `adminController()`, `adminView()`, `adminSidebar()`, `editorToolbar()`, `adminHead()`, `adminBodyEnd()`, `form()`, and `post()`. Authors and editors cannot view the UI or invoke the site owner's API key.
- **Server-side API key isolation:** The API key is stored only in Bludit's plugin database, never echoed back into rendered HTML, and never sent to the browser.
- **Native Bludit CSRF & session handling:** All POST actions flow through Bludit's admin router (`/admin/plugin/pluginnodecodeai`), enforcing Bludit's `tokenCSRF` check automatically.
- **Pinned HTTPS endpoint, no redirects:** Outbound cURL requests are locked to `https://api.nodecode.ai/v1` with TLS verification enabled, `CURLOPT_FOLLOWLOCATION` disabled, bounded response size, and secret redaction on errors. Prompts and responses are never logged.

## Installation

1. Download `nodecode-ai.zip` from the [latest release](https://github.com/nodecode-ai/bludit-nodecode/releases/latest).
2. Extract it so the folder lives at `bl-plugins/nodecode-ai/`.
3. In the Bludit Admin Panel, open **Plugins**, activate **Nodecode AI**, and open **Settings**.
4. Create an API key at [nodecode.ai/account/keys](https://nodecode.ai/account/keys), paste it into **Nodecode API Key**, and save.
5. Open **Nodecode AI** in the admin sidebar to run **Test Connection**, or click **Nodecode AI** in the page editor toolbar.

## Links

- [Nodecode Cyber v1](https://nodecode.ai/cyber)
- [Cyber v1 API documentation](https://nodecode.ai/docs/cyber)
- [Zero Data Retention](https://nodecode.ai/zero-data-retention)
- [Pricing](https://nodecode.ai/docs/pricing)

## Development & testing

```bash
php -l nodecode-ai/plugin.php
php tests/PluginTest.php
bash scripts/build.sh
```

## License

MIT License - Copyright (c) 2026 Foresight Labs.
