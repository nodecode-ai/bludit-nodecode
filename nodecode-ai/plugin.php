<?php defined('BLUDIT') or die('Bludit CMS.');

/**
 * Nodecode AI for Bludit CMS.
 *
 * Admin-only writing, proofreading, and SEO metadata assistant backed by the
 * Nodecode API (https://api.nodecode.ai/v1) with Zero Data Retention.
 *
 * Security invariants:
 * - Administrator role is verified on every admin hook, view, and POST action.
 * - API requests are sent strictly from PHP to https://api.nodecode.ai/v1 with
 *   TLS verification enabled and HTTP redirects disabled.
 * - Saved API keys are never echoed back into rendered HTML.
 * - Prompts and model outputs are never written to Bludit logs.
 */
class pluginNodecodeAI extends Plugin
{
	const PLUGIN_VERSION = '1.0.0';
	const API_BASE_URL = 'https://api.nodecode.ai/v1';
	const DEFAULT_MODEL = 'nodecode-cyber-v1';
	const DEFAULT_MAX_TOKENS = 1024;
	const MIN_MAX_TOKENS = 128;
	const MAX_MAX_TOKENS = 8192;
	const DEFAULT_TEMPERATURE = 0.4;
	const MAX_INPUT_CHARS = 32000;
	const MAX_INSTRUCTION_CHARS = 2000;
	const MAX_SYSTEM_CHARS = 1000;
	const MAX_RESPONSE_BYTES = 2097152;

	/** @var array<int, string> */
	const PRESET_MODELS = array(
		'nodecode-cyber-v1',
		'nodecode-decide-v1',
	);

	/** @var array<int, string> */
	const ALLOWED_TASKS = array(
		'draft',
		'improve',
		'expand',
		'summarize',
		'seo',
		'custom',
	);

	/** @var array<int, string> */
	const EDITOR_VIEWS = array(
		'new-content',
		'edit-content',
	);

	/** @var callable|null Test-only HTTP transport override. */
	private $httpTransport = null;

	public function init()
	{
		$this->dbFields = array(
			'apiKey' => '',
			'model' => self::DEFAULT_MODEL,
			'customModel' => '',
			'maxTokens' => self::DEFAULT_MAX_TOKENS,
			'temperature' => self::DEFAULT_TEMPERATURE,
			'systemPrompt' => '',
		);
	}

	/**
	 * Inject a custom HTTP transport callable for unit tests.
	 *
	 * @param callable|null $transport
	 */
	public function setHttpTransport($transport)
	{
		$this->httpTransport = is_callable($transport) ? $transport : null;
	}

	/**
	 * Returns true only when the current session belongs to a Bludit administrator.
	 */
	public function isAdministrator()
	{
		return function_exists('checkRole') && checkRole(array('admin'), false);
	}

	/**
	 * Save settings from /admin/configure-plugin/pluginNodecodeAI.
	 */
	public function post()
	{
		if (!$this->isAdministrator()) {
			return false;
		}

		$existingKey = (string) $this->getValue('apiKey', false);
		$clearKey = !empty($_POST['clearApiKey']);
		$submittedKey = isset($_POST['apiKey']) ? $this->cleanSingleLine((string) $_POST['apiKey'], 256) : '';

		if ($clearKey) {
			$this->db['apiKey'] = '';
		} elseif ($submittedKey !== '') {
			$this->db['apiKey'] = $submittedKey;
		} else {
			$this->db['apiKey'] = $existingKey;
		}

		$model = isset($_POST['model']) ? trim((string) $_POST['model']) : self::DEFAULT_MODEL;
		if (!in_array($model, self::PRESET_MODELS, true) && $model !== 'custom') {
			$model = self::DEFAULT_MODEL;
		}

		$customModel = isset($_POST['customModel']) ? trim((string) $_POST['customModel']) : '';
		if ($customModel !== '' && !self::isValidModelId($customModel)) {
			$customModel = '';
		}

		if ($model === 'custom' && $customModel === '') {
			$model = self::DEFAULT_MODEL;
		}

		$this->db['model'] = $model;
		$this->db['customModel'] = $customModel;

		$maxTokens = isset($_POST['maxTokens']) ? (int) $_POST['maxTokens'] : self::DEFAULT_MAX_TOKENS;
		$this->db['maxTokens'] = max(self::MIN_MAX_TOKENS, min(self::MAX_MAX_TOKENS, $maxTokens));

		$temperature = isset($_POST['temperature']) ? (float) $_POST['temperature'] : self::DEFAULT_TEMPERATURE;
		if (is_nan($temperature) || is_infinite($temperature)) {
			$temperature = self::DEFAULT_TEMPERATURE;
		}
		$this->db['temperature'] = round(max(0.0, min(1.5, $temperature)), 2);

		$systemPrompt = isset($_POST['systemPrompt']) ? (string) $_POST['systemPrompt'] : '';
		$systemPrompt = str_replace("\0", '', trim($systemPrompt));
		$this->db['systemPrompt'] = self::truncateUtf8($systemPrompt, self::MAX_SYSTEM_CHARS);

		return $this->save();
	}

	/**
	 * Render plugin configuration form.
	 */
	public function form()
	{
		if (!$this->isAdministrator()) {
			return '';
		}

		global $L;

		$hasKey = $this->hasApiKey();
		$model = (string) $this->getValue('model', false);
		if (!in_array($model, self::PRESET_MODELS, true) && $model !== 'custom') {
			$model = self::DEFAULT_MODEL;
		}
		$customModel = (string) $this->getValue('customModel', false);
		$maxTokens = (int) $this->getValue('maxTokens', false);
		if ($maxTokens < self::MIN_MAX_TOKENS || $maxTokens > self::MAX_MAX_TOKENS) {
			$maxTokens = self::DEFAULT_MAX_TOKENS;
		}
		$temperature = (float) $this->getValue('temperature', false);
		if ($temperature < 0.0 || $temperature > 1.5) {
			$temperature = self::DEFAULT_TEMPERATURE;
		}
		$systemPrompt = (string) $this->getValue('systemPrompt', false);

		$badgeClass = $hasKey ? 'badge badge-success' : 'badge badge-secondary';
		$badgeText = $hasKey ? $this->lang('ncai-api-key-saved') : $this->lang('ncai-api-key-missing');
		$placeholder = $hasKey ? $this->lang('ncai-api-key-placeholder-saved') : $this->lang('ncai-api-key-placeholder-empty');

		$html  = '<div class="alert alert-primary" role="alert">';
		$html .= '<p class="mb-2">' . self::escape($this->lang('ncai-intro')) . '</p>';
		$html .= '<p class="mb-0">';
		$html .= '<a href="https://nodecode.ai/cyber" target="_blank" rel="noopener noreferrer">nodecode.ai/cyber</a>';
		$html .= ' &middot; ';
		$html .= '<a href="https://nodecode.ai/account/keys" target="_blank" rel="noopener noreferrer">nodecode.ai/account/keys</a>';
		if (defined('HTML_PATH_ADMIN_ROOT')) {
			$html .= ' &middot; ';
			$html .= '<a href="' . self::escape($this->pluginAdminUrl()) . '">' . self::escape($this->lang('ncai-open-workbench')) . '</a>';
		}
		$html .= '</p>';
		$html .= '</div>';

		$html .= '<div class="form-group">';
		$html .= '<label for="ncai-api-key">' . self::escape($this->lang('ncai-api-key')) . ' <span class="' . $badgeClass . '">' . self::escape($badgeText) . '</span></label>';
		$html .= '<input id="ncai-api-key" name="apiKey" type="password" class="form-control" autocomplete="new-password" value="" placeholder="' . self::escape($placeholder) . '">';
		$html .= '<span class="tip">' . self::escape($this->lang('ncai-api-key-tip')) . '</span>';
		if ($hasKey) {
			$html .= '<div class="form-check mt-2">';
			$html .= '<input class="form-check-input" type="checkbox" id="ncai-clear-api-key" name="clearApiKey" value="1">';
			$html .= '<label class="form-check-label" for="ncai-clear-api-key">' . self::escape($this->lang('ncai-clear-api-key')) . '</label>';
			$html .= '</div>';
		}
		$html .= '</div>';

		$html .= '<div class="form-group mt-3">';
		$html .= '<label for="ncai-model">' . self::escape($this->lang('ncai-model')) . '</label>';
		$html .= '<select id="ncai-model" name="model" class="form-control">';
		$html .= '<option value="nodecode-cyber-v1"' . ($model === 'nodecode-cyber-v1' ? ' selected' : '') . '>nodecode-cyber-v1 (1M context, ZDR)</option>';
		$html .= '<option value="nodecode-decide-v1"' . ($model === 'nodecode-decide-v1' ? ' selected' : '') . '>nodecode-decide-v1 (fast structured)</option>';
		$html .= '<option value="custom"' . ($model === 'custom' ? ' selected' : '') . '>' . self::escape($this->lang('ncai-model-custom-option')) . '</option>';
		$html .= '</select>';
		$html .= '<span class="tip">' . self::escape($this->lang('ncai-model-tip')) . '</span>';
		$html .= '</div>';

		$html .= '<div class="form-group mt-3">';
		$html .= '<label for="ncai-custom-model">' . self::escape($this->lang('ncai-custom-model')) . '</label>';
		$html .= '<input id="ncai-custom-model" name="customModel" type="text" class="form-control" value="' . self::escape($customModel) . '" placeholder="nodecode-cyber-v1">';
		$html .= '<span class="tip">' . self::escape($this->lang('ncai-custom-model-tip')) . '</span>';
		$html .= '</div>';

		$html .= '<div class="form-group mt-3">';
		$html .= '<label for="ncai-max-tokens">' . self::escape($this->lang('ncai-max-tokens')) . '</label>';
		$html .= '<input id="ncai-max-tokens" name="maxTokens" type="number" min="' . self::MIN_MAX_TOKENS . '" max="' . self::MAX_MAX_TOKENS . '" step="64" class="form-control" value="' . $maxTokens . '">';
		$html .= '<span class="tip">' . self::escape($this->lang('ncai-max-tokens-tip')) . '</span>';
		$html .= '</div>';

		$html .= '<div class="form-group mt-3">';
		$html .= '<label for="ncai-temperature">' . self::escape($this->lang('ncai-temperature')) . '</label>';
		$html .= '<input id="ncai-temperature" name="temperature" type="number" min="0" max="1.5" step="0.1" class="form-control" value="' . self::escape(number_format($temperature, 1, '.', '')) . '">';
		$html .= '<span class="tip">' . self::escape($this->lang('ncai-temperature-tip')) . '</span>';
		$html .= '</div>';

		$html .= '<div class="form-group mt-3">';
		$html .= '<label for="ncai-system-prompt">' . self::escape($this->lang('ncai-system-prompt')) . '</label>';
		$html .= '<textarea id="ncai-system-prompt" name="systemPrompt" rows="3" maxlength="' . self::MAX_SYSTEM_CHARS . '" class="form-control">' . self::escape($systemPrompt) . '</textarea>';
		$html .= '<span class="tip">' . self::escape($this->lang('ncai-system-prompt-tip')) . '</span>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Link in the Bludit admin sidebar (administrators only).
	 */
	public function adminSidebar()
	{
		if (!$this->isAdministrator()) {
			return '';
		}

		return '<a href="' . self::escape($this->pluginAdminUrl()) . '" class="nav-link"><span class="fa fa-magic"></span>Nodecode AI</a>';
	}

	/**
	 * Button in the Bludit page editor toolbar (administrators only).
	 */
	public function editorToolbar()
	{
		if (!$this->isAdministrator() || !$this->isEditorView()) {
			return '';
		}

		return '<button type="button" class="btn btn-light" id="jsnodecodeOpenBtn" title="' . self::escape($this->lang('ncai-modal-title')) . '">'
			. '<span class="fa fa-magic"></span> ' . self::escape($this->lang('ncai-open-editor-btn'))
			. '</button>';
	}

	/**
	 * Scoped stylesheet on editor and workbench views (administrators only).
	 */
	public function adminHead()
	{
		if (!$this->isAdministrator() || (!$this->isEditorView() && !$this->isPluginView())) {
			return false;
		}

		return '<link rel="stylesheet" type="text/css" href="' . self::escape($this->domainPath() . 'css/nodecode-ai.css?version=' . self::PLUGIN_VERSION) . '">' . PHP_EOL;
	}

	/**
	 * Render editor modal and load plugin JS (administrators only).
	 */
	public function adminBodyEnd()
	{
		if (!$this->isAdministrator() || (!$this->isEditorView() && !$this->isPluginView())) {
			return false;
		}

		$html = '';
		if ($this->isEditorView()) {
			$html .= $this->renderEditorModal();
		}

		$jsUrl = $this->domainPath() . 'js/nodecode-ai.js?version=' . self::PLUGIN_VERSION;
		$html .= '<script src="' . self::escape($jsUrl) . '"></script>' . PHP_EOL;
		return $html;
	}

	/**
	 * Handle admin POST/AJAX requests on /admin/plugin/pluginnodecodeai.
	 */
	public function adminController()
	{
		if (!$this->isAdministrator()) {
			if ($this->isAjaxOrPost()) {
				$this->sendJson(array(
					'ok' => false,
					'error' => $this->lang('ncai-admin-only'),
				), 403);
			}
			if (function_exists('checkRole')) {
				checkRole(array('admin'), true);
			}
			return;
		}

		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
		if ($method !== 'POST') {
			return;
		}

		$result = $this->handleAction($_POST);
		$this->sendJson($result['body'], $result['status']);
	}

	/**
	 * Pure testable action dispatcher for adminController().
	 *
	 * @param array<string, mixed> $input
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public function handleAction(array $input)
	{
		if (!$this->isAdministrator()) {
			return array(
				'status' => 403,
				'body' => array(
					'ok' => false,
					'error' => $this->lang('ncai-admin-only'),
				),
			);
		}

		$action = isset($input['ncai_action']) ? trim((string) $input['ncai_action']) : '';

		if ($action === 'test_connection') {
			return $this->handleTestConnection();
		}

		if ($action === 'generate') {
			return $this->handleGenerate($input);
		}

		return array(
			'status' => 400,
			'body' => array(
				'ok' => false,
				'error' => 'Unsupported action.',
			),
		);
	}

	/**
	 * Render standalone administrator workbench page at /admin/plugin/pluginnodecodeai.
	 */
	public function adminView()
	{
		if (!$this->isAdministrator()) {
			if (function_exists('checkRole')) {
				checkRole(array('admin'), true);
			}
			return '';
		}

		$hasKey = $this->hasApiKey();
		$model = $this->activeModel();
		$settingsUrl = $this->settingsUrl();
		$endpointUrl = $this->pluginAdminUrl();
		$configAttr = self::escape(json_encode($this->clientConfig()));

		$statusBadge = $hasKey
			? '<span class="badge badge-success">' . self::escape($this->lang('ncai-api-key-saved')) . '</span>'
			: '<span class="badge badge-warning">' . self::escape($this->lang('ncai-api-key-missing')) . '</span>';

		$html  = '<div id="ncai-workbench" class="ncai-root" data-mode="workbench" data-config="' . $configAttr . '">';
		$html .= '<div class="d-flex justify-content-between align-items-center mb-3">';
		$html .= '<h2 class="mt-0 mb-0"><span class="fa fa-magic ncai-accent"></span> ' . self::escape($this->lang('ncai-workbench-title')) . '</h2>';
		$html .= '<a class="btn btn-outline-secondary btn-sm" href="' . self::escape($settingsUrl) . '"><span class="fa fa-cog"></span> ' . self::escape($this->lang('ncai-settings')) . '</a>';
		$html .= '</div>';

		$html .= '<div class="ncai-card mb-3">';
		$html .= '<div class="ncai-status-grid">';
		$html .= '<div><span class="ncai-label">' . self::escape($this->lang('ncai-status')) . '</span><div>' . $statusBadge . '</div></div>';
		$html .= '<div><span class="ncai-label">' . self::escape($this->lang('ncai-active-model')) . '</span><div><code>' . self::escape($model) . '</code></div></div>';
		$html .= '<div><span class="ncai-label">' . self::escape($this->lang('ncai-endpoint')) . '</span><div><code>' . self::escape(self::API_BASE_URL) . '</code></div></div>';
		$html .= '</div>';
		$html .= '<div class="mt-3 ncai-test-row">';
		$html .= '<button type="button" class="btn btn-sm btn-outline-primary mr-2" id="ncai-test-btn">' . self::escape($this->lang('ncai-test-connection')) . '</button>';
		$html .= '<span id="ncai-test-output" class="small text-muted"></span>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="ncai-card">';
		$html .= '<div class="form-row">';
		$html .= '<div class="form-group col-md-5">';
		$html .= '<label for="ncai-wb-task">' . self::escape($this->lang('ncai-task')) . '</label>';
		$html .= $this->renderTaskSelect('ncai-wb-task');
		$html .= '</div>';
		$html .= '<div class="form-group col-md-7">';
		$html .= '<label for="ncai-wb-title">' . self::escape($this->lang('ncai-title-label')) . '</label>';
		$html .= '<input id="ncai-wb-title" type="text" class="form-control" placeholder="Hardening flat-file CMS deployments">';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="form-group">';
		$html .= '<label for="ncai-wb-content">' . self::escape($this->lang('ncai-content-label')) . '</label>';
		$html .= '<textarea id="ncai-wb-content" rows="4" class="form-control" placeholder="Paste draft Markdown or notes..."></textarea>';
		$html .= '</div>';

		$html .= '<div class="form-group">';
		$html .= '<label for="ncai-wb-instruction">' . self::escape($this->lang('ncai-instruction')) . '</label>';
		$html .= '<textarea id="ncai-wb-instruction" rows="2" class="form-control" placeholder="' . self::escape($this->lang('ncai-instruction-placeholder')) . '"></textarea>';
		$html .= '</div>';

		$html .= '<div class="d-flex align-items-center justify-content-between mb-3">';
		$html .= '<button type="button" class="btn btn-primary ncai-btn-primary" id="ncai-wb-run">' . self::escape($this->lang('ncai-generate')) . '</button>';
		$html .= '<span id="ncai-wb-meta" class="small text-muted"></span>';
		$html .= '</div>';

		$html .= '<div id="ncai-wb-error" class="alert alert-danger d-none" role="alert"></div>';

		$html .= '<div id="ncai-wb-seo" class="ncai-seo-box d-none mb-3">';
		$html .= '<div class="mb-2"><span class="ncai-label">' . self::escape($this->lang('ncai-seo-description')) . '</span><div id="ncai-wb-seo-desc" class="ncai-seo-value"></div></div>';
		$html .= '<div><span class="ncai-label">' . self::escape($this->lang('ncai-seo-tags')) . '</span><div id="ncai-wb-seo-tags" class="ncai-seo-value"></div></div>';
		$html .= '</div>';

		$html .= '<div class="form-group mb-2">';
		$html .= '<label for="ncai-wb-result">' . self::escape($this->lang('ncai-result')) . '</label>';
		$html .= '<textarea id="ncai-wb-result" rows="7" class="form-control ncai-result-area" readonly></textarea>';
		$html .= '</div>';

		$html .= '<div class="d-flex align-items-center">';
		$html .= '<button type="button" class="btn btn-sm btn-outline-secondary" id="ncai-wb-copy" disabled>' . self::escape($this->lang('ncai-copy')) . '</button>';
		$html .= '<span id="ncai-wb-notice" class="small text-success ml-2"></span>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<p class="small text-muted mt-3 mb-0">Zero Data Retention inference via <a href="https://nodecode.ai/cyber" target="_blank" rel="noopener noreferrer">Nodecode Cyber v1</a> (Foresight Labs).</p>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Active model resolved from preset or customModel setting.
	 */
	public function activeModel()
	{
		$model = (string) $this->getValue('model', false);
		if ($model === 'custom') {
			$custom = trim((string) $this->getValue('customModel', false));
			if (self::isValidModelId($custom)) {
				return $custom;
			}
			return self::DEFAULT_MODEL;
		}
		if (in_array($model, self::PRESET_MODELS, true)) {
			return $model;
		}
		return self::DEFAULT_MODEL;
	}

	/**
	 * Build OpenAI-compatible chat messages for a given editorial task.
	 *
	 * @return array<int, array{role: string, content: string}>
	 */
	public function buildMessages($task, $title, $content, $instruction)
	{
		$title = self::truncateUtf8(trim((string) $title), 300);
		$content = self::truncateUtf8(trim((string) $content), self::MAX_INPUT_CHARS);
		$instruction = self::truncateUtf8(trim((string) $instruction), self::MAX_INSTRUCTION_CHARS);

		$baseSystem = 'You are a concise editorial assistant inside Bludit CMS. '
			. 'Write clean Markdown unless requested otherwise. '
			. 'Output only the requested content without preamble or conversational filler.';

		$siteGuidelines = trim((string) $this->getValue('systemPrompt', false));
		if ($siteGuidelines !== '') {
			$baseSystem .= "\n\nSite writing guidelines:\n" . self::truncateUtf8($siteGuidelines, self::MAX_SYSTEM_CHARS);
		}

		$contextParts = array();
		if ($title !== '') {
			$contextParts[] = "Page title:\n" . $title;
		}
		if ($content !== '') {
			$contextParts[] = "Current content:\n" . $content;
		}
		if ($instruction !== '') {
			$contextParts[] = "Additional instructions:\n" . $instruction;
		}
		$contextBlock = implode("\n\n", $contextParts);

		switch ($task) {
			case 'draft':
				$userPrompt = "Draft a clear, well-structured Markdown post section using the context below.\n\n" . $contextBlock;
				break;
			case 'improve':
				$userPrompt = "Improve clarity, flow, and grammar while preserving Markdown formatting, links, code blocks, and facts.\n\n" . $contextBlock;
				break;
			case 'expand':
				$userPrompt = "Expand the notes or outline below into complete, readable Markdown paragraphs without fluff.\n\n" . $contextBlock;
				break;
			case 'summarize':
				$userPrompt = "Write a crisp 2-3 sentence Markdown introduction summarizing the content below.\n\n" . $contextBlock;
				break;
			case 'seo':
				$baseSystem = 'You are an SEO metadata assistant for Bludit CMS. '
					. 'Return ONLY valid JSON with keys "description" (plain text, 120-160 characters, no quotes or markdown) '
					. 'and "tags" (array of 3 to 6 concise lowercase tags).';
				if ($siteGuidelines !== '') {
					$baseSystem .= "\n\nSite writing guidelines:\n" . self::truncateUtf8($siteGuidelines, self::MAX_SYSTEM_CHARS);
				}
				$userPrompt = "Generate the SEO meta description and tags for this Bludit page.\n\n" . $contextBlock;
				break;
			case 'custom':
			default:
				$userPrompt = $contextBlock;
				break;
		}

		return array(
			array('role' => 'system', 'content' => $baseSystem),
			array('role' => 'user', 'content' => $userPrompt),
		);
	}

	/**
	 * Parse structured SEO JSON output from the model.
	 *
	 * @return array{description: string, tags: string}
	 */
	public static function parseSeoPayload($rawText)
	{
		$text = trim((string) $rawText);
		if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $text, $match)) {
			$candidate = $match[1];
		} else {
			$candidate = $text;
		}

		$decoded = json_decode($candidate, true);
		if (!is_array($decoded)) {
			$start = strpos($text, '{');
			$end = strrpos($text, '}');
			if ($start !== false && $end !== false && $end > $start) {
				$decoded = json_decode(substr($text, $start, $end - $start + 1), true);
			}
		}

		if (!is_array($decoded)) {
			return array(
				'description' => self::truncateUtf8(preg_replace('/\s+/', ' ', $text), 180),
				'tags' => '',
			);
		}

		$description = '';
		if (isset($decoded['description']) && is_string($decoded['description'])) {
			$description = trim((string) preg_replace('/\s+/', ' ', $decoded['description']));
			$description = self::truncateUtf8($description, 200);
		}

		$tagsList = array();
		if (isset($decoded['tags'])) {
			$rawTags = is_array($decoded['tags'])
				? $decoded['tags']
				: (is_string($decoded['tags']) ? explode(',', $decoded['tags']) : array());
			foreach ($rawTags as $tag) {
				if (!is_string($tag)) {
					continue;
				}
				$clean = trim((string) preg_replace('/\s+/', ' ', $tag));
				$clean = trim($clean, "# \t\n\r\0\x0B");
				if ($clean !== '' && !in_array($clean, $tagsList, true)) {
					$tagsList[] = $clean;
				}
				if (count($tagsList) >= 8) {
					break;
				}
			}
		}

		return array(
			'description' => $description,
			'tags' => implode(', ', $tagsList),
		);
	}

	/**
	 * Redact API keys and Bearer tokens from any error string.
	 */
	public static function redactSecrets($text)
	{
		$value = (string) $text;
		$value = (string) preg_replace('/Bearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $value);
		$value = (string) preg_replace('/sk-nc-[A-Za-z0-9._-]+/', '[redacted-key]', $value);
		return $value;
	}

	/**
	 * Validate a custom model identifier.
	 */
	public static function isValidModelId($value)
	{
		return is_string($value) && preg_match('/^[A-Za-z0-9._:\/-]{1,128}$/', $value) === 1;
	}

	/**
	 * Perform a pinned HTTPS request against https://api.nodecode.ai/v1.
	 *
	 * @param array<string, mixed>|null $payload
	 * @return array{status: int, json: array<string, mixed>|null, raw: string, error: string|null}
	 */
	public function requestApi($method, $path, $payload = null)
	{
		$allowedPaths = array('/models', '/chat/completions');
		if (!in_array($path, $allowedPaths, true)) {
			return array('status' => 0, 'json' => null, 'raw' => '', 'error' => 'Disallowed API path.');
		}

		$url = self::API_BASE_URL . $path;
		$apiKey = trim((string) $this->getValue('apiKey', false));

		$headers = array(
			'Accept: application/json',
		);
		if ($apiKey !== '') {
			$headers[] = 'Authorization: Bearer ' . $apiKey;
		}

		$body = null;
		if ($method === 'POST') {
			$body = json_encode($payload);
			if ($body === false) {
				return array('status' => 0, 'json' => null, 'raw' => '', 'error' => 'Failed to encode JSON payload.');
			}
			$headers[] = 'Content-Type: application/json';
		}

		if ($this->httpTransport !== null) {
			$res = call_user_func($this->httpTransport, $method, $url, $headers, $body);
			$status = isset($res['status']) ? (int) $res['status'] : 0;
			$raw = isset($res['body']) ? (string) $res['body'] : '';
			$err = isset($res['error']) && $res['error'] !== null ? self::redactSecrets((string) $res['error']) : null;
			$decoded = $raw !== '' ? json_decode($raw, true) : null;
			return array(
				'status' => $status,
				'json' => is_array($decoded) ? $decoded : null,
				'raw' => $raw,
				'error' => $err,
			);
		}

		if (!function_exists('curl_init')) {
			return array('status' => 0, 'json' => null, 'raw' => '', 'error' => 'PHP cURL extension is required.');
		}

		$ch = curl_init($url);
		if ($ch === false) {
			return array('status' => 0, 'json' => null, 'raw' => '', 'error' => 'Failed to initialize HTTP client.');
		}

		$buffer = '';
		$overflow = false;
		$opts = array(
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_MAXREDIRS => 0,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_USERAGENT => 'Bludit-Nodecode-AI/' . self::PLUGIN_VERSION,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$buffer, &$overflow) {
				$len = strlen($chunk);
				if (strlen($buffer) + $len > self::MAX_RESPONSE_BYTES) {
					$overflow = true;
					return 0;
				}
				$buffer .= $chunk;
				return $len;
			},
		);

		if (defined('CURLPROTO_HTTPS')) {
			$opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
		}
		if ($method === 'POST') {
			$opts[CURLOPT_POST] = true;
			$opts[CURLOPT_POSTFIELDS] = $body;
		}

		curl_setopt_array($ch, $opts);
		$ok = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlErr = curl_error($ch);
		curl_close($ch);

		if ($overflow) {
			return array('status' => 0, 'json' => null, 'raw' => '', 'error' => 'API response exceeded size limit.');
		}
		if ($ok === false) {
			return array('status' => 0, 'json' => null, 'raw' => '', 'error' => self::redactSecrets($curlErr !== '' ? $curlErr : 'HTTP request failed.'));
		}

		$decoded = $buffer !== '' ? json_decode($buffer, true) : null;
		return array(
			'status' => $status,
			'json' => is_array($decoded) ? $decoded : null,
			'raw' => $buffer,
			'error' => null,
		);
	}

	/**
	 * Handle live connection test (GET /v1/models).
	 *
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function handleTestConnection()
	{
		$res = $this->requestApi('GET', '/models');
		if ($res['error'] !== null) {
			return array(
				'status' => 502,
				'body' => array('ok' => false, 'error' => $res['error']),
			);
		}
		if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['json'])) {
			return $this->mapApiError($res);
		}

		$models = array();
		if (isset($res['json']['data']) && is_array($res['json']['data'])) {
			foreach ($res['json']['data'] as $entry) {
				if (is_array($entry) && isset($entry['id']) && is_string($entry['id'])) {
					$models[] = $entry['id'];
				}
			}
		}

		$active = $this->activeModel();
		return array(
			'status' => 200,
			'body' => array(
				'ok' => true,
				'endpoint' => self::API_BASE_URL,
				'apiKeyConfigured' => $this->hasApiKey(),
				'activeModel' => $active,
				'activeModelAvailable' => in_array($active, $models, true),
				'models' => $models,
			),
		);
	}

	/**
	 * Handle generation request (POST /v1/chat/completions).
	 *
	 * @param array<string, mixed> $input
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function handleGenerate(array $input)
	{
		if (!$this->hasApiKey()) {
			return array(
				'status' => 400,
				'body' => array('ok' => false, 'error' => $this->lang('ncai-need-key')),
			);
		}

		$task = isset($input['task']) ? trim((string) $input['task']) : 'draft';
		if (!in_array($task, self::ALLOWED_TASKS, true)) {
			return array(
				'status' => 400,
				'body' => array('ok' => false, 'error' => 'Invalid task.'),
			);
		}

		$title = isset($input['title']) ? trim((string) $input['title']) : '';
		$content = isset($input['content']) ? trim((string) $input['content']) : '';
		$instruction = isset($input['instruction']) ? trim((string) $input['instruction']) : '';

		if ($title === '' && $content === '' && $instruction === '') {
			return array(
				'status' => 400,
				'body' => array('ok' => false, 'error' => 'Provide a title, content, or instructions first.'),
			);
		}

		$model = $this->activeModel();
		$maxTokens = (int) $this->getValue('maxTokens', false);
		if ($maxTokens < self::MIN_MAX_TOKENS || $maxTokens > self::MAX_MAX_TOKENS) {
			$maxTokens = self::DEFAULT_MAX_TOKENS;
		}
		$temperature = (float) $this->getValue('temperature', false);
		if ($temperature < 0.0 || $temperature > 1.5) {
			$temperature = self::DEFAULT_TEMPERATURE;
		}

		$payload = array(
			'model' => $model,
			'messages' => $this->buildMessages($task, $title, $content, $instruction),
			'max_tokens' => $task === 'seo' ? min($maxTokens, 512) : $maxTokens,
			'temperature' => $task === 'seo' ? min($temperature, 0.3) : $temperature,
		);

		$res = $this->requestApi('POST', '/chat/completions', $payload);
		if ($res['error'] !== null) {
			return array(
				'status' => 502,
				'body' => array('ok' => false, 'error' => $res['error']),
			);
		}
		if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['json'])) {
			return $this->mapApiError($res);
		}

		$text = '';
		if (isset($res['json']['choices'][0]['message']['content']) && is_string($res['json']['choices'][0]['message']['content'])) {
			$text = trim($res['json']['choices'][0]['message']['content']);
		}

		if ($text === '') {
			return array(
				'status' => 502,
				'body' => array('ok' => false, 'error' => 'Nodecode API returned an empty response.'),
			);
		}

		$usage = array();
		if (isset($res['json']['usage']) && is_array($res['json']['usage'])) {
			$u = $res['json']['usage'];
			$usage = array(
				'prompt_tokens' => isset($u['prompt_tokens']) ? (int) $u['prompt_tokens'] : 0,
				'completion_tokens' => isset($u['completion_tokens']) ? (int) $u['completion_tokens'] : 0,
				'cached_tokens' => isset($u['prompt_tokens_details']['cached_tokens']) ? (int) $u['prompt_tokens_details']['cached_tokens'] : 0,
			);
		}

		$body = array(
			'ok' => true,
			'task' => $task,
			'model' => isset($res['json']['model']) && is_string($res['json']['model']) ? $res['json']['model'] : $model,
			'text' => $text,
			'usage' => $usage,
		);

		if ($task === 'seo') {
			$body['seo'] = self::parseSeoPayload($text);
		}

		return array('status' => 200, 'body' => $body);
	}

	/**
	 * Convert upstream Nodecode HTTP errors into clean administrator messages.
	 *
	 * @param array{status: int, json: array<string, mixed>|null, raw: string, error: string|null} $res
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function mapApiError(array $res)
	{
		$status = (int) $res['status'];
		$msg = '';
		$refillUrl = '';

		if (is_array($res['json'])) {
			if (isset($res['json']['error']) && is_array($res['json']['error'])) {
				if (isset($res['json']['error']['message']) && is_string($res['json']['error']['message'])) {
					$msg = $res['json']['error']['message'];
				}
				if (isset($res['json']['error']['refill_url']) && is_string($res['json']['error']['refill_url'])) {
					$refillUrl = $res['json']['error']['refill_url'];
				}
			} elseif (isset($res['json']['error']) && is_string($res['json']['error'])) {
				$msg = $res['json']['error'];
			} elseif (isset($res['json']['message']) && is_string($res['json']['message'])) {
				$msg = $res['json']['message'];
			}
			if ($refillUrl === '' && isset($res['json']['refill_url']) && is_string($res['json']['refill_url'])) {
				$refillUrl = $res['json']['refill_url'];
			}
		}

		$msg = self::redactSecrets(trim($msg));

		if ($status === 401 || $status === 403) {
			$out = 'Authentication failed (HTTP ' . $status . '). Check your Nodecode API key in plugin settings.';
		} elseif ($status === 402) {
			$out = 'Insufficient Nodecode credit balance (HTTP 402). Top up at https://nodecode.ai/account/billing.';
			if (strpos($refillUrl, 'https://nodecode.ai/') === 0) {
				$out = 'Insufficient Nodecode credit balance (HTTP 402). Top up at ' . $refillUrl;
			}
		} elseif ($status === 429) {
			$out = 'Nodecode API rate limit reached (HTTP 429). Retry shortly.';
		} elseif ($status >= 300 && $status < 400) {
			$out = 'Unexpected HTTP redirect (' . $status . ') refused to protect API credentials.';
		} elseif ($msg !== '') {
			$out = 'Nodecode API error (HTTP ' . $status . '): ' . self::truncateUtf8($msg, 300);
		} else {
			$out = 'Nodecode API request failed (HTTP ' . $status . ').';
		}

		$clientStatus = ($status >= 400 && $status < 500) ? $status : 502;
		return array(
			'status' => $clientStatus,
			'body' => array('ok' => false, 'error' => $out),
		);
	}

	private function renderEditorModal()
	{
		$hasKey = $this->hasApiKey();
		$configAttr = self::escape(json_encode($this->clientConfig()));
		$settingsUrl = $this->settingsUrl();

		$html  = '<div id="ncai-editor-modal" class="ncai-modal d-none" role="dialog" aria-modal="true" aria-labelledby="ncai-modal-heading" data-mode="editor" data-config="' . $configAttr . '">';
		$html .= '<div class="ncai-modal-backdrop" data-ncai-close="1"></div>';
		$html .= '<div class="ncai-modal-dialog">';
		$html .= '<div class="ncai-modal-header">';
		$html .= '<div>';
		$html .= '<h5 id="ncai-modal-heading" class="mb-0"><span class="fa fa-magic ncai-accent"></span> ' . self::escape($this->lang('ncai-modal-title')) . '</h5>';
		$html .= '<div class="small text-muted">' . self::escape($this->activeModel()) . ' &middot; Zero Data Retention</div>';
		$html .= '</div>';
		$html .= '<button type="button" class="close" aria-label="' . self::escape($this->lang('ncai-close')) . '" data-ncai-close="1"><span aria-hidden="true">&times;</span></button>';
		$html .= '</div>';

		$html .= '<div class="ncai-modal-body">';
		if (!$hasKey) {
			$html .= '<div class="alert alert-warning mb-3">';
			$html .= self::escape($this->lang('ncai-need-key')) . ' ';
			$html .= '<a href="' . self::escape($settingsUrl) . '">' . self::escape($this->lang('ncai-settings')) . '</a>';
			$html .= '</div>';
		}

		$html .= '<div class="form-group">';
		$html .= '<label for="ncai-ed-task">' . self::escape($this->lang('ncai-task')) . '</label>';
		$html .= $this->renderTaskSelect('ncai-ed-task');
		$html .= '</div>';

		$html .= '<div class="form-group">';
		$html .= '<label for="ncai-ed-instruction">' . self::escape($this->lang('ncai-instruction')) . '</label>';
		$html .= '<textarea id="ncai-ed-instruction" rows="2" class="form-control" placeholder="' . self::escape($this->lang('ncai-instruction-placeholder')) . '"></textarea>';
		$html .= '</div>';

		$html .= '<div class="d-flex align-items-center justify-content-between mb-3">';
		$html .= '<button type="button" class="btn btn-primary ncai-btn-primary" id="ncai-ed-run"' . ($hasKey ? '' : ' disabled') . '>' . self::escape($this->lang('ncai-generate')) . '</button>';
		$html .= '<span id="ncai-ed-meta" class="small text-muted"></span>';
		$html .= '</div>';

		$html .= '<div id="ncai-ed-error" class="alert alert-danger d-none" role="alert"></div>';

		$html .= '<div id="ncai-ed-seo" class="ncai-seo-box d-none mb-3">';
		$html .= '<div class="mb-2"><span class="ncai-label">' . self::escape($this->lang('ncai-seo-description')) . '</span><div id="ncai-ed-seo-desc" class="ncai-seo-value"></div></div>';
		$html .= '<div class="mb-2"><span class="ncai-label">' . self::escape($this->lang('ncai-seo-tags')) . '</span><div id="ncai-ed-seo-tags" class="ncai-seo-value"></div></div>';
		$html .= '<button type="button" class="btn btn-sm btn-success" id="ncai-ed-apply-seo">' . self::escape($this->lang('ncai-apply-seo')) . '</button>';
		$html .= '</div>';

		$html .= '<div class="form-group mb-2">';
		$html .= '<label for="ncai-ed-result">' . self::escape($this->lang('ncai-result')) . '</label>';
		$html .= '<textarea id="ncai-ed-result" rows="5" class="form-control ncai-result-area" readonly></textarea>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="ncai-modal-footer">';
		$html .= '<span id="ncai-ed-notice" class="small text-success mr-auto"></span>';
		$html .= '<button type="button" class="btn btn-sm btn-outline-secondary" id="ncai-ed-copy" disabled>' . self::escape($this->lang('ncai-copy')) . '</button>';
		$html .= '<button type="button" class="btn btn-sm btn-outline-primary" id="ncai-ed-append" disabled>' . self::escape($this->lang('ncai-append')) . '</button>';
		$html .= '<button type="button" class="btn btn-sm btn-outline-danger" id="ncai-ed-replace" disabled>' . self::escape($this->lang('ncai-replace')) . '</button>';
		$html .= '<button type="button" class="btn btn-sm btn-secondary" data-ncai-close="1">' . self::escape($this->lang('ncai-close')) . '</button>';
		$html .= '</div>';

		$html .= '</div>';
		$html .= '</div>';
		return $html;
	}

	private function renderTaskSelect($id)
	{
		$options = array(
			'draft' => $this->lang('ncai-task-draft'),
			'improve' => $this->lang('ncai-task-improve'),
			'expand' => $this->lang('ncai-task-expand'),
			'summarize' => $this->lang('ncai-task-summarize'),
			'seo' => $this->lang('ncai-task-seo'),
			'custom' => $this->lang('ncai-task-custom'),
		);

		$html = '<select id="' . self::escape($id) . '" class="form-control ncai-select">';
		foreach ($options as $key => $label) {
			$html .= '<option value="' . self::escape($key) . '">' . self::escape($label) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Safe non-secret configuration passed to admin JS.
	 *
	 * @return array<string, mixed>
	 */
	private function clientConfig()
	{
		return array(
			'endpoint' => $this->pluginAdminUrl(),
			'model' => $this->activeModel(),
			'configured' => $this->hasApiKey(),
			'strings' => array(
				'openBtn' => $this->lang('ncai-open-editor-btn'),
				'modalTitle' => $this->lang('ncai-modal-title'),
				'generate' => $this->lang('ncai-generate'),
				'generating' => $this->lang('ncai-generating'),
				'testConnection' => $this->lang('ncai-test-connection'),
				'testing' => $this->lang('ncai-testing'),
				'copy' => $this->lang('ncai-copy'),
				'copied' => $this->lang('ncai-copied'),
				'inserted' => $this->lang('ncai-inserted'),
				'replaced' => $this->lang('ncai-replaced'),
				'appliedSeo' => $this->lang('ncai-applied-seo'),
				'replaceConfirm' => $this->lang('ncai-replace-confirm'),
			),
		);
	}

	private function hasApiKey()
	{
		return trim((string) $this->getValue('apiKey', false)) !== '';
	}

	private function isEditorView()
	{
		return isset($GLOBALS['ADMIN_VIEW']) && in_array($GLOBALS['ADMIN_VIEW'], self::EDITOR_VIEWS, true);
	}

	private function isPluginView()
	{
		if (!isset($GLOBALS['ADMIN_VIEW']) || $GLOBALS['ADMIN_VIEW'] !== 'plugin') {
			return false;
		}
		if (!isset($GLOBALS['layout']) || !is_array($GLOBALS['layout']) || empty($GLOBALS['layout']['plugin'])) {
			return false;
		}
		return $GLOBALS['layout']['plugin'] === $this;
	}

	private function pluginAdminUrl()
	{
		$root = defined('HTML_PATH_ADMIN_ROOT') ? HTML_PATH_ADMIN_ROOT : '/admin/';
		return $root . 'plugin/' . strtolower($this->className());
	}

	private function settingsUrl()
	{
		$root = defined('HTML_PATH_ADMIN_ROOT') ? HTML_PATH_ADMIN_ROOT : '/admin/';
		return $root . 'configure-plugin/' . $this->className();
	}

	private function isAjaxOrPost()
	{
		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
		$xhr = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
		return $method === 'POST' || $xhr;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function sendJson(array $payload, $statusCode)
	{
		$code = (int) $statusCode;
		$reasons = array(
			200 => 'OK',
			400 => 'Bad Request',
			401 => 'Unauthorized',
			402 => 'Payment Required',
			403 => 'Forbidden',
			429 => 'Too Many Requests',
			502 => 'Bad Gateway',
		);
		$reason = isset($reasons[$code]) ? $reasons[$code] : 'Error';
		if (!headers_sent()) {
			// Bludit's 99.header.php emits an explicit HTTP/1.0 200 status line
			// before adminController(), so replace it explicitly.
			header('HTTP/1.1 ' . $code . ' ' . $reason, true, $code);
			http_response_code($code);
			header('Content-Type: application/json; charset=UTF-8', true);
			header('Cache-Control: no-store', true);
		}
		echo json_encode($payload);
		exit(0);
	}

	private function lang($key)
	{
		global $L;
		if (isset($L) && is_object($L) && method_exists($L, 'get')) {
			$val = (string) $L->get($key);
			if ($val !== '') {
				return $val;
			}
		}
		return $key;
	}

	private function cleanSingleLine($value, $maxLen)
	{
		$clean = str_replace(array("\r", "\n", "\0"), '', trim($value));
		return self::truncateUtf8($clean, $maxLen);
	}

	private static function truncateUtf8($value, $maxLen)
	{
		if (function_exists('mb_substr')) {
			return mb_substr($value, 0, $maxLen, 'UTF-8');
		}
		return substr($value, 0, $maxLen);
	}

	public static function escape($value)
	{
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
	}
}
